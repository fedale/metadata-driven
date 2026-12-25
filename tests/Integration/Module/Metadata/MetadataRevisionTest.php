<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Metadata;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Infrastructure\Cache\MetadataRevision;
use App\Shared\Database\WorkspaceScope;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\CreatesRegistrationForm;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The metadata revision, the part of the cache keys that ties them to a state of the metadata:
 * every write to a metadata table bumps it, in its own transaction, whichever way it is made.
 */
final class MetadataRevisionTest extends KernelTestCase
{
    use CreatesPetObject;
    use CreatesRegistrationForm;

    public function testEveryKindOfMetadataWriteBumpsTheRevision(): void
    {
        $container = self::getContainer();
        $manager = $container->get(MetadataManagerInterface::class);
        $revisions = [$this->revision()];

        self::createPetObject($container);                       // objects and fields
        $revisions[] = $this->revision();
        $manager->saveView('pet', ViewKind::Grid, 'main', "columns: [name]\n");
        $revisions[] = $this->revision();
        self::createRegistrationForm($container);                // a form
        $revisions[] = $this->revision();
        $manager->translate('it', 'object.pet.singular', 'Animale');
        $revisions[] = $this->revision();
        $manager->relabelField('pet', 'name', 'Full name');
        $revisions[] = $this->revision();

        for ($i = 1; $i < \count($revisions); ++$i) {
            self::assertGreaterThan($revisions[$i - 1], $revisions[$i], \sprintf('Write %d did not bump the revision.', $i));
        }
    }

    public function testTheKeyFollowsAChangeMadeInTheSameProcess(): void
    {
        $revision = self::getContainer()->get(MetadataRevision::class);
        $before = $revision->current();
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}\.\d+$/', $before);
        // Read once per request: the same until a change.
        self::assertSame($before, $revision->current());

        self::createPetObject(self::getContainer());

        $after = $revision->current();
        self::assertNotSame($before, $after);
        self::assertSame(strtok($before, '.'), strtok($after, '.'), 'The instance keeps its id.');
    }

    /**
     * Rolled back to a savepoint, the revision goes back too and the next write takes its number
     * again: the registry must not take the definitions of the first for those of the second.
     */
    public function testDuringOneStateTheRevisionIsAskedOnceThenAgain(): void
    {
        $container = self::getContainer();
        $revision = $container->get(MetadataRevision::class);
        $write = static fn () => $container->get(Connection::class)->executeStatement(\sprintf('UPDATE core.metadata_state SET revision = revision + 1 WHERE workspace_id = %s', WorkspaceScope::CURRENT));

        $before = $revision->uncommitted();
        [$first, $second, $nested] = $revision->duringOneState(static function () use ($revision, $write): array {
            $first = $revision->uncommitted();
            $write();

            return [$first, $revision->uncommitted(), $revision->duringOneState($revision->uncommitted(...))];
        });

        self::assertSame([$before, $before, $before], [$first, $second, $nested]);
        self::assertNotSame($before, $revision->uncommitted(), 'What it held ends with it.');
    }

    public function testInsideATransactionTheRegistryFollowsWhatIsWrittenAndRolledBack(): void
    {
        $container = self::getContainer();
        self::createPetObject($container);
        $registry = $container->get(MetadataRegistryInterface::class);
        $connection = $container->get(Connection::class);
        $relabel = static fn (string $label): int|string => $connection->executeStatement("UPDATE core.metadata_object SET label_singular = ? WHERE name = 'pet'", [$label]);
        // As after a rollback in the application: the entities read are forgotten.
        $label = static function () use ($registry, $container): string {
            $container->get('doctrine')->getManager()->clear();

            return $registry->getObject('pet')->labelSingular;
        };
        $revision = $container->get(MetadataRevision::class);

        $connection->beginTransaction();
        try {
            $before = $label();
            $state = $revision->uncommitted();
            self::assertIsString($state);
            self::assertSame($state, $revision->uncommitted());

            $connection->beginTransaction();
            $relabel('First');
            $first = $this->revision();
            $firstState = $revision->uncommitted();
            self::assertSame('First', $label());
            $connection->rollBack();
            self::assertSame($state, $revision->uncommitted());

            $connection->beginTransaction();
            $relabel('Second');
            self::assertSame($first, $this->revision(), 'The number is taken again.');
            self::assertNotSame($firstState, $revision->uncommitted());
            self::assertSame('Second', $label());
            $connection->commit();
        } finally {
            $connection->rollBack();
        }

        self::assertSame($before, $label());
    }

    private function revision(): int
    {
        $revision = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT revision FROM core.metadata_state WHERE workspace_id = '.WorkspaceScope::CURRENT,
        );
        self::assertIsInt($revision);

        return $revision;
    }
}
