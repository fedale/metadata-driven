<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Restricted fields in a package (phase 4 of docs/internal/field-permissions-plan.md): a
 * field's restriction and a role's fields installed, read back, upgraded three-way and exported.
 *
 * The example package with the seats of a product restricted for reading, its kind for writing,
 * and a role giving both.
 */
final class PackageFieldRestrictionsTest extends KernelTestCase
{
    private const array CLERK = [
        'name' => 'ROLE_SHOP_CLERK',
        'label' => 'Clerk',
        'records' => [['object' => 'acme.product', 'actions' => ['read', 'update']]],
        'fields' => [['field' => 'acme.product.seats', 'actions' => ['read', 'write']], ['field' => 'acme.product.kind', 'actions' => ['write']]],
    ];

    public function testInstallsTheRestrictionsAndTheRolesFields(): void
    {
        $this->install($this->package());

        $product = $this->registry()->getObject('product');
        self::assertSame(FieldRestriction::Read, $product->field('seats')->restriction);
        self::assertSame(FieldRestriction::Write, $product->field('kind')->restriction);
        self::assertNull($product->field('sku')->restriction);
        self::assertSame(
            ['field.product.kind.write', 'field.product.seats.read', 'field.product.seats.write', 'record.product.read', 'record.product.update'],
            self::sorted($this->roles()->permissionsOf('ROLE_SHOP_CLERK')),
        );

        // Read back as installed: nothing to upgrade.
        $preview = self::getContainer()->get(PackageUpgrader::class)->preview($this->package('1.0.1'));
        self::assertSame([[], [], []], [$preview->changes, $preview->conflicts, $preview->refusals]);
    }

    public function testARestrictionTheAppRefusesRefusesTheInstall(): void
    {
        // The name is required and has no default: whoever creates products must fill it in.
        $package = $this->package(null, static fn (array $fields): array => self::with(self::with(self::with($fields, 'acme.product.seats', 'read'), 'acme.product.kind', 'write'), 'acme.product.name', 'write'));

        try {
            $this->install($package);
            self::fail('Refused.');
        } catch (InstallRefused $e) {
            self::assertSame(['objects/product.yaml: spec.fields.0.restricted: Field "name" cannot be restricted: it is required: whoever may create records must fill it in. Give it a default first.'], array_map(strval(...), $e->reasons));
        }
        self::assertFalse($this->registry()->hasObject('product'));
    }

    public function testAnUpgradeChangesTheRestrictionsAroundTheLabelField(): void
    {
        $labelledBySku = static fn (array $spec): array => ['label_field' => 'acme.product.sku'] + $spec;
        $this->install($this->package(null, null, $labelledBySku));

        // The seats become the label field, so their restriction goes first; the SKU, no longer
        // the label, is restricted after. The role follows: the seats' permissions are gone.
        $next = $this->package('1.1.0', static fn (array $fields): array => self::with(self::with(self::with($fields, 'acme.product.seats', null), 'acme.product.kind', 'write'), 'acme.product.sku', 'read'), static fn (array $spec): array => ['label_field' => 'acme.product.seats'] + $spec);
        $next = self::changed($next, 'roles/clerk.yaml', static fn (array $spec): array => ['fields' => [['field' => 'acme.product.sku', 'actions' => ['read']], ['field' => 'acme.product.kind', 'actions' => ['write']]]] + $spec);
        self::getContainer()->get(PackageUpgrader::class)->upgrade($next, ExamplePackage::DIRECTORY);

        $product = $this->registry()->getObject('product');
        self::assertSame('seats', $product->labelField);
        self::assertNull($product->field('seats')->restriction);
        self::assertSame(FieldRestriction::Read, $product->field('sku')->restriction);
        self::assertSame(
            ['field.product.kind.write', 'field.product.sku.read', 'record.product.read', 'record.product.update'],
            self::sorted($this->roles()->permissionsOf('ROLE_SHOP_CLERK')),
        );
    }

