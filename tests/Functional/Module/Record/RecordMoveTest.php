<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Move\RecordMover;
use App\Module\Record\Application\Move\RecordOutOfDate;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Workflow\Application\WorkflowManager;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A card moved from lane to lane: written as any update, refused with its reason, or asked first
 * for what the new lane needs.
 */
final class RecordMoveTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private RecordOutput $alpha;
    private string $token = '';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $metadata = $this->metadata();
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name', true);
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [
            ['value' => 'new', 'label' => 'New'], ['value' => 'won', 'label' => 'Won'], ['value' => 'lost', 'label' => 'Lost'], ['value' => 'paused', 'label' => 'Paused'],
        ]]);
        $metadata->createField('deal', 'reason', 'select', 'Reason', true, settings: ['options' => [
            ['value' => 'price', 'label' => 'Price'], ['value' => 'other', 'label' => 'Other'],
        ]]);
        $metadata->configureFieldCondition('deal', 'reason', 'stage', ['lost', 'paused']);
        $metadata->createField('deal', 'detail', 'text', 'Detail', true, settings: ['maxLength' => 10]);
        $metadata->configureFieldCondition('deal', 'detail', 'stage', ['paused']);
        $metadata->createField('deal', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'open', 'label' => 'Open'], ['value' => 'closed', 'label' => 'Closed'], ['value' => 'archived', 'label' => 'Archived']],
            'transitions' => [
                ['name' => 'close', 'label' => 'Close', 'from' => ['open'], 'to' => 'closed', 'roles' => []],
                ['name' => 'shelve', 'label' => 'Shelve', 'from' => ['closed'], 'to' => 'archived', 'roles' => []],
                ['name' => 'forget', 'label' => 'Forget', 'from' => ['closed'], 'to' => 'archived', 'roles' => []],
            ],
        ]);
        $metadata->saveView('deal', ViewKind::Grid, 'main', "columns: [name]\nboard: { group_by: stage, default: true }");
        $metadata->saveView('deal', ViewKind::Grid, 'states', "columns: [name]\nboard: { group_by: state, default: true }");
        $this->alpha = $this->records()->create(new RecordInput('deal', ['name' => 'Alpha', 'stage' => 'new']));
    }

    public function testMovesACardAndLeavesItsHistory(): void
    {
        $this->move('stage', 'new', 'won');
        self::assertResponseStatusCodeSame(204);
        self::assertSame('won', $this->stored('stage'));

        $this->client->request('GET', '/o/deal/'.$this->alpha->id.'/history');
        self::assertStringContainsString('Won', (string) $this->client->getResponse()->getContent());
    }

    public function testTellsWhoeverActsOnAnOldBoard(): void
    {
        $this->records()->update($this->alpha->id, new RecordInput('deal', ['stage' => 'won']));
        $this->move('stage', 'new', 'lost');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('won', $this->stored('stage'));

        $this->records()->delete('deal', $this->alpha->id);
        $this->move('stage', 'won', 'new');
        self::assertResponseStatusCodeSame(409);
        $this->move('stage', 'won', 'new', ['id' => 'no-id']);
        self::assertResponseStatusCodeSame(409);
    }

    public function testAsksForWhatTheNewLaneNeeds(): void
    {
        $crawler = $this->move('stage', 'new', 'lost');
        self::assertResponseIsSuccessful();
        self::assertSame('new', $this->stored('stage'), 'nothing is written before the answer');
        self::assertSame('reason', $crawler->filter('[name="move[asked]"]')->attr('value'));
        self::assertCount(1, $crawler->filter('form [data-gv-field]'));
        self::assertNull($crawler->filter('form')->attr('action'), 'posted back to the move');

        // Left empty: the same form, with its error.
        $crawler = $this->move('stage', 'new', 'lost', ['move' => ['asked' => 'reason', 'values' => ['reason' => '']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('text/html', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertCount(1, $crawler->filter('.gv-form-error, .gv-form-errors, [aria-invalid="true"]')->first());
        self::assertSame('new', $this->stored('stage'));

        $this->move('stage', 'new', 'lost', ['move' => ['asked' => 'reason', 'values' => ['reason' => 'price']]]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['lost', 'price'], [$this->stored('stage'), $this->stored('reason')]);

        // Out of the lane, the reason goes, as in the record's form; back into it, it is asked again.
        $this->move('stage', 'lost', 'new');
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->stored('reason'));
        $this->move('stage', 'new', 'lost');
        self::assertResponseStatusCodeSame(200);
    }

    public function testARefusedAnswerIsToldOnItsField(): void
    {
        $crawler = $this->move('stage', 'new', 'paused');
        self::assertSame('reason,detail', $crawler->filter('[name="move[asked]"]')->attr('value'));

        $crawler = $this->move('stage', 'new', 'paused', ['move' => ['asked' => 'reason,detail', 'values' => ['reason' => 'other', 'detail' => 'far too long a text']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('other', $crawler->filter('[name="move[values][reason]"] option[selected]')->attr('value'));
        self::assertSame('far too long a text', $crawler->filter('[name="move[values][detail]"]')->attr('value'));
        self::assertSame('new', $this->stored('stage'));

        // An answer that leaves one out is asked again, not written without it.
        $this->move('stage', 'new', 'paused', ['move' => ['asked' => 'reason', 'values' => ['reason' => 'other']]]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('new', $this->stored('stage'));

        $this->move('stage', 'new', 'paused', ['move' => ['asked' => 'reason,detail', 'values' => ['reason' => 'other', 'detail' => 'Holidays']]]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('Holidays', $this->stored('detail'));
    }

    public function testAStatusTakesTheTransitionThatLeadsThere(): void
    {
        $this->client->request('GET', '/o/deal/grid/states', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        $this->move('state', 'open', 'archived', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Non puoi spostarlo da "Open" a "Archived".', $this->message());

        $this->move('state', 'open', 'closed');
        self::assertResponseStatusCodeSame(204);
        self::assertSame('closed', $this->stored('state'));

        // Two lead to the next: which one is asked.
        $crawler = $this->move('state', 'closed', 'archived');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['shelve', 'forget'], $crawler->filter('input[name="move[transition]"]')->extract(['value']));
        $this->move('state', 'closed', 'archived', ['move' => ['asked' => '']]);
        self::assertResponseStatusCodeSame(422);
        $this->move('state', 'closed', 'archived', ['move' => ['asked' => '', 'transition' => 'close']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('closed', $this->stored('state'));
        $this->move('state', 'closed', 'archived', ['move' => ['asked' => '', 'transition' => 'forget']]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('archived', $this->stored('state'));
    }

    public function testATransitionBringsTheFieldsItsStateNeeds(): void
    {
        $this->metadata()->createField('deal', 'closed_by', 'text', 'Closed by', true);
        $this->metadata()->configureFieldCondition('deal', 'closed_by', 'state', ['closed']);
        $crawler = $this->move('state', 'open', 'closed');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('closed_by', $crawler->filter('[name="move[asked]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[name="move[transition]"]'));

        $this->move('state', 'open', 'closed', ['move' => ['asked' => 'closed_by', 'values' => ['closed_by' => 'Dora']]]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['closed', 'Dora'], [$this->stored('state'), $this->stored('closed_by')]);
    }

    public function testOnlyTheFieldsAskedAreWritten(): void
    {
        $this->move('stage', 'new', 'won', ['move' => ['asked' => 'state,nothing', 'values' => ['state' => 'closed', 'name' => 'Stolen']]]);
        // No control for what was not asked: extra data, refused.
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['new', 'open', 'Alpha'], [$this->stored('stage'), $this->stored('state'), $this->stored('name')]);
    }

    public function testCardsMoveOnlyForWhomMayChangeTheirField(): void
    {
        self::signIn($this->client, 'reader@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $this->assertBoard(moves: false);

        self::signIn($this->client, 'editor@example.com', [Permissions::record('deal', RecordAction::Read), Permissions::record('deal', RecordAction::Update)]);
        $this->assertBoard(moves: true);
        $token = $this->client->getCrawler()->filter('[data-gridview-board-token-value]')->attr('data-gridview-board-token-value');

        $this->metadata()->restrictField('deal', 'stage', FieldRestriction::Write);
        $this->assertBoard(moves: false);
        $this->token = (string) $token;
        $this->move('stage', 'new', 'won');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('You may not change this field.', $this->message());

        self::signIn($this->client, 'another-reader@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $this->client->request('POST', '/o/deal/move/stage', ['id' => $this->alpha->id, 'from' => 'new', 'to' => 'won', '_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('new', $this->stored('stage'));
    }

    public function testARecordOutOfTheRolesReachStaysWhereItIs(): void
    {
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLOSER', null, []);
        $policies = self::getContainer()->get(RecordPoliciesInterface::class);
        $policies->save(new RecordPolicy('ROLE_CLOSER', 'deal', RecordAction::Read));
        $policies->save(new RecordPolicy('ROLE_CLOSER', 'deal', RecordAction::Update, RuleJson::decodeString('{"field":"stage","op":"eq","value":"won"}')));
        self::signIn($this->client, 'closer@example.com', ['ROLE_CLOSER']);

        $this->move('stage', 'new', 'won');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Your role may not change this record.', $this->message());
        self::assertSame('new', $this->stored('stage'));
    }

    public function testAWorkflowRefusesAMoveWithItsMessage(): void
    {
        $workflows = self::getContainer()->get(WorkflowManager::class);
        $workflows->activate($workflows->create('No shortcuts', null, <<<'YAML'
            trigger: { on: updated, object: deal, when: before, fields: [stage] }
            steps:
              - key: won
                type: if
                branches: [{ when: { field: $trigger.record.stage, op: eq, value: won }, steps: [{ key: no, type: refuse, message: 'Ask the boss first.' }] }]
            YAML));

        $this->move('stage', 'new', 'won');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Ask the boss first.', $this->message());
        self::assertSame('new', $this->stored('stage'));
        $this->move('stage', 'new', 'lost', ['move' => ['asked' => 'reason', 'values' => ['reason' => 'price']]]);
        self::assertResponseStatusCodeSame(204);
    }

    public function testOfTwoMovesAtOnceTheSecondIsToldSo(): void
    {
        $object = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('deal');
        $mover = self::getContainer()->get(RecordMover::class);
        // Both read the record in its lane; the other one writes first.
        $read = $mover->record($object, $object->field('stage'), $this->alpha->id, 'new');
        $this->records()->update($this->alpha->id, new RecordInput('deal', ['stage' => 'won']));

        try {
            $mover->move($object, $object->field('stage'), $read, 'new');
            self::fail('Moved.');
        } catch (RecordOutOfDate) {
            self::assertSame('won', $this->stored('stage'));
        }
    }

    public function testRefusesWhatNoBoardSends(): void
    {
        $this->move('stage', 'new', 'stolen');
        self::assertResponseStatusCodeSame(400);
        $this->move('name', 'Alpha', 'Beta');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/o/deal/move/stage', ['id' => $this->alpha->id, 'from' => 'new', 'to' => 'won', '_token' => 'wrong']);
        // To the sign-in page: the board takes a redirect for a refusal.
        self::assertResponseRedirects();
        self::assertSame('new', $this->stored('stage'));
    }

    private function assertBoard(bool $moves): void
    {
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.gv-card'));
        self::assertCount($moves ? 1 : 0, $crawler->filter('[data-gridview-board-move-url-value="/o/deal/move/stage"]'));
        self::assertCount($moves ? 1 : 0, $crawler->filter('[data-gv-card="'.$this->alpha->id.'"] .gv-card__move'));
    }

    /**
     * @param array<string, mixed>  $more
     * @param array<string, string> $server
     */
    private function move(string $field, string $from, string $to, array $more = [], array $server = []): Crawler
    {
        if ('' === $this->token) {
            $this->client->request('GET', '/o/deal');
            $this->token = (string) $this->client->getCrawler()->filter('[data-gridview-board-token-value]')->attr('data-gridview-board-token-value');
        }

        return $this->client->request('POST', '/o/deal/move/'.$field, $more + ['id' => $this->alpha->id, 'from' => $from, 'to' => $to, '_token' => $this->token], server: $server);
    }

    private function message(): string
    {
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsString($answer['message']);

        return $answer['message'];
    }

    private function stored(string $field): mixed
    {
        self::getContainer()->get('security.untracked_token_storage')->setToken(null);

        return self::getContainer()->get(RecordFinderInterface::class)->find('deal', $this->alpha->id)?->get($field);
    }

    private function records(): RecordManagerInterface
    {
        return self::getContainer()->get(RecordManagerInterface::class);
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
