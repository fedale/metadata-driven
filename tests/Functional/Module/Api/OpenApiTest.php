<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The API described as OpenAPI 3.1 (phase 3 of docs/internal/rest-api-plan.md): a valid
 * document, by the specification's own schema, made for the key asking.
 */
final class OpenApiTest extends WebTestCase
{
    use SignsIn;

    /** The OpenAPI 3.1 schema, from https://spec.openapis.org/oas/3.1/schema/2022-10-07 (Apache 2.0). */
    private const string SCHEMA = __DIR__.'/../../../Fixtures/openapi/oas-3.1-schema-2022-10-07.json';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'rate', 'number', 'Rate', settings: ['decimals' => 2]);
        $metadata->createField('employee', 'bonus', 'number', 'Bonus');
        $metadata->createField('employee', 'active', 'boolean', 'Active');
        $metadata->createField('employee', 'hired', 'date', 'Hired');
        $metadata->createField('employee', 'meeting', 'date', 'Meeting', settings: ['includeTime' => true]);
        $metadata->createField('employee', 'starts', 'time', 'Starts');
        $metadata->createField('employee', 'level', 'select', 'Level', settings: ['options' => [['value' => 'junior', 'label' => 'Junior'], ['value' => 'senior', 'label' => 'Senior']]]);
        $metadata->createField('employee', 'labels', 'tags', 'Labels');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'set_null']);
        $metadata->createField('employee', 'contract', 'file', 'Contract');
        $metadata->createField('employee', 'papers', 'file', 'Papers', settings: ['multiple' => true]);
        $metadata->createField('employee', 'secret', 'password', 'Secret');
        $metadata->createField('employee', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'hired', 'label' => 'Hired']],
            'transitions' => [['name' => 'hire', 'label' => 'Hire', 'from' => ['draft'], 'to' => 'hired', 'roles' => []]],
        ]);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
        $metadata->restrictField('employee', 'bonus', FieldRestriction::Write);
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
    }

    public function testForAKeyThatWrites(): void
    {
        $document = $this->documentFor([
            ...array_map(static fn (RecordAction $action): string => Permissions::record('employee', $action), RecordAction::cases()),
        ]);

        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame([['url' => 'http://localhost/api/v1']], $document['servers']);
        $paths = self::map($document['paths']);
        self::assertSame(['get', 'post'], array_keys(self::map($paths['/objects/employee/records'])));
        self::assertSame(['parameters', 'get', 'patch', 'delete'], array_keys(self::map($paths['/objects/employee/records/{id}'])));
        self::assertArrayHasKey('/objects/employee/records/{id}/transitions/{field}/{name}', $paths);
        // The department: not the key's to read.
        self::assertArrayNotHasKey('/objects/department/records', $paths);

        $schemas = self::map(self::map($document['components'])['schemas']);
        $read = self::map(self::map(self::map($schemas['employee.Record'])['properties'])['values']);
        $readable = self::map($read['properties']);
        // The salary, restricted for reading, and the password: not read.
        self::assertSame(['name', 'rate', 'bonus', 'hired', 'meeting', 'starts', 'level', 'labels', 'department', 'contract', 'papers', 'state', 'active', 'listed', 'visible'], array_keys($readable));
        self::assertSame(['type' => ['string', 'null'], 'format' => 'date', 'title' => 'Hired'], $readable['hired']);
        self::assertSame(['junior', 'senior', null], self::map($readable['level'])['enum']);
        self::assertSame(['anyOf' => [['$ref' => '#/components/schemas/File'], ['type' => 'null']], 'title' => 'Contract'], $readable['contract']);

        $written = self::map(self::map($schemas['employee.Values'])['properties']);
        // The bonus, restricted for writing: not written; the password is.
        self::assertSame(['name', 'rate', 'hired', 'meeting', 'starts', 'level', 'labels', 'department', 'contract', 'papers', 'secret', 'state', 'active', 'listed', 'visible'], array_keys($written));
    }

    public function testForAKeyThatReads(): void
    {
        $document = $this->documentFor([Permissions::record('employee', RecordAction::Read), Permissions::record('department', RecordAction::Read)]);

        $paths = self::map($document['paths']);
        self::assertSame(['get'], array_keys(self::map($paths['/objects/employee/records'])));
        self::assertSame(['parameters', 'get'], array_keys(self::map($paths['/objects/employee/records/{id}'])));
        self::assertArrayNotHasKey('/objects/employee/records/{id}/transitions/{field}/{name}', $paths);
        self::assertArrayHasKey('/objects/department/records', $paths);
        $schemas = self::map(self::map($document['components'])['schemas']);
        self::assertArrayNotHasKey('employee.Values', $schemas);
    }

    public function testTheMessagesForATokenGivenThem(): void
    {
        self::createUser('ada@example.com');
        foreach ([Permissions::API_TOKENS, Permissions::MESSAGES] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', $item);
        }
        $keys = self::getContainer()->get(ApiKeyManager::class);
        $paths = fn (ApiKeyScope $scope, bool $messages): array => self::map($this->document($keys->createPersonal('Mine', 'ada@example.com', $scope, 30, $messages)->token)['paths']);

        $written = $paths(ApiKeyScope::Write, true);
        self::assertSame(['get', 'post'], array_keys(self::map($written['/conversations'])));
        self::assertSame(['parameters', 'put', 'delete'], array_keys(self::map($written['/messages/{id}/reactions/{emoji}'])));
        // Every endpoint there is, and no other.
        $described = [];
        foreach ($written as $path => $operations) {
            if (str_starts_with($path, '/conversations') || str_starts_with($path, '/messages')) {
                foreach (array_diff(array_keys(self::map($operations)), ['parameters']) as $method) {
                    $described[] = strtoupper($method).' '.$path;
                }
            }
        }
        $routes = [];
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            if (str_starts_with($name, 'api_conversation_') || str_starts_with($name, 'api_message_')) {
                $routes[] = $route->getMethods()[0].' '.substr($route->getPath(), \strlen('/api/v1'));
            }
        }
        self::assertEqualsCanonicalizing($routes, $described);

        $read = $paths(ApiKeyScope::Read, true);
        self::assertSame(['get'], array_keys(self::map($read['/conversations'])));
        self::assertArrayNotHasKey('/messages/{id}', $read);
        self::assertArrayNotHasKey('/conversations', $paths(ApiKeyScope::Write, false));
    }

    public function testOnlyWithAKey(): void
    {
        $this->client->request('GET', '/api/v1/openapi.json');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * The document for a key whose role holds $permissions, valid by the OpenAPI 3.1 schema.
     *
     * @param list<string> $permissions
     *
     * @return array<string, mixed>
     */
    private function documentFor(array $permissions): array
    {
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_SYNC', null, $permissions);

        return $this->document(self::getContainer()->get(ApiKeyManager::class)->create('Sync', 'ROLE_SYNC', null, null)->token);
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $token): array
    {
        $this->client->request('GET', '/api/v1/openapi.json', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();

        $validator = new Validator();
        // Checking, not filling: no default written into the document.
        $validator->parser()->setOption('allowDefaults', false);
        // opis resolves the schema's "$dynamicRef": "#meta" to the document's root; with no dialect
        // extending it, it means $defs/schema (any object or boolean), said plainly here.
        $schema = str_replace('"$dynamicRef": "#meta"', '"$ref": "#/$defs/schema"', (string) file_get_contents(self::SCHEMA));
        $result = $validator->validate(json_decode($content, flags: \JSON_THROW_ON_ERROR), $schema);
        $error = $result->error();
        self::assertNull($error, null === $error ? '' : (string) json_encode((new ErrorFormatter())->format($error), \JSON_PRETTY_PRINT));

        return self::map(json_decode($content, true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);
        $map = [];
        foreach ($value as $key => $member) {
            $map[(string) $key] = $member;
        }

        return $map;
    }
}
