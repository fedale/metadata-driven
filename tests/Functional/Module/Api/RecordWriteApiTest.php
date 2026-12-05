<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Tests\Support\RunErrors;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Writing over the REST API (phases 2 and 3 of docs/internal/rest-api-plan.md): a record
 * created, changed, deleted, a status's transition taken, files sent along; through the record
 * pipeline, as the key's role may, the history naming the key.
 *
 * The key's role (ROLE_WRITER) writes employees, deletes departments, reads notes; the salary
 * is restricted for writing; a note keeps its employee (restrict), an employee is deleted with
 * its department (cascade).
 */
final class RecordWriteApiTest extends WebTestCase
{
    private const string PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj << /Type /Catalog >> endobj\n";

    private KernelBrowser $client;

    private string $token;

    private string $keyId;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The test storage is in memory: a new kernel per request would lose the stored bytes.
        $this->client->disableReboot();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'cascade']);
        $metadata->createField('employee', 'contract', 'file', 'Contract');
        $metadata->createField('employee', 'papers', 'file', 'Papers', settings: ['multiple' => true]);
        $metadata->createField('employee', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'hired', 'label' => 'Hired']],
            'transitions' => [
                ['name' => 'hire', 'label' => 'Hire', 'from' => ['draft'], 'to' => 'hired', 'roles' => []],
                ['name' => 'fire', 'label' => 'Fire', 'from' => ['hired'], 'to' => 'draft', 'roles' => ['ROLE_BOSS']],
            ],
        ]);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Write);
        $metadata->createObject('note', 'Note', 'Notes');
        $metadata->createField('note', 'text', 'text', 'Text');
        $metadata->createField('note', 'employee', 'relation', 'Employee', settings: ['target' => 'employee', 'onDelete' => 'restrict']);

        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_BOSS', null, []);
        $roles->createRole('ROLE_WRITER', null, [
            ...array_map(static fn (RecordAction $action): string => Permissions::record('employee', $action), RecordAction::cases()),
            Permissions::record('department', RecordAction::Read),
            Permissions::record('department', RecordAction::Create),
            Permissions::record('department', RecordAction::Delete),
            Permissions::record('note', RecordAction::Read),
        ]);
        $key = $container->get(ApiKeyManager::class)->create('Shop sync', 'ROLE_WRITER', null, null);
        [$this->token, $this->keyId] = [$key->token, $key->key->id];
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testCreateChangeDelete(): void
    {
        $created = $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['name' => 'Ada']]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($created['id']);
        $id = $created['id'];
        self::assertSame('http://localhost/api/v1/objects/employee/records/'.$id, $this->client->getResponse()->headers->get('Location'));
        self::assertIsArray($created['values']);
        self::assertSame('Ada', $created['values']['name']);
        self::assertSame('draft', $created['values']['state']);

        // The values given only: the others kept.
        $sales = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('department', ['name' => 'Sales']));
        $this->send('PATCH', '/api/v1/objects/employee/records/'.$id, ['values' => ['department' => $sales->id]]);
        self::assertResponseIsSuccessful();
        $record = self::getContainer()->get(RecordFinderInterface::class)->find('employee', $id);
        self::assertSame(['Ada', $sales->id], [$record?->values['name'], $record?->values['department']]);

        // The history names the key, and no one.
        $this->send('GET', '/api/v1/objects/employee/records/'.$id.'/history');
        $entries = $this->body()['data'];
        self::assertIsArray($entries);
        self::assertCount(2, $entries);
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            self::assertSame(['api', null, 'Shop sync'], [$entry['path'], $entry['actor'], $entry['pathLabel']]);
        }

        $this->send('DELETE', '/api/v1/objects/employee/records/'.$id);
        self::assertResponseStatusCodeSame(204);
        $this->send('GET', '/api/v1/objects/employee/records/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->send('PATCH', '/api/v1/objects/employee/records/'.$id, ['values' => ['name' => 'Ada']]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheBodysRefusals(): void
    {
        $this->send('POST', '/api/v1/objects/employee/records', ['name' => 'Ada']);
        self::assertResponseStatusCodeSame(400);
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['Ada']]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/api/v1/objects/employee/records', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'], content: '{"values":');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/api/v1/objects/employee/records', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'text/plain'], content: 'name=Ada');
        self::assertResponseStatusCodeSame(415);

        // The record's own: as a page says them, by field.
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['state' => 'nowhere']]);
        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $errors = $this->body()['errors'];
        self::assertIsArray($errors);
        self::assertSame(['name', 'state'], array_keys($errors));
        self::assertSame(['This value is required.'], $errors['name']);
        // A field restricted for writing: refused.
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['name' => 'Ada', 'salary' => 3000]]);
        self::assertResponseStatusCodeSame(422);
        $errors = $this->body()['errors'];
        self::assertIsArray($errors);
        self::assertSame(['salary'], array_keys($errors));
        self::assertSame(0, $this->recordsOf('employee'));
    }

    public function testWhatTheKeysRoleMayNot(): void
    {
        $this->send('POST', '/api/v1/objects/note/records', ['values' => ['text' => 'Hi']]);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', '/api/v1/objects/nothing/records', ['values' => []]);
        self::assertResponseStatusCodeSame(404);

        // A note keeps its employee: the employee is not deleted.
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $ada = $records->create(new RecordInput('employee', ['name' => 'Ada']));
        $records->create(new RecordInput('note', ['text' => 'Hi', 'employee' => $ada->id]));
        $this->send('DELETE', '/api/v1/objects/employee/records/'.$ada->id);
        self::assertResponseStatusCodeSame(409);
        self::assertIsString($this->body()['detail']);

        // A department takes its employees along: the key may delete them, so it goes.
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']));
        $records->create(new RecordInput('employee', ['name' => 'Bob', 'department' => $sales->id]));
        $this->send('DELETE', '/api/v1/objects/department/records/'.$sales->id);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $this->recordsOf('employee'));

        // Unless it may not delete them.
        self::getContainer()->get(RbacManagerInterface::class)->removeChild('ROLE_WRITER', Permissions::record('employee', RecordAction::Delete));
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']));
        $this->send('DELETE', '/api/v1/objects/department/records/'.$sales->id);
        self::assertResponseStatusCodeSame(403);
    }

    public function testJunctionRowsForWhoeverWritesTheJunction(): void
    {
        $container = self::getContainer();
        $manager = $container->get(MetadataManagerInterface::class);
        $manager->createObject('skill', 'Skill', 'Skills');
        $manager->createField('skill', 'name', 'text', 'Name');
        $manager->createObject('person_skill', 'Person skill', 'Person skills');
        $manager->createField('person_skill', 'employee', 'relation', 'Employee', required: true, settings: ['target' => 'employee', 'onDelete' => 'cascade']);
        $manager->createField('person_skill', 'skill', 'relation', 'Skill', required: true, settings: ['target' => 'skill', 'onDelete' => 'cascade']);
        $manager->createField('person_skill', 'level', 'text', 'Level');
        $manager->addUniqueTogether('person_skill', ['employee', 'skill']);
        $manager->createField('employee', 'mastered', 'many_to_many', 'Mastered', settings: ['target' => 'skill', 'through' => 'person_skill', 'throughSource' => 'employee', 'throughTarget' => 'skill']);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $poetry = $container->get(RecordManagerInterface::class)->create(new RecordInput('skill', ['name' => 'Poetry']));
        $body = ['values' => ['name' => 'Ada', 'mastered' => [['skill' => $poetry->id, 'level' => 'expert']]]];

        // Rows are junction records: not without the junction's rights.
        $this->send('POST', '/api/v1/objects/employee/records', $body);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->recordsOf('person_skill'));

        foreach (RecordAction::cases() as $action) {
            $container->get(RbacManagerInterface::class)->addChild('ROLE_WRITER', Permissions::record('person_skill', $action));
        }
        $this->send('POST', '/api/v1/objects/employee/records', $body);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        self::assertSame(1, $this->recordsOf('person_skill'));
    }

    public function testATransition(): void
    {
        $ada = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => 'Ada']));

        $record = $this->send('POST', '/api/v1/objects/employee/records/'.$ada->id.'/transitions/state/hire');
        self::assertResponseIsSuccessful();
        self::assertIsArray($record['values']);
        self::assertSame('hired', $record['values']['state']);

        // Not from here; for ROLE_BOSS only; no such transition.
        $this->send('POST', '/api/v1/objects/employee/records/'.$ada->id.'/transitions/state/hire');
        self::assertResponseStatusCodeSame(409);
        $this->send('POST', '/api/v1/objects/employee/records/'.$ada->id.'/transitions/state/fire');
        self::assertResponseStatusCodeSame(409);
        $this->send('POST', '/api/v1/objects/employee/records/'.$ada->id.'/transitions/state/promote');
        self::assertResponseStatusCodeSame(409);
    }

    public function testFilesSentAlong(): void
    {
        $this->client->request('POST', '/api/v1/objects/employee/records', ['values' => json_encode(['values' => ['name' => 'Ada']]['values'])], [
            'files' => ['contract' => $this->upload('contract.pdf'), 'papers' => [$this->upload('a.pdf'), $this->upload('b.pdf')]],
        ], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'multipart/form-data']);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $created = $this->body();
        self::assertIsString($created['id']);
        self::assertIsArray($created['values']);
        self::assertIsArray($created['values']['contract']);
        self::assertSame('contract.pdf', $created['values']['contract']['name']);
        self::assertIsArray($created['values']['papers']);
        self::assertSame(['a.pdf', 'b.pdf'], array_column($created['values']['papers'], 'name'));

        // A file more: after the ones the record holds.
        $this->client->request('PATCH', '/api/v1/objects/employee/records/'.$created['id'], [], ['files' => ['papers' => [$this->upload('c.pdf')]]], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'multipart/form-data']);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $values = $this->body()['values'];
        self::assertIsArray($values);
        self::assertIsArray($values['papers']);
        self::assertSame(['a.pdf', 'b.pdf', 'c.pdf'], array_column($values['papers'], 'name'));

        // No file field.
        $this->client->request('PATCH', '/api/v1/objects/employee/records/'.$created['id'], [], ['files' => ['name' => $this->upload('d.pdf')]], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'multipart/form-data']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAWorkflowStepAsTheKeysRole(): void
    {
        $container = self::getContainer();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_MANAGER', null, [Permissions::record('employee', RecordAction::Read), Permissions::record('note', RecordAction::Create)]);
        $container->get(UserManagerInterface::class)->createUser('boss@example.com', 'correct horse battery staple', 'Ada', 'Lovelace');
        $container->get(RbacManagerInterface::class)->assign('boss@example.com', 'ROLE_MANAGER');
        $tokens = $container->get(TokenStorageInterface::class);
        $boss = $container->get(UserProvider::class)->loadUserByIdentifier('boss@example.com');
        $tokens->setToken(new UsernamePasswordToken($boss, 'main', $boss->getRoles()));
        $workflows = $container->get(WorkflowManager::class);
        $workflows->activate($workflows->create('Welcome note', null, <<<'YAML'
            trigger: { on: created, object: employee, when: after }
            steps:
              - { key: note, type: create_record, object: note, values: { text: Welcome } }
            YAML));
        $tokens->setToken(null);

        // The step writes as whoever triggered it: the key, whose role creates no note.
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['name' => 'Ada']]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(0, $this->recordsOf('note'));
        $runs = $container->get(Connection::class)->fetchAllAssociative('SELECT * FROM core.workflow_run ORDER BY started_at');
        self::assertSame('api-key:'.$this->keyId, $runs[0]['triggered_by']);
        self::assertSame(\sprintf('api-key:%s does not hold record.note.create.', $this->keyId), RunErrors::english($runs[0]['error']));

        // The role given it: the note written.
        $container->get(RbacManagerInterface::class)->addChild('ROLE_WRITER', Permissions::record('note', RecordAction::Create));
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['name' => 'Bob']]);
        self::assertSame(1, $this->recordsOf('note'));

        // A workflow refusing the write: its message, a 422.
        $tokens->setToken(new UsernamePasswordToken($boss, 'main', $boss->getRoles()));
        $workflows->activate($workflows->create('No Eve', null, <<<'YAML'
            trigger: { on: created, object: employee, when: before }
            steps:
              - { key: no, type: refuse, message: 'No Eve here.' }
            YAML));
        $tokens->setToken(null);
        $this->send('POST', '/api/v1/objects/employee/records', ['values' => ['name' => 'Eve']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['_record' => ['No Eve here.']], $this->body()['errors']);
        self::assertSame(2, $this->recordsOf('employee'));
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, ?array $body = null): array
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $content = (string) $this->client->getResponse()->getContent();

        return '' === $content ? [] : $this->body();
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $members = [];
        foreach ($body as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }

    private function recordsOf(string $object): int
    {
        return \count(self::getContainer()->get(RecordFinderInterface::class)->latest($object, 100));
    }

    private function upload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'md-file-');
        file_put_contents($path, self::PDF);
        $this->paths[] = $path;

        return new UploadedFile($path, $name, 'application/pdf', test: true);
    }
}
