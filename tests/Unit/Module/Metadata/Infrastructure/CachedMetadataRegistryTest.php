<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Metadata\Infrastructure;

use App\Module\Metadata\Application\FieldReach;
use App\Module\Metadata\Application\Registry\FormSnapshotLoader;
use App\Module\Metadata\Application\Registry\MetadataSnapshotLoader;
use App\Module\Metadata\Contract\FieldTypeCatalogInterface;
use App\Module\Metadata\Domain\Model\FormDefinition;
use App\Module\Metadata\Domain\Model\ObjectDefinition;
use App\Module\Metadata\Domain\Repository\FormDefinitionRepository;
use App\Module\Metadata\Domain\Repository\ObjectDefinitionRepository;
use App\Module\Metadata\Infrastructure\Cache\CachedMetadataRegistry;
use App\Module\Metadata\Infrastructure\Cache\MetadataRevision;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Uid\Uuid;

final class CachedMetadataRegistryTest extends TestCase
{
    private const string INSTANCE = '0199c0de-0000-7000-8000-000000000001';

    /**
     * A setting added to a field type must reach the fields created before it, even when the
     * snapshot is already cached: the cache would otherwise serve settings without it.
     */
    public function testASettingAddedToATypeRenewsTheCachedSnapshot(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $before = $this->registry($pool, ['display' => 'checkbox']);
        self::assertSame(['display' => 'checkbox'], $before->getObject('pet')->field('vaccinated')->settings);

        // The same cache, after a deploy that gave the boolean type a "default" setting.
        $after = $this->registry($pool, ['display' => 'checkbox', 'default' => false]);
        self::assertSame(['display' => 'checkbox', 'default' => false], $after->getObject('pet')->field('vaccinated')->settings);
    }

    public function testTheSnapshotIsCachedWhileTheTypesDoNotChange(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $this->registry($pool, ['display' => 'checkbox'])->getObject('pet');

        $objects = $this->createMock(ObjectDefinitionRepository::class);
        $objects->expects(self::never())->method('findAll');
        $registry = new CachedMetadataRegistry(
            new MetadataSnapshotLoader($objects, $this->catalog(['display' => 'checkbox']), new FieldReach()),
            new FormSnapshotLoader($this->noForms()),
            $pool,
            $this->createStub(Connection::class),
            $this->catalog(['display' => 'checkbox']),
            $this->revision(self::INSTANCE, 7),
        );
        self::assertTrue($registry->hasObject('pet'));
    }

    /**
     * A change committed elsewhere (another server, the console) bumps the revision in the
     * database: the next request must load the new metadata, though this server's cache still
     * holds the old snapshot and was never told of the change.
     */
    public function testANewRevisionLoadsTheMetadataAgain(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $this->registry($pool, ['display' => 'checkbox'], 'pet')->getObject('pet');

        $registry = $this->registry($pool, ['display' => 'checkbox'], 'dog', revision: 8);

        self::assertTrue($registry->hasObject('dog'));
        self::assertFalse($registry->hasObject('pet'));
    }

    /**
     * Two databases behind one cache pool (a shared Redis, one checkout pointed at another
     * database) must not see each other's metadata, even at the same revision.
     */
    public function testAnotherInstanceDoesNotShareTheCache(): void
    {
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $this->registry($pool, ['display' => 'checkbox'], 'pet')->getObject('pet');

        $other = $this->registry($pool, ['display' => 'checkbox'], 'dog', instance: '0199c0de-0000-7000-8000-000000000002');

        self::assertTrue($other->hasObject('dog'));
        self::assertFalse($other->hasObject('pet'));
    }

    /**
     * A package writes thousands of records in one transaction: the metadata they all read is
     * loaded once, and again only when the state the transaction sees is another.
     */
    public function testInsideATransactionTheSnapshotIsReadAgainOnlyWhenTheStateChanges(): void
    {
        $state = 'instance.7.100';
        $connection = $this->createStub(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$state): mixed {
            return $state;
        });
        $loads = 0;
        $objects = $this->createStub(ObjectDefinitionRepository::class);
        $objects->method('findAll')->willReturnCallback(static function () use (&$loads): array {
            ++$loads;

            return [new ObjectDefinition(Uuid::v7(), 'pet', 'Pet', 'Pets')];
        });
        $registry = new CachedMetadataRegistry(
            new MetadataSnapshotLoader($objects, $this->catalog([]), new FieldReach()),
            new FormSnapshotLoader($this->noForms()),
            new TagAwareAdapter(new ArrayAdapter()),
            $connection,
            $this->catalog([]),
            new MetadataRevision($connection),
        );
        $reads = static function () use ($registry, &$loads): int {
            $loads = 0;
            $registry->getObject('pet');
            $registry->allObjects();

            return $loads;
        };

