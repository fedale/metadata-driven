<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Samples\SampleLoader;
use App\Module\Package\Application\Samples\SampleObject;
use App\Module\Package\Application\Samples\SampleRemover;
use App\Module\Package\Application\Samples\SamplesOutdated;
use App\Module\Package\Application\Samples\SamplesReport;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Domain\Exception\SamplesRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The sample records of an installed package (acme/desk), loaded later and removed.
 */
final class SampleRemovalTest extends KernelTestCase
{
    private const string NAME = 'acme/desk';

    public function testAreLoadedLaterRemovedAndLoadedAgain(): void
    {
        $this->install(samples: false);
        self::assertSame(6, $this->loader()->load(self::NAME));
        self::assertSame(['Late again', 'Late parcel', 'Wrong invoice'], $this->names('ticket'));
        self::assertSame($this->id('customer', "Ada's Books"), $this->record('ticket', 'Late parcel')->values['customer']);
        $this->assertRefused('are here already', fn () => $this->loader()->load(self::NAME));

        $report = $this->remover()->remove(self::NAME);

        self::assertSame([6, 0, 0, 0], [$report->removed(), $report->kept(), $report->deleted(), $report->emptied()]);
        // The records the package needs stay.
        self::assertSame([[], [], ['Billing', 'Delivery']], [$this->names('ticket'), $this->names('customer'), $this->names('topic')]);
        $this->assertRefused('No sample records', fn () => $this->remover()->preview(self::NAME));
        self::assertSame(6, $this->loader()->load(self::NAME));
    }

    public function testAPreviewChangesNothing(): void
    {
        $this->install();

        self::assertSame(6, $this->remover()->preview(self::NAME)->removed());
        self::assertSame(6, $this->remover()->preview(self::NAME, true)->removed());

        self::assertCount(3, $this->names('ticket'));
        self::assertNotNull($this->known());
    }

    /**
     * The changed one points at a customer, a topic and another ticket, itself pointing at a topic.
     */
    public function testAChangedSampleStaysWithAllItPointsAt(): void
    {
        $this->install();
        $this->update('ticket', 'Late again', ['due' => '2027-05-01']);

        $report = $this->remover()->remove(self::NAME);

        self::assertSame(['customer' => [1, 0, 1], 'ticket' => [1, 1, 1], 'topic' => [0, 0, 1]], self::stays($report));
        self::assertSame(['Late again', 'Late parcel'], $this->names('ticket'));
        self::assertSame(["Ada's Books"], $this->names('customer'));
        self::assertSame(['Billing', 'Delivery', 'Returns'], $this->names('topic'));
        self::assertSame($this->id('ticket', 'Late parcel'), $this->record('ticket', 'Late again')->values['parent']);

        // They remain known: changed back, or all asked for, they go.
        self::assertSame(['ada'], array_keys($this->known()['acme.customer'] ?? []));
        self::assertSame(4, $this->remover()->remove(self::NAME, true)->removed());
        self::assertNull($this->known());
    }

    /**
     * A relation, then a many-to-many link: neither loses anything.
     */
    public function testARecordOfTheUsersKeepsWhatItPointsAt(): void
    {
        $this->install();
        $mine = $this->create('ticket', ['title' => 'Mine', 'customer' => $this->id('customer', "Bob's Garage"), 'topics' => [$this->id('topic', 'Returns')]]);

        $report = $this->remover()->remove(self::NAME);

        self::assertSame(['customer' => [1, 0, 1], 'ticket' => [3, 0, 0], 'topic' => [0, 0, 1]], self::stays($report));
        self::assertSame(['Mine'], $this->names('ticket'));
        $left = $this->record('ticket', 'Mine');
        self::assertSame([$mine, $this->id('customer', "Bob's Garage"), [$this->id('topic', 'Returns')]], [$left->id, $left->values['customer'], $left->values['topics']]);
    }

