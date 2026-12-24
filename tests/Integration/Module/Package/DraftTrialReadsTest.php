<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Domain\Draft\PackageDraft;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A draft tried by someone who administers the model and may read the tools, not every record
 * the trial looks at: each case is refused for a reason that tells of records, given to whoever
 * may read them, and not even tried for who may not.
 */
final class DraftTrialReadsTest extends KernelTestCase
{
    private const string OWNER = 'admin@example.com';

    private const array PLACES = [
        'package.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Package
            id: acme/places
            spec: { version: 1.0.0, label: Places, license: proprietary, requires: { format: metadata-driven/v2 }, resources: ['objects/*.yaml', 'seeds/*.yaml'] }
            YAML,
        'objects/region.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.region
            spec:
              name: region
              label: Region
              plural: Regions
              fields:
                - { id: acme.region.code, name: code, type: text, label: Code, required: true, unique: true }
            YAML,
        'seeds/region.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Seed
            id: acme.seed.region
            spec: { object: acme.region, key: code, records: [{ code: north }, { code: south }] }
            YAML,
    ];

    private const array TOOLS = [
        'package.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Package
            id: acme/tools
            spec: { version: 1.0.0, label: Tools, license: proprietary, requires: { format: metadata-driven/v2, acme/places: ^1.0 }, resources: ['objects/*.yaml', 'seeds/*.yaml'] }
            YAML,
        'objects/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Object
            id: acme.tool
            spec:
              name: tool
              label: Tool
              plural: Tools
              fields:
                - { id: acme.tool.code, name: code, type: text, label: Code, required: true, unique: true }
                - { id: acme.tool.brand, name: brand, type: text, label: Brand }
                - { id: acme.tool.note, name: note, type: text, label: Note }
                - { id: acme.tool.wear, name: wear, type: select, label: Wear, restricted: read, settings: { options: [{ value: fresh, label: Fresh }, { value: worn, label: Worn }] } }
                - { id: acme.tool.region, name: region, type: relation, label: Region, settings: { target: acme.region } }
            YAML,
        'seeds/tool.yaml' => <<<'YAML'
            format: metadata-driven/v2
            kind: Seed
            id: acme.seed.tool
            spec:
              object: acme.tool
              key: code
              mode: managed
              records:
                - { code: HAM }
                - { code: SAW }
            YAML,
    ];

    protected function setUp(): void
    {
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $drafts->install($drafts->write(self::OWNER, 'acme/places', self::PLACES));
        $drafts->install($drafts->write(self::OWNER, 'acme/tools', self::TOOLS));
        self::getContainer()->get(UserManagerInterface::class)->createUser(self::OWNER, 'correct horse battery staple', 'Ada', 'Lovelace');
        $this->allow(Permissions::ADMINISTER, 'record.tool.read', 'record.tool.create', 'record.tool.update', 'record.tool.delete');
    }

    public function testARecordOfARequiredPackageGone(): void
    {
        $this->deleteSouth();
        $draft = $this->newVersion('1.0.1', 'seeds/tool.yaml', '- { code: SAW }', "- { code: SAW }\n    - { code: AXE, region: south }");

        self::assertSame(['It was not tried: it looks at the records of "region" (seeds/tool.yaml), which you may not read, or not all of them.'], $this->refusals($draft));
        $this->allow('record.region.read');
        self::assertStringContainsString('No record of "acme.region" has the key "south"', implode(' ', $this->refusals($draft)));
    }

    public function testRecordsSharingTheValuesOfANewUniqueSet(): void
    {
        foreach (['HAM', 'SAW'] as $code) {
            $this->update($code, ['brand' => 'Bosch', 'note' => 'lent']);
        }
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('tool', 'note', FieldRestriction::Read);
        $draft = $this->newVersion('1.1.0', 'objects/tool.yaml', '  fields:', "  unique_together: [[acme.tool.brand, acme.tool.note]]\n  fields:");

        self::assertSame(['It was not tried: it looks at the "note" of the records of "tool" (objects/tool.yaml), which you may not read.'], $this->refusals($draft));
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('tool', 'note', null);
        self::assertStringContainsString('2 records share their values', implode(' ', $this->refusals($draft)));
    }

    /**
     * Refused, it would tell that a value is there: a seed may write the one it asks about.
     */
    public function testRecordsOfAFieldMadeRequiredOrUnique(): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        foreach (['HAM', 'SAW'] as $code) {
            $this->update($code, ['wear' => 'worn', 'brand' => 'Bosch']);
        }
        $this->allow();
        $wear = 'name: wear, type: select, label: Wear, ';
        $refused = ['It was not tried: it looks at the "wear" of the records of "tool" (objects/tool.yaml), which you may not read.'];

        self::assertSame($refused, $this->refusals($this->newVersion('1.1.0', 'objects/tool.yaml', $wear, $wear.'unique: true, ')));
        // The field its condition reads too.
        self::assertSame($refused, $this->refusals($this->newVersion('1.2.0', 'objects/tool.yaml', 'label: Note }', 'label: Note, required: true, condition: { field: acme.tool.wear, values: [worn] } }')));
        // A rule taken away looks at no record.
        self::assertSame([], $this->refusals($this->newVersion('1.3.0', 'objects/tool.yaml', 'name: code, type: text, label: Code, required: true,', 'name: code, type: text, label: Code,')));