    public function testExportsTheRestrictionsAndTheRolesFields(): void
    {
        $this->install($this->package());

        $package = self::getContainer()->get(PackageExporter::class)->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], roles: ['ROLE_SHOP_CLERK']));

        $product = array_values(array_filter($package->documents, static fn (Document $document): bool => 'acme.product' === $document->id && DocumentKind::Object === $document->kind))[0];
        $restricted = [];
        foreach (\is_array($product->spec['fields'] ?? null) ? $product->spec['fields'] : [] as $field) {
            if (\is_array($field) && \is_string($field['id'] ?? null) && isset($field['restricted'])) {
                $restricted[$field['id']] = $field['restricted'];
            }
        }
        self::assertSame(['acme.product.kind' => 'write', 'acme.product.seats' => 'read'], $restricted);
        $role = $package->documentsOf(DocumentKind::Role)[0];
        self::assertSame([['field' => 'acme.product.kind', 'actions' => ['write']], ['field' => 'acme.product.seats', 'actions' => ['read', 'write']]], $role->spec['fields'] ?? null);
    }

    public function testARolesFieldsNameThoseOfAPackageItRequires(): void
    {
        $this->install($this->package());
        $this->roles()->createRole('ROLE_PAYROLL', 'Payroll', ['record.product.read', 'field.product.seats.read']);

        $package = self::getContainer()->get(PackageExporter::class)->export(new ExportPackageCommand('acme/payroll', '1.0.0', [], roles: ['ROLE_PAYROLL']));

        self::assertArrayHasKey('acme/shop', \is_array($package->manifest->spec['requires'] ?? null) ? $package->manifest->spec['requires'] : []);
        self::assertSame([['field' => 'acme.product.seats', 'actions' => ['read']]], $package->documentsOf(DocumentKind::Role)[0]->spec['fields'] ?? null);
    }

    /**
     * The example package, the product's fields ($fields, a list of field maps in and out) and
     * its spec ($object) changed, with the clerk role.
     */
    private function package(?string $version = null, ?\Closure $fields = null, ?\Closure $object = null): Package
    {
        $fields ??= static fn (array $fields): array => self::with(self::with($fields, 'acme.product.seats', 'read'), 'acme.product.kind', 'write');
        $fixture = ExamplePackage::package();
        $documents = [];
        foreach ($fixture->documents as $document) {
            if (null !== $version && DocumentKind::Seed === $document->kind) {
                continue;
            }
            if ('objects/product.yaml' === $document->path) {
                $spec = ['fields' => $fields(self::fields($document->spec['fields'] ?? null))] + $document->spec;
                $document = new Document($document->kind, $document->id, null === $object ? $spec : self::spec($object($spec)), $document->path);
            }
            $documents[] = $document;
        }
        $documents[] = new Document(DocumentKind::Role, 'acme.role.clerk', self::CLERK, 'roles/clerk.yaml');
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'roles/*.yaml'];
        if (null !== $version) {
            $spec['version'] = $version;
        }

        return new Package(new Document($fixture->manifest->kind, $fixture->manifest->id, $spec, $fixture->manifest->path), $documents, $fixture->directory);
    }

    /**
     * @param \Closure(array<string, mixed>): array<string, mixed> $change
     */
    private static function changed(Package $package, string $path, \Closure $change): Package
    {
        return new Package($package->manifest, array_map(
            static fn (Document $document): Document => $path === $document->path ? new Document($document->kind, $document->id, $change($document->spec), $document->path) : $document,
            $package->documents,
        ), $package->directory);
    }

    /**
     * The fields with the one named restricted so, or lifted (null).
     *
     * @param array<mixed> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function with(array $fields, string $id, ?string $restriction): array
    {
        $changed = [];
        foreach ($fields as $field) {
            $field = self::spec($field);
            if ($id === ($field['id'] ?? null)) {
                unset($field['restricted']);
                if (null !== $restriction) {
                    $field['restricted'] = $restriction;
                }
            }
            $changed[] = $field;
        }

        return $changed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function spec(mixed $spec): array
    {
        self::assertIsArray($spec);

        return array_combine(array_map(strval(...), array_keys($spec)), array_values($spec));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function fields(mixed $fields): array
    {
        $list = [];
        foreach (\is_array($fields) ? $fields : [] as $field) {
            self::assertIsArray($field);
            $list[] = array_combine(array_map(strval(...), array_keys($field)), array_values($field));
        }

        return $list;
    }

    private function install(Package $package): void
    {
        self::getContainer()->get(PackageInstaller::class)->install($package, ExamplePackage::DIRECTORY);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