    public function testAllOfThemFollowsTheDeleteRules(): void
    {
        $this->install();
        $this->update('customer', "Ada's Books", ['name' => 'Ada']);
        $this->create('ticket', ['title' => 'With Bob', 'customer' => $this->id('customer', "Bob's Garage")]);
        $this->create('ticket', ['title' => 'After it', 'parent' => $this->id('ticket', 'With Bob')]);
        $this->create('ticket', ['title' => 'Returned', 'topics' => [$this->id('topic', 'Returns'), $this->id('topic', 'Billing')]]);

        $preview = $this->remover()->preview(self::NAME, true);
        $report = $this->remover()->remove(self::NAME, true, $preview->fingerprint);

        // The customer cascades to its tickets; a ticket followed and a topic are only let go.
        self::assertEquals([new SampleObject('customer', 2), new SampleObject('ticket', 3, deleted: 1, emptied: 2), new SampleObject('topic', 1)], $report->objects);
        self::assertSame(['After it', 'Returned'], $this->names('ticket'));
        self::assertNull($this->record('ticket', 'After it')->values['parent']);
        self::assertSame([$this->id('topic', 'Billing')], $this->record('ticket', 'Returned')->values['topics']);
        self::assertSame([], $this->names('customer'));
    }

    /**
     * An object of the user's holds a ticket: the customer, whose delete would take it along, stays too.
     */
    public function testARestrictRelationHoldsASampleAndWhatWouldDeleteIt(): void
    {
        $this->install();
        $this->object('visit', ['ticket' => ['relation', ['target' => 'ticket', 'onDelete' => 'restrict', 'inverseName' => 'visits', 'inverseLabel' => 'Visits']]]);
        $this->create('visit', ['name' => 'Tuesday', 'ticket' => $this->id('ticket', 'Late parcel')]);

        $report = $this->remover()->remove(self::NAME, true);

        self::assertSame(['customer' => [1, 0, 1], 'ticket' => [2, 0, 1], 'topic' => [1, 0, 0]], self::stays($report));
        self::assertSame(['Late parcel'], $this->names('ticket'));
        self::assertSame(["Ada's Books"], $this->names('customer'));
        self::assertSame(['late'], array_keys($this->known()['acme.ticket'] ?? []));
    }

    public function testFollowsWhatWasRenamedHere(): void
    {
        $this->install();
        $this->renameAll();

        $report = $this->remover()->remove(self::NAME);
        self::assertSame([6, 0], [$report->removed(), $report->kept()]);

        self::assertSame(6, $this->loader()->load(self::NAME));
        $subjects = array_map(static fn (RecordOutput $record): mixed => $record->values['subject'], $this->all('request'));
        sort($subjects);
        self::assertSame(['Late again', 'Late parcel', 'Wrong invoice'], $subjects);
    }

    public function testAnUpgradeThatDroppedThemLeavesThemRemovable(): void
    {
        $this->install();
        self::getContainer()->get(PackageUpgrader::class)->upgrade(self::withoutSamples('1.1.0'), 'test');

        self::assertSame(6, $this->remover()->remove(self::NAME)->removed());
        $this->assertRefused('1.1.0 has no sample records', fn () => $this->loader()->load(self::NAME));
    }

    public function testThoseAnUpgradeBroughtAreLoadedLater(): void
    {
        $this->install(self::withoutSamples('1.0.0'), false);
        $this->assertRefused('has no sample records', fn () => $this->loader()->load(self::NAME));
        self::getContainer()->get(PackageUpgrader::class)->upgrade(self::changed([], '1.1.0'), 'test');

        self::assertSame(6, $this->loader()->load(self::NAME));
    }

    /**
     * A field required since: nothing is loaded, not even what comes before.
     */
    public function testLoadingIsAllOrNothing(): void
    {
        $this->install(samples: false);
        self::getContainer()->get(MetadataManagerInterface::class)->createField('ticket', 'reason', 'text', 'Reason', required: true);

        $this->assertRefused('reason', fn () => $this->loader()->load(self::NAME));

        self::assertSame([[], ['Billing', 'Delivery']], [$this->names('customer'), $this->names('topic')]);
        self::assertNull($this->known());
    }

