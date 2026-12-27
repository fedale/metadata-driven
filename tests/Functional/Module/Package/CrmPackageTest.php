<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Record\Application\Import\RecordImporter;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\FormRecordManagerInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Domain\Exception\ImportRefused;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\PackageFormat\DocumentCodec;
use Fedale\PackageFormat\PackageDirectory;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The fedale/crm package of the catalog, installed on an empty workspace and used as its users
 * do: each acceptance criterion of its specification, and the limits its README tells.
 *
 * The package lives in the catalog's repository: CRM_PACKAGE_DIR names its version's directory,
 * and without it, or a checkout next to this one, there is nothing to test.
 */
final class CrmPackageTest extends WebTestCase
{
    use SignsIn;

    private const array WORKFLOWS = [
        'CRM: opportunity rules', 'CRM: first stage', 'CRM: stage history is append-only', 'CRM: one primary contact',
        'CRM: date of the marketing consent', 'CRM: possible duplicate company', 'CRM: possible duplicate person',
    ];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $directory = $_SERVER['CRM_PACKAGE_DIR'] ?? \dirname(__DIR__, 5).'/metadata-driven-packages/packages/fedale/crm/1.0.0';
        if (!\is_string($directory) || !is_file($directory.'/package.yaml')) {
            self::markTestSkipped('No fedale/crm package here: name its directory in CRM_PACKAGE_DIR.');
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $container = self::getContainer();
        $container->get(PackageInstaller::class)->install(new PackageDirectory(new DocumentCodec())->read($directory), $directory);
        foreach (['admin@example.com' => Permissions::SUPER_ADMIN_ROLE, 'seller@example.com' => 'ROLE_CRM_USER'] as $email => $role) {
            $container->get(UserManagerInterface::class)->createUser($email, self::PASSWORD, 'Ada', 'Lovelace');
            $container->get(PermissionSynchronizer::class)->syncAll();
            $container->get(RbacManagerInterface::class)->assign($email, $role);
        }
        $this->actAs('admin@example.com');
        foreach (self::WORKFLOWS as $name) {
            $manager = $container->get(WorkflowManager::class);
            $manager->activate($container->get(WorkflowRepository::class)->findByName($name) ?? self::fail(\sprintf('No workflow "%s".', $name)));
        }
        // Typed in another case than the account's address.
        $this->create('member', ['name' => 'Sam Seller', 'email' => 'Seller@Example.com']);
        $this->actAs('seller@example.com');
    }

    public function testWinningSetsTheProbabilityTheDateAndOneLineOfHistory(): void
    {
        $deal = $this->create('opportunity', ['name' => 'Deal', 'stage' => 'proposal', 'close_date' => '2030-01-31']);
        self::assertEquals(60, $deal->get('probability'));
        self::assertSame([[null, 'proposal']], $this->history($deal->id));

        $won = $this->update('opportunity', $deal->id, ['stage' => 'won']);

        self::assertEquals(100, $won->get('probability'));
        self::assertNotNull($won->get('closed_at'));
        self::assertEquals($deal->get('close_date'), $won->get('close_date'));
        self::assertSame([[null, 'proposal'], ['proposal', 'won']], $this->history($deal->id));
        $sam = $this->all('member')[0]->id;
        self::assertSame([$sam, $sam], array_map(static fn (RecordOutput $line): mixed => $line->get('changed_by'), $this->all('stage_history')));

        // The same stage again, or another field: no line.
        $this->update('opportunity', $deal->id, ['stage' => 'won', 'name' => 'Big deal']);
        self::assertCount(2, $this->history($deal->id));
    }