        self::assertSame(1, $reads());
        self::assertSame(0, $reads());
        $state = 'instance.8.100';
        self::assertSame(1, $reads(), 'a write');
        $state = 'instance.8.101';
        self::assertSame(1, $reads(), 'the same revision, taken again after a savepoint was rolled back');
        $registry->onClear();
        self::assertSame(1, $reads(), 'the entity manager was cleared');
        $state = false;
        self::assertSame(2, $reads(), 'a workspace with no state yet: nothing is kept');
    }

    /**
     * @param array<string, mixed> $booleanDefaults
     */
    private function registry(TagAwareAdapter $pool, array $booleanDefaults, string $object = 'pet', string $instance = self::INSTANCE, int $revision = 7): CachedMetadataRegistry
    {
        $pet = new ObjectDefinition(Uuid::v7(), $object, ucfirst($object), ucfirst($object).'s');
        $pet->addField(Uuid::v7(), 'vaccinated', 'boolean', 'Vaccinated', false, false, []);
        $objects = $this->createStub(ObjectDefinitionRepository::class);
        $objects->method('findAll')->willReturn([$pet]);
        $catalog = $this->catalog($booleanDefaults);

        return new CachedMetadataRegistry(
            new MetadataSnapshotLoader($objects, $catalog, new FieldReach()),
            new FormSnapshotLoader($this->noForms()),
            $pool,
            $this->createStub(Connection::class),
            $catalog,
            $this->revision($instance, $revision),
        );
    }

    private function revision(string $instance, int $revision): MetadataRevision
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['instance' => $instance, 'revision' => $revision]);

        return new MetadataRevision($connection);
    }

    private function noForms(): FormDefinitionRepository
    {
        return new class implements FormDefinitionRepository {
            public function save(FormDefinition $form): void
            {
            }

            public function remove(FormDefinition $form): void
            {
            }

            public function findByName(string $name): ?FormDefinition
            {
                return null;
            }

            public function findAll(): array
            {
                return [];
            }
        };
    }

    /**
     * @param array<string, mixed> $booleanDefaults
     */
    private function catalog(array $booleanDefaults): FieldTypeCatalogInterface
    {
        return new readonly class($booleanDefaults) implements FieldTypeCatalogInterface {
            /**
             * @param array<string, mixed> $booleanDefaults
             */
            public function __construct(private array $booleanDefaults)
            {
            }

            public function supports(string $type): bool
            {
                return 'boolean' === $type;
            }

            public function names(): array
            {
                return ['boolean'];
            }

            public function defaultValue(string $type, array $settings): mixed
            {
                return null;
            }

            public function defaultSettings(string $type): array
            {
                return 'boolean' === $type ? $this->booleanDefaults : [];
            }

            public function fixedSettings(string $type): array
            {
                return [];
            }

            public function isComputed(string $type): bool
            {
                return false;
            }

            public function computedErrors(string $objectName, string $name, string $type, array $settings, array $fields): array
            {
                return [];
            }

            public function computedReferences(string $objectName, string $type, array $settings): array
            {
                return [];
            }

            public function renameComputedReference(string $objectName, string $type, array $settings, string $old, string $new): array
            {
                return $settings;
            }

            public function renameComputedObject(string $type, array $settings, string $old, string $new): array
            {
                return $settings;
            }

            public function conditionValues(string $type, array $settings): ?array
            {
                return 'boolean' === $type ? ['true', 'false'] : null;
            }

            public function isWriteOnly(string $type): bool
            {
                return false;
            }

            public function supportsUnique(string $type): bool
            {
                return true;
            }

            public function isSortable(string $type): bool
            {
                return true;
            }

            public function isSearchable(string $type): bool
            {
                return true;
            }

            public function isNumeric(string $type, array $settings): bool
            {
                return false;
            }

            public function resolveSettings(string $type, array $settings): array
            {
                return $settings + $this->defaultSettings($type);
            }
        };
    }
}
