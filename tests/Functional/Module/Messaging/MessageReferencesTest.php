<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Messaging;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Notification\Application\NotificationStore;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * What a message names with "@", each reader with their own rights: ada reads every deal, bob those
 * won, carl none; the admin everything.
 */
final class MessageReferencesTest extends WebTestCase
{
    use SignsIn;

    private const string ADA = 'ada@example.com';
    private const string BOB = 'bob@example.com';
    private const string CARL = 'carl@example.com';
    private const string ADMIN = 'admin@example.com';
    private const string NONE = 'Not available to you';

    private KernelBrowser $client;
    /** @var array<string, string> email => user id */
    private array $ids = [];
    /** @var array<string, string> name => token */
    private array $tokens = [];
    private string $deal;
    private string $lost;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel, as a worker's: the services called here act as who made the last request.
        $this->client->disableReboot();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $this->deal = $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'stage', 'text', 'Stage');
        $view = $metadata->saveView('deal', ViewKind::Grid, 'big_ones', 'columns: [name]');
        $city = $metadata->createObject('city', 'City', 'Cities', keyType: KeyType::Integer);
        $metadata->createField('city', 'name', 'text', 'Name');
        $records = $container->get(RecordManagerInterface::class);
        $won = $records->create(new RecordInput('deal', ['name' => 'Chairs <b>', 'stage' => 'won']))->id;
        $this->lost = $records->create(new RecordInput('deal', ['name' => 'Tables', 'stage' => 'lost']))->id;
        $rome = $records->create(new RecordInput('city', ['name' => 'Rome']))->id;
        $workflow = $container->get(WorkflowManager::class)->create('Close it', null, 'trigger: { on: manual, object: deal, label: Close }')->getId()->toRfc4122();
        $this->tokens = [
            'object' => "@[object:$this->deal]",
            'view' => "@[view:$view]",
            'won' => "@[record:$this->deal:$won]",
            'lost' => "@[record:$this->deal:$this->lost]",
            'city' => "@[record:$city:$rome]",
            'workflow' => "@[workflow:$workflow]",
        ];

        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $read = Permissions::record('deal', RecordAction::Read);
        $roles->createRole('ROLE_SALES', null, [$read, Permissions::MESSAGES]);
        $dashboard = $container->get(WorkspaceDashboardsInterface::class)->create('sales', ['label' => 'Sales board', 'roles' => ['ROLE_SALES'], 'tiles' => [['type' => 'number', 'label' => 'All', 'object' => 'deal']]]);
        $this->tokens['dashboard'] = "@[dashboard:$dashboard]";
        $roles->createRole('ROLE_CLOSER', null, [Permissions::MESSAGES]);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_CLOSER', 'deal', RecordAction::Read, RuleJson::decodeString('{"field":"stage","op":"eq","value":"won"}')));
        foreach ([self::ADA => ['Ada', 'ROLE_SALES'], self::BOB => ['Bob', 'ROLE_CLOSER'], self::CARL => ['Carl', Permissions::MESSAGES], self::ADMIN => ['Root', Permissions::SUPER_ADMIN_ROLE]] as $email => [$name, $item]) {
            $this->ids[$email] = $container->get(UserManagerInterface::class)->createUser($email, self::PASSWORD, $name, 'Smith');
            $container->get(RbacManagerInterface::class)->assign($email, $item);
            $this->tokens[$name] = '@[member:'.$this->ids[$email].']';
        }
    }

    public function testEachReaderSeesTheNamesOfWhatTheyMayRead(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB], $this->ids[self::CARL], $this->ids[self::ADMIN]], 'All', implode(' ', $this->tokens));

        self::assertSame(['Deals', 'Deals · Big ones', 'Chairs <b>', 'Tables', self::NONE, self::NONE, 'Sales board', '@Ada Smith', '@Bob Smith', '@Carl Smith', '@Root Smith'], $this->namesFor(self::ADA, $id));
        self::assertSelectorExists('.md-reference--object[href="/o/deal"]');
        self::assertSelectorExists('.md-reference--view[href="/o/deal/grid/big_ones"]');
        self::assertSelectorExists('.md-reference--record[title="Deal"][href="/o/deal/'.$this->lost.'/edit"]');
        self::assertSelectorExists('.md-reference--dashboard[href="/d/sales"]');
        self::assertSelectorExists('span.md-reference--member');

        self::assertSame(['Deals', 'Deals · Big ones', 'Chairs <b>', self::NONE, self::NONE, self::NONE, self::NONE], \array_slice($this->namesFor(self::BOB, $id), 0, 7));
        self::assertStringNotContainsString('Tables', (string) $this->client->getResponse()->getContent());
        self::assertSame(array_fill(0, 7, self::NONE), \array_slice($this->namesFor(self::CARL, $id), 0, 7));
        self::assertSame(['Tables', 'Rome', 'Close it', 'Sales board'], \array_slice($this->namesFor(self::ADMIN, $id), 3, 4));
        self::assertSelectorExists('a.md-reference--workflow[href^="/admin/workflows/"]');

        // Renamed, it shows at once; deleted, it is as one never to be read.
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $this->as(self::ADMIN);
        $records->update($this->lost, new RecordInput('deal', ['name' => 'Desks', 'stage' => 'lost']));
        self::assertSame('Desks', $this->namesFor(self::ADA, $id)[3]);
        $this->as(self::ADMIN);
        $records->delete('deal', $this->lost);
        self::assertSame(self::NONE, $this->namesFor(self::ADA, $id)[3]);
    }

    public function testTheListAndTheQuotesNameThemToo(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, $this->tokens['won'].' and '.$this->tokens['lost']);
        $this->conversations()->send($id, 'Yes', $this->message($id)->id);
        $this->client->request('GET', '/messages/'.$id);
        self::assertSelectorTextContains('.md-message__quote', 'Chairs <b> and Tables');
        $this->as(self::BOB);
        $this->client->request('GET', '/messages/'.$id);
        self::assertSelectorTextContains('.md-message__quote', 'Chairs <b> and '.self::NONE);

        $this->conversations()->send($id, $this->tokens['lost']);
        $this->client->request('GET', '/messages');
        self::assertSelectorTextSame('.md-conversation__last', self::NONE);
    }

    public function testTheMenuOffersWhatOneMayRead(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Hi');
        self::assertSame(['Bob Smith', 'Deals', 'Deals ›', 'Deals · Big ones', 'Sales board'], $this->offered($id));
        self::assertSame(['Deals', 'Deals ›', 'Deals · Big ones'], $this->offered($id, 'DEAL'));
        self::assertSame(['Chairs <b>', 'Tables'], $this->offered($id, '', $this->deal));
        self::assertSame(['Tables'], $this->offered($id, 'tab', $this->deal));
        self::assertSame([], $this->offered($id, '', Uuid::v7()->toRfc4122()));

        $this->as(self::BOB);
        self::assertSame(['Chairs <b>'], $this->offered($id, '', $this->deal));
        foreach ([self::CARL, self::ADMIN] as $email) {
            $this->as($email);
            $this->client->request('GET', "/messages/$id/references");
            self::assertResponseStatusCodeSame(404);
        }
        $other = $this->conversations()->start([$this->ids[self::CARL]], null, 'Hi');
        $this->as(self::CARL);
        self::assertSame(['Root Smith'], $this->offered($other));
        self::assertSame([], $this->offered($other, '', $this->deal));
    }

    public function testNamesAreWrittenAndIdsAreKept(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Hi');
        $crawler = $this->client->request('GET', '/messages/'.$id);
        $names = ['@Tables' => $this->tokens['lost'], '@Tables (2)' => $this->tokens['won'], '@x' => 'not a token'];
        $this->client->submit($crawler->filter('#message-form')->form(['message[body]' => '@Tables, @Tables (2) @Tablespoon @x', 'message[references]' => json_encode($names, \JSON_THROW_ON_ERROR)]));
        self::assertResponseStatusCodeSame(303);
        $sent = $this->message($id, 2);
        self::assertSame($this->tokens['lost'].', '.$this->tokens['won'].' @Tablespoon @x', $sent->body);

        // Edited as it was written; nothing changed, it is the same.
        $edit = "/messages/$id/$sent->id/edit";
        $crawler = $this->client->request('GET', $edit);
        self::assertSame('@Tables, @Chairs <b> @Tablespoon @x', $crawler->filter('#edit_message_body')->text());
        $this->client->submit($crawler->filter('form[name="edit_message"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertEquals($sent, $this->message($id, 2));

        // What one may no longer read stays, unnamed.
        $this->as(self::BOB);
        $mine = $this->conversations()->send($id, 'See '.$this->tokens['lost']);
        $crawler = $this->client->request('GET', "/messages/$id/$mine->id/edit");
        self::assertSame('See '.$this->tokens['lost'], $crawler->filter('#edit_message_body')->text());

        // Whatever comes in the hidden field, the text is sent.
        foreach (['[', '"x"', '{"@a":["b"]}', '{"0":1}'] as $broken) {
            $crawler = $this->client->request('GET', '/messages/'.$id);
            $this->client->submit($crawler->filter('#message-form')->form(['message[body]' => '@a', 'message[references]' => $broken]));
            self::assertResponseStatusCodeSame(303);
        }
    }

    public function testAMentionIsToldAtOnce(): void
    {
        $this->as(self::ADA);
        $group = $this->conversations()->start([$this->ids[self::BOB], $this->ids[self::CARL]], 'Sales', 'Hi '.$this->tokens['Bob'].' '.$this->tokens['Ada']);
        self::assertSame(['Ada Smith mentioned you in "Sales"'], $this->titles(self::BOB));
        self::assertSame([], $this->titles(self::CARL));
        self::assertSame([], $this->titles(self::ADA), 'Not of oneself.');

        // Each mention is told, once: an edit does not tell again, but whom it adds.
        $this->conversations()->send($group, 'And '.$this->tokens['Bob']);
        self::assertCount(2, $this->titles(self::BOB));
        $this->conversations()->edit($group, $this->message($group, 2)->id, 'Or '.$this->tokens['Bob'].' '.$this->tokens['Carl']);
        self::assertCount(2, $this->titles(self::BOB));
        self::assertCount(1, $this->titles(self::CARL));

        $direct = $this->conversations()->start([$this->ids[self::BOB]], null, $this->tokens['Bob']);
        self::assertSame('Ada Smith mentioned you', $this->titles(self::BOB)[0]);

        // Someone else is not named there, nor told.
        try {
            $this->conversations()->send($direct, $this->tokens['Carl']);
            self::fail('Carl is not in it.');
        } catch (MessagingRefused $e) {
            self::assertSame('Only who is in the conversation can be mentioned.', $e->getMessage());
        }
        self::assertCount(1, $this->titles(self::CARL));

        // Who left stays named in what was written before.
        $this->conversations()->remove($group, $this->ids[self::CARL]);
        $this->conversations()->edit($group, $this->message($group, 2)->id, 'Bye '.$this->tokens['Carl']);
        self::assertSame(['@Bob Smith', '@Ada Smith', '@Carl Smith'], $this->namesFor(self::BOB, $group));
    }

    public function testAMessageNamesSoManyThings(): void
    {
        $this->as(self::ADA);
        $id = $this->conversations()->start([$this->ids[self::BOB]], null, 'Hi');
        $this->expectExceptionObject(new \DomainException('A message names 30 things at most.'));
        $this->conversations()->send($id, implode(' ', array_map(static fn (): string => '@[object:'.Uuid::v7()->toRfc4122().']', range(1, 31))));
    }

    private function as(string $email): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier($email));
        $this->client->request('GET', '/account');
    }

    private function conversations(): Conversations
    {
        return self::getContainer()->get(Conversations::class);
    }

    private function message(string $id, int $position = 1): ChatMessage
    {
        return self::getContainer()->get(ConversationRepository::class)->messages($id, $position, $position)[0];
    }

    /**
     * @return list<string>
     */
    private function namesFor(string $email, string $id): array
    {
        $this->as($email);

        return $this->client->request('GET', '/messages/'.$id)->filter('.md-message__body .md-reference')->each(static fn ($reference): string => $reference->text());
    }

    /**
     * @return list<string>
     */
    private function offered(string $id, string $query = '', string $within = ''): array
    {
        $this->client->request('GET', "/messages/$id/references?".http_build_query(['query' => $query, 'within' => $within]));
        self::assertResponseIsSuccessful();
        /** @var array{items: list<array{name: string}>} $answer */
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return array_column($answer['items'], 'name');
    }

    /**
     * @return list<string> the latest first
     */
    private function titles(string $email): array
    {
        return array_column(self::getContainer()->get(NotificationStore::class)->latest($email, 10), 'title');
    }
}