    /**
     * Its records may come back: what they point at stays, though no delete rule looks at them.
     */
    public function testAnArchivedObjectKeepsItsSamplesAndWhatTheyPointAt(): void
    {
        $this->install();
        $this->archiveTickets();

        $report = $this->remover()->remove(self::NAME);
        self::assertSame(['customer' => [0, 0, 2], 'topic' => [0, 0, 1]], self::stays($report));
        self::assertSame([0, 3, 6], [$report->removed(), $report->archived, $report->kept()]);

        self::getContainer()->get(MetadataManagerInterface::class)->restoreObject('ticket');
        self::assertSame(6, $this->remover()->remove(self::NAME)->removed());
    }

    public function testThoseOfAnArchivedObjectAreNotLoaded(): void
    {
        $this->install(samples: false);
        $this->archiveTickets();

        $this->assertRefused('archived or deleted here: acme.ticket', fn () => $this->loader()->load(self::NAME));
        self::assertSame([], $this->names('customer'));
    }

    public function testThoseDeletedOneByOneAreForgotten(): void
    {
        $this->install();
        foreach (['ticket', 'customer'] as $object) {
            foreach ($this->all($object) as $record) {
                self::getContainer()->get(RecordManagerInterface::class)->delete($object, $record->id);
            }
        }
        self::getContainer()->get(RecordManagerInterface::class)->delete('topic', $this->id('topic', 'Returns'));

        self::assertSame([], $this->remover()->preview(self::NAME)->objects);
        self::assertSame(6, $this->loader()->load(self::NAME));
    }

    public function testWhatChangedSinceThePreviewIsNotRemoved(): void
    {
        $this->install();
        $confirmed = $this->remover()->preview(self::NAME, true);
        // As many records, not the same ones.
        $this->create('ticket', ['title' => 'Mine', 'customer' => $this->id('customer', "Bob's Garage")]);

        try {
            $this->remover()->remove(self::NAME, true, $confirmed->fingerprint);
            self::fail('The user confirmed something else.');
        } catch (SamplesOutdated $e) {
            self::assertSame(1, $e->report->deleted());
        }
        self::assertCount(4, $this->names('ticket'));
    }

