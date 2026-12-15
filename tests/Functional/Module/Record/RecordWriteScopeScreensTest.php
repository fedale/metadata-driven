<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The write policies on a record's page: a vet editing and deleting dogs only sees a cat's page
 * read only, without its Delete button, and a dog's page offers the fields of their list only.
 */
final class RecordWriteScopeScreensTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    private string $rex;

    private string $tom;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        self::createPetObject($container);
        $records = $container->get(RecordManagerInterface::class);
        $this->rex = $records->create(new RecordInput('pet', ['name' => 'Rex', 'species' => 'dog']))->id;
        $this->tom = $records->create(new RecordInput('pet', ['name' => 'Tom', 'species' => 'cat']))->id;

        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_VET', null, [Permissions::record('pet', RecordAction::Read)]);
        $policies = $container->get(RecordPoliciesInterface::class);
        $dogs = RuleJson::decodeString('{"field":"species","op":"eq","value":"dog"}');
        $policies->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Update, $dogs, ['name', 'weight']));
        $policies->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Delete, $dogs));
        self::signIn($this->client, 'vet@example.com', ['ROLE_VET']);
    }

    public function testARecordOutOfTheRowsIsReadOnly(): void
    {
        $crawler = $this->client->request('GET', \sprintf('/o/pet/%s/edit', $this->tom));

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-delete-form');
        self::assertCount(0, $crawler->selectButton('Save'));

        $this->client->request('GET', \sprintf('/o/pet/%s/edit', $this->rex));
        self::assertSelectorExists('.md-delete-form');
    }

    public function testTheFormOffersTheFieldsOfTheListOnly(): void
    {
        $crawler = $this->client->request('GET', \sprintf('/o/pet/%s/edit', $this->rex));

        self::assertNull($crawler->filter('[name$="[name]"]')->attr('disabled'));
        self::assertSame('disabled', $crawler->filter('[name$="[species]"]')->attr('disabled'));

        $this->client->submitForm('Save', ['record[name]' => 'Rexy']);
        self::assertResponseRedirects('/o/pet', 303);
    }
}
