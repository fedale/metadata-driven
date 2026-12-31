<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\CreatesRelatedObjects;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The page of an object's deleted records, and bringing one back from it.
 */
final class DeletedRecordControllerTest extends WebTestCase
{
    use CreatesRelatedObjects;
    use SignsIn;

    private KernelBrowser $client;
    private string $rex;
    private string $visit;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createRelatedObjects(self::getContainer());
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $this->rex = $records->create(new RecordInput('pet', ['name' => 'Rex']))->id;
        $this->visit = $records->create(new RecordInput('visit', ['notes' => 'Vaccine', 'pet' => $this->rex]))->id;
    }

    public function testBringsARecordBackFromTheList(): void
    {
        self::signIn($this->client, 'clerk@example.com', $this->all('pet', 'visit'));
        $this->client->request('GET', '/o/pet');
        self::assertSelectorNotExists('a[href="/o/pet/deleted"]');

        $this->client->request('GET', \sprintf('/o/pet/%s/edit', $this->rex));
        $this->client->submitForm('Delete');
        $this->client->followRedirect();
        $crawler = $this->client->clickLink('Deleted records');

        self::assertResponseIsSuccessful();
        self::assertSame('Pets: deleted records', $crawler->filter('h1')->text());
        self::assertStringContainsString('Rex', $crawler->filter('tbody')->text());
        self::assertStringContainsString('clerk@example.com in the application', $crawler->filter('tbody')->text());

        $this->client->submitForm('Bring back');
        self::assertResponseRedirects(\sprintf('/o/pet/%s/edit', $this->rex));
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'Pet brought back.');
        self::assertAnySelectorTextContains('.md-flash', 'One record deleted with it is back too.');
        self::assertNotNull(self::getContainer()->get(RecordFinderInterface::class)->find('visit', $this->visit));

        $this->client->request('GET', \sprintf('/o/pet/%s/history', $this->rex));
        self::assertSelectorTextContains('.md-history__head strong', 'Brought back');
        $this->client->request('GET', '/o/pet/deleted');
        self::assertAnySelectorTextContains('main', 'No deleted record.');
    }

    public function testNamesWhatToBringBackFirst(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->delete('pet', $this->rex);
        self::signIn($this->client, 'clerk@example.com', $this->all('pet', 'visit'));

        $this->client->request('GET', '/o/visit/deleted');
        self::assertAnySelectorTextContains('tbody', 'because Rex was deleted');
        $this->client->submitForm('Bring back');
        self::assertResponseRedirects('/o/visit/deleted');
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'its Pet, Rex, is deleted too');
    }

    public function testThePetOfAnotherIsNotNamed(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->delete('pet', $this->rex);
        self::signIn($this->client, 'clerk@example.com', $this->all('visit'));

        $this->client->request('GET', '/o/visit/deleted');
        self::assertAnySelectorTextContains('tbody', 'because a record you may not see was deleted');
        $this->client->submitForm('Bring back');
        $crawler = $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'its Pet is deleted too');
        self::assertStringNotContainsString('Rex', $crawler->text());
    }

    public function testAPetOutOfTheRowsOfTheRoleIsNotNamed(): void
    {
        $container = self::getContainer();
        $container->get(RecordManagerInterface::class)->delete('pet', $this->rex);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLERK', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_CLERK', 'pet', RecordAction::Read, RuleJson::decodeString('{"field":"name","op":"neq","value":"Rex"}')));
        self::signIn($this->client, 'clerk@example.com', ['ROLE_CLERK', ...$this->all('visit')]);

        $crawler = $this->client->request('GET', '/o/visit/deleted');
        self::assertAnySelectorTextContains('tbody', 'because a record you may not see was deleted');
        self::assertStringNotContainsString('Rex', $crawler->text());
    }

    public function testNeitherIsOneBehindAFieldTheUserMayNotRead(): void
    {
        $container = self::getContainer();
        $container->get(MetadataManagerInterface::class)->createField('invoice', 'guarantor', 'relation', 'Guarantor', settings: ['target' => 'person', 'onDelete' => 'cascade']);
        $container->get(MetadataManagerInterface::class)->restrictField('invoice', 'guarantor', FieldRestriction::Read);
        $records = $container->get(RecordManagerInterface::class);
        $anna = $records->create(new RecordInput('person', ['full_name' => 'Anna']))->id;
        $records->create(new RecordInput('invoice', ['number' => '12', 'guarantor' => $anna]));
        $records->delete('person', $anna);
        self::signIn($this->client, 'clerk@example.com', $this->all('invoice', 'person'));

        $crawler = $this->client->request('GET', '/o/invoice/deleted');
        self::assertAnySelectorTextContains('tbody', 'because a record you may not see was deleted');
        self::assertStringNotContainsString('Anna', $crawler->text());
        $this->client->submitForm('Bring back');
        $crawler = $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'another record it needs, which you may not see, is deleted too');
        self::assertStringNotContainsString('Guarantor', $crawler->text());
        self::assertStringNotContainsString('Anna', $crawler->text());
    }

    public function testNeedsTheRightToDeleteTheRecordAndThoseDeletedWithIt(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->delete('pet', $this->rex);

        self::signIn($this->client, 'reader@example.com', [Permissions::record('pet', RecordAction::Read)]);
        $this->client->request('GET', '/o/pet');
        self::assertSelectorNotExists('a[href="/o/pet/deleted"]');
        $this->client->request('GET', '/o/pet/deleted');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', \sprintf('/o/pet/%s/restore', $this->rex));
        self::assertResponseStatusCodeSame(403);

        self::signIn($this->client, 'pets@example.com', $this->all('pet'));
        $this->client->request('GET', '/o/pet/deleted');
        $this->client->submitForm('Bring back');
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'also brings back Visits, which you may not delete');
        self::assertNull(self::getContainer()->get(RecordFinderInterface::class)->find('pet', $this->rex));
    }

    public function testFollowsTheRowsOfTheRole(): void
    {
        $container = self::getContainer();
        $records = $container->get(RecordManagerInterface::class);
        $hidden = $records->create(new RecordInput('person', ['full_name' => 'Hidden', 'city' => 'Milan']))->id;
        $kept = $records->create(new RecordInput('person', ['full_name' => 'Kept', 'city' => 'Rome']))->id;
        $mine = $records->create(new RecordInput('person', ['full_name' => 'Mine', 'city' => 'Turin']))->id;
        foreach ([$hidden, $kept, $mine] as $id) {
            $records->delete('person', $id);
        }
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLERK', null, []);
        $policies = $container->get(RecordPoliciesInterface::class);
        $policies->save(new RecordPolicy('ROLE_CLERK', 'person', RecordAction::Read, RuleJson::decodeString('{"field":"city","op":"neq","value":"Milan"}')));
        $policies->save(new RecordPolicy('ROLE_CLERK', 'person', RecordAction::Delete, RuleJson::decodeString('{"field":"city","op":"eq","value":"Turin"}')));
        self::signIn($this->client, 'clerk@example.com', ['ROLE_CLERK']);

        $crawler = $this->client->request('GET', '/o/person/deleted');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Hidden', $crawler->text());
        self::assertStringContainsString('Kept', $crawler->text());
        self::assertSame([\sprintf('/o/person/%s/restore', $mine)], $crawler->filter('form[name="restore_record"]')->each(static fn ($form): ?string => $form->attr('action')));

        // The others by hand, with the token of the page.
        $values = $crawler->selectButton('Bring back')->form()->getPhpValues();
        $this->client->request('POST', \sprintf('/o/person/%s/restore', $kept), $values);
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.md-flash', 'Your role may not bring this record back.');
        $this->client->request('POST', \sprintf('/o/person/%s/restore', $hidden), $values);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return list<string>
     */
    private function all(string ...$objects): array
    {
        $permissions = [];
        foreach ($objects as $object) {
            foreach (RecordAction::data() as $action) {
                $permissions[] = Permissions::record($object, $action);
            }
        }

        return $permissions;
    }
}