    public function testTheProbabilityIsTheUsersButForWonAndLost(): void
    {
        $deal = $this->create('opportunity', ['name' => 'Deal']);
        self::assertSame('new', $deal->get('stage'));
        self::assertEquals(10, $deal->get('probability'));
        self::assertEquals(35, $this->update('opportunity', $deal->id, ['probability' => 35])->get('probability'));
        self::assertEquals(35, $this->update('opportunity', $deal->id, ['name' => 'Same stage'])->get('probability'));
        self::assertEquals(40, $this->update('opportunity', $deal->id, ['stage' => 'meeting'])->get('probability'));

        $this->update('opportunity', $deal->id, ['stage' => 'won']);
        self::assertEquals(100, $this->update('opportunity', $deal->id, ['probability' => 50])->get('probability'));
        self::assertEquals(0, $this->update('opportunity', $deal->id, ['stage' => 'lost', 'lost_reason' => 'price', 'probability' => 50])->get('probability'));
        self::assertEquals(100, $this->create('opportunity', ['name' => 'Won', 'stage' => 'won', 'probability' => 5])->get('probability'));
    }

    public function testLosingTakesAReasonOverTheApiToo(): void
    {
        $deal = $this->create('opportunity', ['name' => 'Deal', 'stage' => 'proposal']);
        $this->assertRefused('', fn () => $this->update('opportunity', $deal->id, ['stage' => 'lost']));

        $this->actAs('admin@example.com');
        $key = self::getContainer()->get(ApiKeyManager::class)->create('Sync', 'ROLE_CRM_USER', null, null);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $patch = function (array $values) use ($deal, $key): void {
            $this->client->jsonRequest('PATCH', '/api/v1/objects/opportunity/records/'.$deal->id, ['values' => $values], ['HTTP_AUTHORIZATION' => 'Bearer '.$key->token]);
        };
        $patch(['stage' => 'lost']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('needs the reason of the loss', (string) $this->client->getResponse()->getContent());
        self::assertSame('proposal', $this->find('opportunity', $deal->id)->get('stage'));
        self::assertCount(1, $this->history($deal->id));

        $patch(['stage' => 'lost', 'lost_reason' => 'timing']);
        self::assertResponseIsSuccessful();
        self::assertSame([[null, 'proposal'], ['proposal', 'lost']], $this->history($deal->id));
    }

    public function testReopeningEmptiesTheDateAndTheReason(): void
    {
        $deal = $this->create('opportunity', ['name' => 'Deal', 'stage' => 'lost', 'lost_reason' => 'price', 'close_date' => '2030-01-31']);
        self::assertNotNull($deal->get('closed_at'));

        $open = $this->update('opportunity', $deal->id, ['stage' => 'meeting']);

        self::assertNull($open->get('closed_at'));
        self::assertNull($open->get('lost_reason'));
        self::assertEquals(40, $open->get('probability'));
        self::assertNotNull($open->get('close_date'));
    }

    public function testAnImportMayGiveItsOwnClosingDate(): void
    {
        $file = $this->csv("name,stage,closed_at\nOld deal,won,2019-05-04 10:00\n");
        self::getContainer()->get(RecordImporter::class)->import('opportunity', $file);

        $deal = $this->all('opportunity')[0];
        self::assertStringContainsString('2019-05-04', (string) json_encode($deal->get('closed_at')));
        self::assertEquals(100, $deal->get('probability'));
    }

    /**
     * The limit the README tells: each row starts a run, and a workspace has 100 a minute.
     */
    public function testAnImportPastTheRunsOfAMinuteIsRefused(): void
    {
        $file = $this->csv("name\n".implode("\n", array_map(static fn (int $i): string => 'Deal '.$i, range(1, 120)))."\n");

        $this->expectException(ImportRefused::class);
        self::getContainer()->get(RecordImporter::class)->import('opportunity', $file);
    }

    public function testAnAmountNeedsItsCurrency(): void
    {
        $this->assertRefused('', fn () => $this->create('opportunity', ['name' => 'Deal', 'amount' => 1000]));
        $deal = $this->create('opportunity', ['name' => 'Deal', 'amount' => 1000, 'currency' => 'EUR']);
        $this->assertRefused('', fn () => $this->update('opportunity', $deal->id, ['currency' => null]));
    }

    public function testASecondPrimaryContactLeavesOne(): void
    {
        [$ada, $bob] = [$this->create('person', ['first_name' => 'Ada'])->id, $this->create('person', ['first_name' => 'Bob'])->id];
        $deal = $this->create('opportunity', ['name' => 'Deal'])->id;
        $first = $this->create('opportunity_contact', ['opportunity' => $deal, 'person' => $ada, 'is_primary' => true])->id;
        $second = $this->create('opportunity_contact', ['opportunity' => $deal, 'person' => $bob, 'is_primary' => true])->id;
        self::assertSame([$second], $this->primaries());
        $this->update('opportunity_contact', $first, ['is_primary' => true]);
        self::assertSame([$first], $this->primaries());

        // Another opportunity has its own.
        $other = $this->create('opportunity', ['name' => 'Other'])->id;
        $this->create('opportunity_contact', ['opportunity' => $other, 'person' => $ada, 'is_primary' => true]);
        self::assertCount(2, $this->primaries());
    }

    public function testTheOpportunitysFormWritesItsContactsAndKeepsOnePrimary(): void
    {
        [$ada, $bob] = [$this->create('person', ['first_name' => 'Ada'])->id, $this->create('person', ['first_name' => 'Bob'])->id];
        $forms = self::getContainer()->get(FormRecordManagerInterface::class);
        $row = static fn (?string $id, string $person, bool $primary): FormNodeInput => new FormNodeInput($id, ['person' => $person, 'is_primary' => $primary]);
        $deal = $forms->save('crm_opportunity', null, new FormNodeInput(null, ['name' => 'Deal', 'stage' => 'new'], [], ['contacts' => [$row(null, $ada, false), $row(null, $bob, true)]]));
        [$first, $second] = array_map(static fn (RecordOutput $contact): string => $contact->id, $this->all('opportunity_contact'));
        self::assertSame([$second], $this->primaries());

        // Every row is sent: the new primary ticked, the one before unticked.
        $forms->save('crm_opportunity', $deal, new FormNodeInput($deal, ['name' => 'Deal', 'stage' => 'new'], [], ['contacts' => [$row($first, $ada, true), $row($second, $bob, false)]]));
        self::assertSame([$first], $this->primaries());

        // Both left ticked: one stays all the same.
        $forms->save('crm_opportunity', $deal, new FormNodeInput($deal, ['name' => 'Deal', 'stage' => 'new'], [], ['contacts' => [$row($first, $ada, true), $row($second, $bob, true)]]));
        self::assertCount(1, $this->primaries());
    }

    public function testTheSamePersonTwiceIsRefusedAndOneOfAnotherCompanyIsNot(): void
    {
        [$acme, $consulting] = [$this->create('company', ['name' => 'Acme'])->id, $this->create('company', ['name' => 'Consulting'])->id];
        $ada = $this->create('person', ['first_name' => 'Ada', 'company' => $consulting])->id;
        $deal = $this->create('opportunity', ['name' => 'Deal', 'company' => $acme])->id;
        $this->create('opportunity_contact', ['opportunity' => $deal, 'person' => $ada]);

        $this->expectException(RecordValidationFailed::class);
        $this->create('opportunity_contact', ['opportunity' => $deal, 'person' => $ada, 'role' => 'technical']);
    }

    public function testDeletingAMemberKeepsWhatWasTheirs(): void
    {
        $sam = $this->all('member')[0]->id;
        $company = $this->create('company', ['name' => 'Acme', 'owner' => $sam])->id;
        $deal = $this->create('opportunity', ['name' => 'Deal', 'owner' => $sam])->id;
        $task = $this->create('task', ['title' => 'Call', 'assignee' => $sam])->id;
        self::assertSame($sam, $this->all('stage_history')[0]->get('changed_by'));

        $this->actAs('admin@example.com');
        self::getContainer()->get(RecordManagerInterface::class)->delete('member', $sam);

        self::assertNull($this->find('company', $company)->get('owner'));
        self::assertNull($this->find('opportunity', $deal)->get('owner'));
        self::assertNull($this->find('task', $task)->get('assignee'));
        self::assertNull($this->all('stage_history')[0]->get('changed_by'));
    }

    public function testADuplicateIsSavedAndTold(): void
    {
        $this->create('company', ['name' => 'Acme', 'domain' => 'www.Acme.com']);
        $this->create('person', ['first_name' => 'Ada', 'email' => 'Ada@acme.com']);
        self::assertSame([], $this->notifications());

        $this->create('company', ['name' => 'Acme bis', 'domain' => 'acme.com']);
        $this->create('person', ['first_name' => 'Ada bis', 'email' => ' ada@ACME.com ']);

        self::assertCount(2, $this->all('company'));
        self::assertCount(2, $this->all('person'));
        self::assertSame(['Possible duplicate: Acme bis', 'Possible duplicate: Ada bis'], $this->notifications());
        $this->assertRefused('domain', fn () => $this->create('company', ['name' => 'Url', 'domain' => 'https://acme.com/about']));
    }

    public function testTheConsentIsDatedAndDoNotContactWins(): void
    {
        $ada = $this->create('person', ['first_name' => 'Ada']);
        self::assertNull($ada->get('marketing_consent_at'));
        self::assertFalse($ada->get('contactable'));

        $granted = $this->update('person', $ada->id, ['marketing_consent' => 'granted']);
        self::assertNotNull($granted->get('marketing_consent_at'));
        self::assertTrue($granted->get('contactable'));
        self::assertFalse($this->update('person', $ada->id, ['do_not_contact' => true])->get('contactable'));
        $given = $this->create('person', ['first_name' => 'Bob', 'marketing_consent' => 'denied', 'marketing_consent_at' => '2020-02-03 10:00']);
        self::assertStringContainsString('2020-02-03', (string) json_encode($given->get('marketing_consent_at')));
    }

    public function testTheStageHistoryIsAppendOnly(): void
    {
        $this->create('opportunity', ['name' => 'Deal']);
        $line = $this->all('stage_history')[0]->id;

        // Not even the super admin, whom no permission stops.
        $this->actAs('admin@example.com');
        $this->assertRefused('', fn () => $this->update('stage_history', $line, ['to_stage' => 'won']));
    }

    public function testDeletingAnOpportunityTakesItsHistoryAndContactsAlong(): void
    {
        $ada = $this->create('person', ['first_name' => 'Ada'])->id;
        $deal = $this->create('opportunity', ['name' => 'Deal'])->id;
        $this->create('opportunity_contact', ['opportunity' => $deal, 'person' => $ada]);

        $this->actAs('admin@example.com');
        self::getContainer()->get(RecordManagerInterface::class)->delete('opportunity', $deal);

        self::assertSame([[], [], 1], [$this->all('stage_history'), $this->all('opportunity_contact'), \count($this->all('person'))]);
    }

    public function testThePagesAndMyWork(): void
    {
        $sam = $this->all('member')[0]->id;
        $this->create('opportunity', ['name' => 'Mine open', 'owner' => $sam, 'amount' => 10, 'currency' => 'EUR']);
        $this->create('opportunity', ['name' => 'Mine won', 'owner' => $sam, 'stage' => 'won', 'amount' => 20, 'currency' => 'USD']);
        $deal = $this->create('opportunity', ['name' => 'Not mine'])->id;
        $this->create('task', ['title' => 'Mine to do', 'assignee' => $sam]);
        $this->create('task', ['title' => 'Mine done', 'assignee' => $sam, 'status' => 'done']);
        $company = $this->create('company', ['name' => 'Acme'])->id;
        $person = $this->create('person', ['first_name' => 'Ada'])->id;
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('seller@example.com'));

        foreach (['/', '/o/opportunity', '/o/company', '/o/person', '/o/activity', '/o/task', '/o/note', '/o/member', '/o/stage_history', '/o/opportunity_contact', '/f/crm_opportunity/new', '/o/opportunity/new', '/o/opportunity/'.$deal.'/edit', '/o/company/'.$company.'/edit', '/o/person/'.$person.'/edit', '/o/activity/new', '/o/task/new', '/o/note/new'] as $page) {
            $this->client->request('GET', $page);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $page);
        }
        $mine = $this->tiles('crm_my_work');
        self::assertStringContainsString('Mine open', $mine);
        self::assertStringContainsString('Mine to do', $mine);
        foreach (['Mine won', 'Not mine', 'Mine done', 'Not available'] as $other) {
            self::assertStringNotContainsString($other, $mine);
        }

