<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\Draft\InstalledPackageDrafts;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Source\OpenedPackage;
use App\Module\Package\Application\Uninstall\PackageUninstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\ExamplePackage;
use Doctrine\ORM\EntityManagerInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The sample records of a package (acme/desk): written only if asked for, never by an upgrade.
 */
final class SampleRecordsTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testAreLeftOutUnlessAskedFor(): void
    {
        $report = $this->install();

        self::assertSame([2, 6, false], [$report->records, $report->samples, $report->samplesLoaded]);
        self::assertSame(['Billing', 'Delivery'], $this->names('topic'));
        self::assertSame([], $this->names('customer'));
        self::assertNull($this->samples());
    }

    public function testPointAtEachOtherAndAtTheRecordsThePackageNeeds(): void
    {
        $report = $this->install(samples: true);

        self::assertSame([2, 6, true], [$report->records, $report->samples, $report->samplesLoaded]);
        self::assertSame(['Billing', 'Delivery', 'Returns'], $this->names('topic'));
        self::assertSame(["Ada's Books", "Bob's Garage"], $this->names('customer'));
        $late = $this->record('ticket', 'title', 'Late parcel');
        $again = $this->record('ticket', 'title', 'Late again');
        self::assertSame($this->record('customer', 'name', "Ada's Books")->id, $late->values['customer']);
        self::assertSame($late->id, $again->values['parent']);
        self::assertEqualsCanonicalizing([$this->record('topic', 'name', 'Delivery')->id, $this->record('topic', 'name', 'Returns')->id], $late->values['topics']);
        // Which records they are is kept: by their keys in the package.
        $samples = $this->samples() ?? [];
        self::assertSame($late->id, $samples['acme.ticket']['late']['id'] ?? null);
        self::assertSame(['returns'], array_keys($samples['acme.topic'] ?? []));
        self::assertArrayNotHasKey('acme.customer.tickets_open', $samples['acme.customer']['ada']['prints'] ?? []);
    }

    /**
     * The 28th already in Rome, still the 27th in UTC.
     */
    public function testTheirDatesCountFromTheDayInTheWorkspacesTimeZone(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-27 23:30:00 UTC'));
        self::getContainer()->get(PreferenceSettings::class)->save(PreferenceLevel::System, ['timezone' => 'Europe/Rome']);

        $this->install(samples: true);

        $late = $this->record('ticket', 'title', 'Late parcel');
        self::assertSame('2027-01-09', self::date($late->values['due'], 'Y-m-d'));
        self::assertSame('2026-12-28 08:30', self::date($late->values['called_at'], 'Y-m-d H:i'));
        $again = $this->record('ticket', 'title', 'Late again');
        self::assertSame('2026-12-21', self::date($again->values['due'], 'Y-m-d'));
        self::assertSame('2026-01-15 08:00', self::date($again->values['called_at'], 'Y-m-d H:i'));
    }

    /**
     * A sample that does not fit: its trial says so, and the package can be installed without them.
     */
    public function testATrialGoesThroughThemWhateverIsAsked(): void
    {
        $package = self::changed(['seeds/customer_sample.yaml' => ['records' => [['_key' => 'ada', 'name' => null], ['_key' => 'bob', 'name' => 'Bob']]]]);

        $trial = $this->install($package, dryRun: true);
        self::assertStringContainsString('seeds/customer_sample.yaml: spec.records.0', implode(' ', array_map(strval(...), $trial->samplesRefused)));
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('ticket'));

        try {
            $this->install($package, samples: true);
            self::fail('A sample that does not fit rolls back the install that asked for it.');
        } catch (InstallRefused) {
            self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('ticket'));
        }
        self::assertSame([], $this->install($package)->samplesRefused);
        self::assertSame(['Billing', 'Delivery'], $this->names('topic'));
    }

    public function testOfARequiredPackageAreNotLoadedAlong(): void
    {
        $visits = new Package(new Document(DocumentKind::Package, 'other/visits', [
            'version' => '1.0.0', 'label' => 'Visits', 'license' => 'MIT', 'requires' => ['format' => 'metadata-driven/v2', 'acme/desk' => '^1.0'], 'resources' => ['objects/*.yaml', 'seeds/*.yaml'],
        ], 'package.yaml'), [
            new Document(DocumentKind::Object, 'other.visit', ['name' => 'visit', 'label' => 'Visit', 'plural' => 'Visits', 'fields' => [
                ['id' => 'other.visit.topic', 'name' => 'topic', 'label' => 'Topic', 'type' => 'relation', 'settings' => ['target' => 'acme.topic']],
            ]], 'objects/visit.yaml'),
            new Document(DocumentKind::Seed, 'other.seed.visit_sample', ['object' => 'other.visit', 'mode' => 'sample', 'records' => [['_key' => 'first', 'topic' => 'Billing']]], 'seeds/visit_sample.yaml'),
        ]);

        $reports = self::getContainer()->get(PackageInstaller::class)->installAll([new OpenedPackage(ExamplePackage::desk(), ExamplePackage::DESK, null), new OpenedPackage($visits, 'test', null)], samples: true);

        self::assertSame([false, true], array_map(static fn (InstallReport $report): bool => $report->samplesLoaded, $reports));
        self::assertSame([], $this->names('customer'));
        $visit = iterator_to_array($this->finder()->each('visit'), false);
        self::assertSame([$this->record('topic', 'name', 'Billing')->id], array_map(static fn (RecordOutput $record): mixed => $record->values['topic'], $visit));
    }

    public function testAnUpgradeBringingThemWritesNoneAndSaysSo(): void
    {
        $this->install(self::withoutSamples());

        $preview = $this->upgrader()->preview(self::changed([], '1.1.0'));
        $report = $this->upgrader()->upgrade(self::changed([], '1.1.0'), 'test');

        self::assertSame([6, 6], [$preview->samples, $report->samples]);
        self::assertSame([], $report->applied);
        self::assertSame([], $this->names('customer'));
        self::assertNull($this->samples());
    }

    public function testAnUpgradeLeavesThoseLoadedAsTheyAre(): void
    {
        $this->install(samples: true);
        $loaded = $this->samples();

        $report = $this->upgrader()->upgrade(self::changed([
            'seeds/customer_sample.yaml' => ['records' => [['_key' => 'ada', 'name' => 'Ada, renamed'], ['_key' => 'eve', 'name' => 'Eve']]],
            'seeds/ticket_sample.yaml' => null,
        ], '1.1.0'), 'test');

        self::assertSame([[], 0], [$report->applied, $report->samples]);
        self::assertSame(["Ada's Books", "Bob's Garage"], $this->names('customer'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertEquals($loaded, $this->samples());

        // Nor does one without any.
        $this->upgrader()->upgrade(self::withoutSamples('1.2.0'), 'test');
        self::assertCount(3, $this->names('ticket'));
        self::assertEquals($loaded, $this->samples());
    }

    public function testAnUninstallTellsThoseChangedFromThoseThatWereNot(): void
    {
        $this->install(samples: true);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $bob = $this->record('customer', 'name', "Bob's Garage");
        $records->update($bob->id, new RecordInput('customer', ['name' => 'Bob']));
        // One more ticket of Ada's: her count changes, she does not. Nor by a rename.
        $records->create(new RecordInput('ticket', ['title' => 'Mine', 'customer' => $this->record('customer', 'name', "Ada's Books")->id]));
        self::getContainer()->get(MetadataManagerInterface::class)->renameField('ticket', 'title', 'subject');

        $report = self::getContainer()->get(PackageUninstaller::class)->preview('acme/desk');

        $counts = [];
        foreach ($report->objects as $object) {
            $counts[$object->name] = [$object->records, $object->userRecords()];
        }
        ksort($counts);
        self::assertSame(['customer' => [2, 1], 'ticket' => [4, 1], 'topic' => [3, 0]], $counts);
    }

    public function testTheNextVersionWrittenFromAnInstalledDraftKeepsThem(): void
    {
        $files = [];
        foreach (['package.yaml', ...array_map(static fn (string $path): string => substr($path, \strlen(ExamplePackage::DESK) + 1), [...glob(ExamplePackage::DESK.'/*/*') ?: []])] as $path) {
            $files[$path] = (string) file_get_contents(ExamplePackage::DESK.'/'.$path);
        }
        $drafts = self::getContainer()->get(PackageDrafts::class);
        $report = $drafts->install($drafts->write('admin@example.com', 'acme/desk', $files), samples: true);
        self::assertTrue($report->samplesLoaded);
        $this->signInWith(Permissions::ADMINISTER, 'record.topic.read', 'record.customer.read', 'record.ticket.read');
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $exported = self::getContainer()->get(InstalledPackageDrafts::class)->export('admin@example.com', 'acme/desk', true);

        self::assertSame([], $drafts->problems($exported->draft));
        self::assertStringContainsString("_key: ada\n", $exported->draft->files['seeds/customer_sample.yaml']);
        self::assertStringNotContainsString('key: null', $exported->draft->files['seeds/customer_sample.yaml']);
        self::assertStringStartsWith('_key,', $exported->draft->files['seeds/tickets.csv']);
        self::assertStringContainsString('+12 days', $exported->draft->files['seeds/tickets.csv']);
    }

    public function testRecordsAreExportedAsSamples(): void
    {
        $this->install(samples: true);

        $package = $this->export([], ['topic', 'customer', 'ticket']);
        $seed = array_values(array_filter($package->documents, static fn (Document $document): bool => 'seeds/ticket_sample.yaml' === $document->path))[0] ?? null;
        self::assertSame(['object' => 'acme.ticket', 'mode' => 'sample', 'source' => 'seeds/ticket_sample.csv'], $seed?->spec);
        $csv = (string) stream_get_contents($package->open('seeds/ticket_sample.csv') ?? self::fail('No CSV file.'));
        self::assertStringStartsWith('_key,title,customer,parent,topics,due,called_at', $csv);
        self::assertMatchesRegularExpression('/^ticket-\d,"Late again",customer-\d,ticket-\d,topic-\d,/m', $csv);

        // The examples are no records the package needs: a seed leaves them out.
        $topics = $this->export(['topic' => null], []);
        self::assertSame("name\nBilling\nDelivery\n", stream_get_contents($topics->open('seeds/topic.csv') ?? self::fail('No CSV file.')));

        foreach ([[['topic' => null], ['topic']], [['topic' => null], ['customer', 'ticket']]] as $i => [$seeds, $samples]) {
            try {
                $this->export($seeds, $samples);
                self::fail('Case '.$i.' must be refused.');
            } catch (InvalidExport $e) {
                self::assertStringContainsString(['one of the two', 'a sample record of its package'][$i], $e->getMessage());
            }
        }
    }

    public function testFromTheConsole(): void
    {
        $install = new CommandTester((new Application(self::bootKernel()))->find('metadata:package:install'));

        $install->execute(['package' => ExamplePackage::DESK, '--dry-run' => true]);
        $install->assertCommandIsSuccessful();
        self::assertStringContainsString('6, not loaded (--with-samples)', $install->getDisplay());

        $install->execute(['package' => ExamplePackage::DESK, '--with-samples' => true]);
        $install->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Sample records\s+6\s*\n/', $install->getDisplay());
        self::assertCount(3, $this->names('ticket'));
    }

    private function signInWith(string ...$permissions): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('admin@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($permissions as $permission) {
            $container->get(RbacManagerInterface::class)->assign('admin@example.com', $permission);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('admin@example.com');
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function install(?Package $package = null, bool $dryRun = false, bool $samples = false): InstallReport
    {
        return self::getContainer()->get(PackageInstaller::class)->install($package ?? ExamplePackage::desk(), ExamplePackage::DESK, $dryRun, $samples);
    }

    /**
     * @param array<string, string|null> $seeds
     * @param list<string>               $samples
     */
    private function export(array $seeds, array $samples): Package
    {
        return self::getContainer()->get(PackageExporter::class)->export(new ExportPackageCommand('acme/desk', '1.1.0', ['customer', 'topic', 'ticket'], seeds: $seeds, samples: $samples));
    }

    private function upgrader(): PackageUpgrader
    {
        return self::getContainer()->get(PackageUpgrader::class);
    }

    private function finder(): RecordFinderInterface
    {
        return self::getContainer()->get(RecordFinderInterface::class);
    }

    /**
     * @return array<string, array<string, array{id: string, prints: array<string, string>}>>|null
     */
    private function samples(): ?array
    {
        return self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/desk')?->getSamples();
    }

    /**
     * @return list<string>
     */
    private function names(string $object): array
    {
        $names = [];
        foreach ($this->finder()->each($object) as $record) {
            $name = $record->values['ticket' === $object ? 'title' : 'name'] ?? null;
            self::assertIsString($name);
            $names[] = $name;
        }
        sort($names);

        return $names;
    }

    private function record(string $object, string $field, string $value): RecordOutput
    {
        return $this->finder()->findBy($object, $field, $value) ?? self::fail(\sprintf('No %s "%s".', $object, $value));
    }

    private static function date(mixed $date, string $format): string
    {
        self::assertInstanceOf(\DateTimeInterface::class, $date);

        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'))->format($format);
    }

    private static function withoutSamples(string $version = '1.0.0'): Package
    {
        return self::changed(array_fill_keys(['seeds/customer_sample.yaml', 'seeds/ticket_sample.yaml', 'seeds/topic_sample.yaml'], null), $version);
    }

    /**
     * @param array<string, array<string, mixed>|null> $changes path => what changes in its spec, null to take the document away
     */
    private static function changed(array $changes, string $version = '1.0.0'): Package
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