    public function testFromTheConsole(): void
    {
        $this->install(samples: false);
        $load = $this->command('metadata:package:samples:load');
        $load->execute(['package' => self::NAME]);
        $load->assertCommandIsSuccessful();
        self::assertStringContainsString('6 sample record(s) of acme/desk loaded', $load->getDisplay());
        self::assertSame(1, $load->execute(['package' => self::NAME]));

        $this->update('customer', "Bob's Garage", ['name' => 'Bob']);
        $remove = $this->command('metadata:package:samples:remove');
        $remove->execute(['package' => self::NAME, '--dry-run' => true]);
        $remove->assertCommandIsSuccessful();
        self::assertStringContainsString('5 sample record(s) would be removed', $remove->getDisplay());
        self::assertCount(3, $this->names('ticket'));

        $remove->execute(['package' => self::NAME]);
        self::assertStringContainsString('5 sample record(s) of acme/desk removed, 1 kept', $remove->getDisplay());
        self::assertSame(1, $remove->execute(['package' => self::NAME, '--all' => true, '--confirm' => 'acme/disk']));
        self::assertSame(['Bob'], $this->names('customer'));
        $remove->execute(['package' => self::NAME, '--all' => true, '--confirm' => self::NAME]);
        $remove->assertCommandIsSuccessful();
        self::assertSame([], $this->names('customer'));
        self::assertSame(1, $remove->execute(['package' => 'acme/none']));
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find($name));
    }

    /**
     * @param callable(): mixed $operation
     */
    private function assertRefused(string $reason, callable $operation): void
    {
        try {
            $operation();
        } catch (SamplesRefused $e) {
            self::assertStringContainsString($reason, $e->getMessage());

            return;
        }
        self::fail('Must be refused: '.$reason);
    }

    /**
     * @return array<string, array{int, int, int}> object => removed, changed, held
     */
    private static function stays(SamplesReport $report): array
    {
        $stays = [];
        foreach ($report->objects as $object) {
            $stays[$object->name] = [$object->removed, $object->changed, $object->held];
        }

        return $stays;
    }

    private function install(?Package $package = null, bool $samples = true): void
    {
        self::getContainer()->get(PackageInstaller::class)->install($package ?? ExamplePackage::desk(), ExamplePackage::DESK, samples: $samples);
    }

    private function loader(): SampleLoader
    {
        return self::getContainer()->get(SampleLoader::class);
    }

    private function remover(): SampleRemover
    {
        return self::getContainer()->get(SampleRemover::class);
    }

    /**
     * @return array<string, array<string, array{id: string, prints: array<string, string>}>>|null
     */
    private function known(): ?array
    {
        return self::getContainer()->get(PackageInstallationRepository::class)->findByName(self::NAME)?->getSamples();
    }

    /**
     * @param array<string, array{string, array<string, mixed>}> $fields
     */
    private function object(string $name, array $fields): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject($name, ucfirst($name), ucfirst($name).'s');
        $metadata->createField($name, 'name', 'text', 'Name');
        foreach ($fields as $field => [$type, $settings]) {
            $metadata->createField($name, $field, $type, ucfirst($field), settings: $settings);
        }
    }

    private function archiveTickets(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        // The count of the tickets reads them.
        $metadata->archiveField('customer', 'tickets_open');
        $metadata->archiveObject('ticket');
    }

    private function renameAll(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->renameField('ticket', 'title', 'subject');
        $metadata->renameField('ticket', 'customer', 'client');
        $metadata->renameObject('ticket', 'request');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function create(string $object, array $values): string
    {
        return self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput($object, $values))->id;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(string $object, string $label, array $values): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->update($this->id($object, $label), new RecordInput($object, $values));
    }

    private function id(string $object, string $label): string
    {
        return $this->record($object, $label)->id;
    }

    private function record(string $object, string $label): RecordOutput
    {
        return self::getContainer()->get(RecordFinderInterface::class)->findBy($object, 'ticket' === $object ? 'title' : 'name', $label) ?? self::fail(\sprintf('No %s "%s".', $object, $label));
    }

    /**
     * @return list<RecordOutput>
     */
    private function all(string $object): array
    {
        return iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each($object), false);
    }

    /**
     * @return list<mixed>
     */
    private function names(string $object): array
    {
        $names = array_map(static fn (RecordOutput $record): mixed => $record->values['ticket' === $object ? 'title' : 'name'] ?? null, $this->all($object));
        sort($names);

        return $names;
    }

    private static function withoutSamples(string $version): Package
    {
        return self::changed(array_fill_keys(['seeds/customer_sample.yaml', 'seeds/ticket_sample.yaml', 'seeds/topic_sample.yaml'], null), $version);
    }

    /**
     * @param array<string, array<string, mixed>|null> $changes path => what changes in its spec, null to take the document away
     */
    private static function changed(array $changes, string $version): Package
    {
        $package = ExamplePackage::desk();
        $documents = [];
        foreach ($package->documents as $document) {
            if (!\array_key_exists($document->path, $changes)) {
                $documents[] = $document;
            } elseif (null !== $changes[$document->path]) {
                $documents[] = new Document($document->kind, $document->id, $changes[$document->path] + $document->spec, $document->path);
            }
        }
        $manifest = $package->manifest;

        return new Package(new Document($manifest->kind, $manifest->id, ['version' => $version] + $manifest->spec, $manifest->path), $documents, $package->directory);
    }
}