        $this->allow('field.tool.wear.read');
        self::assertStringContainsString('some records hold the same value', implode(' ', $this->refusals($this->newVersion('1.4.0', 'objects/tool.yaml', $wear, $wear.'unique: true, '))));
    }

    public function testRecordsHoldingAnOptionDropped(): void
    {
        // Written by the application, not by who tries the draft.
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $this->update('HAM', ['wear' => 'worn']);
        $this->allow();
        $draft = $this->newVersion('2.0.0', 'objects/tool.yaml', ', { value: worn, label: Worn }', '');

        self::assertSame(['It was not tried: it looks at the "wear" of the records of "tool" (objects/tool.yaml), which you may not read.'], $this->refusals($draft));
        $this->allow('field.tool.wear.read');
        self::assertStringContainsString('records still hold it (1)', implode(' ', $this->refusals($draft)));
    }

    public function testRecordsReferringToOneTheNewVersionDeletes(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        // Through a cascade: the loan goes with its tool, unless a claim refers to it.
        $metadata->createObject('loan', 'Loan', 'Loans');
        $metadata->createField('loan', 'tool', 'relation', 'Tool', settings: ['target' => 'tool', 'onDelete' => 'cascade']);
        $metadata->createObject('claim', 'Claim', 'Claims');
        $metadata->createField('claim', 'loan', 'relation', 'Loan', settings: ['target' => 'loan', 'onDelete' => 'restrict']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $loan = $records->create(new RecordInput('loan', ['tool' => $this->id('tool', 'SAW')]));
        $records->create(new RecordInput('claim', ['loan' => $loan->id]));
        $this->allow('record.loan.delete');
        $draft = $this->newVersion('1.0.1', 'seeds/tool.yaml', '    - { code: SAW }', '');

        self::assertSame(['It was not tried: it looks at the records of "claim" (seeds), which you may not read, or not all of them.'], $this->refusals($draft));
        $this->allow('record.claim.read');
        self::assertStringContainsString('1 Claims (Loan) still refer to it', implode(' ', $this->refusals($draft)));
    }

    /**
     * A new record takes the default of a unique field its seed leaves out: refused, it would tell
     * that another record holds it.
     */
    public function testARecordTakingTheDefaultOfAUniqueField(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createField('tool', 'slot', 'text', 'Slot', unique: true);
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('tool', 'slot', FieldRestriction::Read);
        $draft = $this->newVersion('1.0.1', 'seeds/tool.yaml', '- { code: SAW }', "- { code: SAW }\n    - { code: AXE }");

        self::assertContains('It was not tried: it looks at the "slot" of the records of "tool" (seeds/tool.yaml), which you may not read.', $this->refusals($draft));
    }

    public function testAnInstallTellsNoMore(): void
    {
        $this->deleteSouth();
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $files = str_replace(['acme/tools', 'acme.tool', 'acme.seed.tool', 'name: tool', '- { code: SAW }'], ['acme/kits', 'acme.kit', 'acme.seed.kit', 'name: kit', '- { code: SAW, region: south }'], self::TOOLS);
        $draft = $drafts->write(self::OWNER, 'acme/kits', $files);

        foreach ([$drafts->preview(...), $drafts->install(...)] as $try) {
            self::assertSame(['It was not tried: it looks at the records of "region" (seeds/tool.yaml), which you may not read, or not all of them.'], self::refused($try, $draft));
        }
        $this->allow('record.region.read');
        self::assertStringContainsString('has the key "south"', implode(' ', self::refused($drafts->preview(...), $draft)));
    }

    public function testWhatLooksAtNoOtherRecordIsTried(): void
    {
        $draft = $this->newVersion('1.0.1', 'seeds/tool.yaml', '- { code: SAW }', '- { code: AXE }');

        self::assertSame([], $this->refusals($draft));
    }

    private function newVersion(string $version, string $path, string $old, string $new): PackageDraft
    {
        self::assertStringContainsString($old, self::TOOLS[$path] ?? '');

        return self::getContainer()->get(PackageDrafts::class)->write(self::OWNER, 'acme/tools', [
            'package.yaml' => str_replace('version: 1.0.0', 'version: '.$version, self::TOOLS['package.yaml']),
            $path => str_replace($old, $new, self::TOOLS[$path] ?? ''),
        ]);
    }

    /**
     * @return list<string>
     */
    private function refusals(PackageDraft $draft): array
    {
        $preview = self::getContainer()->get(PackageDrafts::class)->previewUpgrade($draft);
        self::assertSame([], $preview->conflicts);

        return array_map(strval(...), $preview->refusals);
    }

    /**
     * @param callable(PackageDraft): mixed $try
     *
     * @return list<string>
     */
    private static function refused(callable $try, PackageDraft $draft): array
    {
        try {
            $try($draft);
        } catch (InstallRefused $e) {
            return array_map(strval(...), $e->reasons);
        }
        self::fail('It must be refused.');
    }

    private function deleteSouth(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->delete('region', $this->id('region', 'south'));
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(string $code, array $values): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->update($this->id('tool', $code), new RecordInput('tool', $values));
    }

    private function id(string $object, string $code): string
    {
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each($object) as $record) {
            if ($code === $record->values['code']) {
                return $record->id;
            }
        }
        self::fail(\sprintf('No %s "%s".', $object, $code));
    }

    private function allow(string ...$permissions): void
    {
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($permissions as $permission) {
            $container->get(RbacManagerInterface::class)->assign(self::OWNER, $permission);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier(self::OWNER);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