        // Two currencies in one stage: each its own amount, nowhere their sum.
        $this->create('opportunity', ['name' => 'In euros', 'stage' => 'meeting', 'amount' => 1111, 'currency' => 'EUR']);
        $this->create('opportunity', ['name' => 'In dollars', 'stage' => 'meeting', 'amount' => 2222, 'currency' => 'USD']);
        $pipeline = $this->tiles('crm_pipeline');
        self::assertStringNotContainsString('Not available', $pipeline);
        self::assertMatchesRegularExpression('/1\D?111/', $pipeline);
        self::assertMatchesRegularExpression('/2\D?222/', $pipeline);
        self::assertDoesNotMatchRegularExpression('/3\D?333/', $pipeline);
    }

    public function testThePipelineIsABoardWithTotalsPerCurrency(): void
    {
        $sam = $this->all('member')[0]->id;
        $this->create('opportunity', ['name' => 'In euros', 'stage' => 'meeting', 'amount' => 1111, 'currency' => 'EUR', 'owner' => $sam]);
        $this->create('opportunity', ['name' => 'In dollars', 'stage' => 'meeting', 'amount' => 2222, 'currency' => 'USD']);
        $this->browse('seller@example.com');

        $crawler = $this->client->request('GET', '/o/opportunity/grid/pipeline');
        self::assertResponseIsSuccessful();
        self::assertSame(['new', 'screening', 'meeting', 'proposal', 'won', 'lost'], $crawler->filter('[data-gv-lane]')->extract(['data-gv-lane']));
        self::assertSame(['EUR 1,111.00', 'USD 2,222.00'], $this->texts('[data-gv-lane="meeting"] .gv-lane__totals li'));
        self::assertSame('2', $crawler->filter('[data-gv-lane="meeting"] .gv-lane__count')->text());

        // Those of one owner, counted and totalled alone.
        $this->client->request('GET', '/o/opportunity/grid/pipeline', ['fedaleForm' => ['owner' => $sam]]);
        self::assertSame(['In euros'], $this->texts('.gv-card__title'));
        self::assertSame(['EUR 1,111.00'], $this->texts('.gv-lane__totals li'));

        // Its link, on the page of the views.
        $this->client->request('GET', '/views');
        self::assertSelectorExists('a[href="/o/opportunity/grid/pipeline"]');
    }

    public function testACardMovedFollowsTheRulesOfTheStage(): void
    {
        $deal = $this->create('opportunity', ['name' => 'Deal', 'stage' => 'proposal']);
        $this->browse('seller@example.com');
        $crawler = $this->client->request('GET', '/o/opportunity/grid/pipeline');
        $board = $crawler->filter('[data-gridview-board-move-url-value]');
        $move = function (string $from, string $to, array $answers = []) use ($board, $deal): void {
            $this->client->request('POST', (string) $board->attr('data-gridview-board-move-url-value'), $answers + [
                'id' => $deal->id, 'from' => $from, 'to' => $to, '_token' => (string) $board->attr('data-gridview-board-token-value'),
            ]);
        };

        $move('proposal', 'won');
        self::assertResponseStatusCodeSame(204);
        $won = $this->find('opportunity', $deal->id);
        self::assertEquals(100, $won->get('probability'));
        self::assertNotNull($won->get('closed_at'));
        self::assertSame([[null, 'proposal'], ['proposal', 'won']], $this->history($deal->id));

        // Lost: the reason first, and nothing written until it comes.
        $move('won', 'lost');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['lost_reason'], $this->client->getCrawler()->filter('form [data-gv-field]')->extract(['data-gv-field']));
        self::assertSame('won', $this->find('opportunity', $deal->id)->get('stage'));
        $move('won', 'lost', ['move' => ['asked' => 'lost_reason', 'values' => ['lost_reason' => 'price']]]);
        self::assertResponseStatusCodeSame(204);
        $lost = $this->find('opportunity', $deal->id);
        self::assertSame(['lost', 'price'], [$lost->get('stage'), $lost->get('lost_reason')]);
        self::assertEquals(0, $lost->get('probability'));

        // Reopened: neither the reason nor the date is left.
        $move('lost', 'meeting');
        self::assertResponseStatusCodeSame(204);
        $open = $this->find('opportunity', $deal->id);
        self::assertSame([null, null], [$open->get('lost_reason'), $open->get('closed_at')]);
        self::assertCount(4, $this->history($deal->id));
    }

    public function testEveryLabelIsInItalian(): void
    {
        $missing = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            // The system fields every object has are the application's, not the package's.
            if (null === $entry->translation && 1 !== preg_match('/^field\.\w+\.(active|listed|visible)$/', $entry->key)) {
                $missing[] = $entry->key.': '.$entry->source;
            }
        }

        self::assertSame([], $missing);
    }

    private function browse(string $email): void
    {
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email));
    }

    /** @return list<string> */
    private function texts(string $selector): array
    {
        return $this->client->getCrawler()->filter($selector)->each(static fn ($node): string => trim($node->text()));
    }

    /** The dashboard's page, then each of its tiles as the page loads them. */
    private function tiles(string $dashboard): string
    {
        $crawler = $this->client->request('GET', '/d/'.$dashboard);
        self::assertResponseIsSuccessful();
        $frames = array_filter($crawler->filter('turbo-frame[src]')->each(static fn ($frame): string => (string) $frame->attr('src')), static fn (string $src): bool => str_contains($src, '/d/'));
        self::assertNotSame([], $frames);
        $html = '';
        foreach ($frames as $src) {
            $this->client->request('GET', $src);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $src);
            $html .= $this->client->getResponse()->getContent();
        }

        return $html;
    }

    private function actAs(string $email): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /** @param array<string, mixed> $values */
    private function create(string $object, array $values): RecordOutput
    {
        return self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput($object, $values));
    }

    /** @param array<string, mixed> $values */
    private function update(string $object, string $id, array $values): RecordOutput
    {
        return self::getContainer()->get(RecordManagerInterface::class)->update($id, new RecordInput($object, $values));
    }

    private function find(string $object, string $id): RecordOutput
    {
        return self::getContainer()->get(RecordFinderInterface::class)->find($object, $id) ?? self::fail(\sprintf('No %s %s.', $object, $id));
    }

    /** @return list<RecordOutput> the oldest first */
    private function all(string $object): array
    {
        return self::getContainer()->get(RecordFinderInterface::class)->search($object, [], null, false, 200)->records;
    }

    /** @return list<array{mixed, mixed}> */
    private function history(string $opportunity): array
    {
        $lines = array_filter($this->all('stage_history'), static fn (RecordOutput $line): bool => $line->get('opportunity') === $opportunity);

        return array_values(array_map(static fn (RecordOutput $line): array => [$line->get('from_stage'), $line->get('to_stage')], $lines));
    }

    /** @return list<string> */
    private function primaries(): array
    {
        return array_values(array_map(static fn (RecordOutput $row): string => $row->id, array_filter($this->all('opportunity_contact'), static fn (RecordOutput $row): bool => true === $row->get('is_primary'))));
    }

    /** @return list<mixed> */
    private function notifications(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT title FROM core.notification ORDER BY id');
    }

    private function assertRefused(string $field, callable $write): void
    {
        try {
            $write();
        } catch (RecordValidationFailed $e) {
            self::assertArrayHasKey($field, $e->errors, (string) json_encode($e->errors));

            return;
        }
        self::fail('The write should be refused.');
    }

    private function csv(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'crm') ?: self::fail('No temporary file.');
        file_put_contents($file, $content);

        return $file;
    }
}
