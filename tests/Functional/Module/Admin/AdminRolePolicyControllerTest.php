<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The custom cells of a role's permission grid and their conditions page: stored and edited,
 * for an action you hold with no condition yourself.
 */
final class AdminRolePolicyControllerTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createPetObject(self::getContainer());
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
    }

    public function testACustomCellShowsItsConditionsAndLinksToThem(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Read, RuleJson::decodeString('{"field":"species","op":"eq","value":"dog"}'), ['name', 'species']));

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET');

        $cell = $crawler->filter('td[data-cell="pet.read"]');
        self::assertStringContainsString('md-perm-matrix__cell--custom', (string) $cell->attr('class'));
        self::assertSame('/admin/roles/ROLE_VET/permissions/pet/read', $cell->attr('data-custom-url'));
        self::assertSame('Pets: read — Rows: Species is Dog · Fields: Name, Species', $cell->filter('label')->attr('title'));
        self::assertCount(1, $cell->filter('input:checked'), 'Custom is allowed, with conditions.');
        self::assertSame('/admin/roles/ROLE_VET/permissions/pet/update', $crawler->filter('td[data-cell="pet.update"]')->attr('data-custom-url'));
        self::assertCount(0, $crawler->filter('td[data-cell="pet.update"].md-perm-matrix__cell--custom'));
    }

    public function testShareSaysItsConditionsDoNotApplyYet(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);

        $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/share');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-callout', 'Records can\'t be shared yet');
    }

    public function testSavesTheConditionsOfAnUpdate(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/update');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-callout', 'An update\'s conditions apply.');
        foreach (['item_rule', 'validation'] as $rule) {
            self::assertCount(1, $crawler->filter(\sprintf('textarea[name="policy[%s]"]', $rule)));
        }
        self::assertContains('$CURRENT_USER', $crawler->filter('datalist#policy-variables option')->extract(['value']));

        $form = $crawler->selectButton('Save')->form([
            'policy[item_rule]' => '{"field":"owner_email","op":"eq","value":{"var":"CURRENT_USER.email"}}',
            'policy[validation]' => '{"field":"weight","op":"lt","value":80}',
            'policy[presets][owner_email]' => '$CURRENT_USER.email',
            'policy[presets][species]' => 'dog',
        ]);
        foreach ($form->all() as $box) {
            if ($box instanceof ChoiceFormField && 'policy[fields][]' === $box->getName()) {
                \in_array($box->availableOptionValues()[0] ?? null, ['name', 'weight'], true) ? $box->tick() : $box->untick();
            }
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/roles/ROLE_VET', 303);

        self::assertEquals(new RecordPolicy(
            'ROLE_VET',
            'pet',
            RecordAction::Update,
            RuleJson::decodeString('{"field":"owner_email","op":"eq","value":{"var":"CURRENT_USER.email"}}'),
            ['name', 'weight'],
            RuleJson::decodeString('{"field":"weight","op":"lt","value":80}'),
            ['species' => 'dog', 'owner_email' => Reference::variable('CURRENT_USER.email')],
        ), $this->policies()->find('ROLE_VET', 'pet', RecordAction::Update));
        self::assertContains(Permissions::record('pet', RecordAction::Update), $this->roles()->permissionsOf('ROLE_VET'), 'Custom gives the permission.');

        // Shown back as saved.
        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/update');
        self::assertSame('$CURRENT_USER.email', $crawler->filter('input[name="policy[presets][owner_email]"]')->attr('value'));
        self::assertCount(2, $crawler->filter('input[name="policy[fields][]"]:checked'));
    }

    public function testEachActionHasItsParts(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/delete');
        self::assertCount(1, $crawler->filter('textarea[name="policy[item_rule]"]'));
        self::assertCount(0, $crawler->filter('[name^="policy[fields]"], [name^="policy[presets]"], textarea[name="policy[validation]"]'));

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/create');
        self::assertCount(0, $crawler->filter('textarea[name="policy[item_rule]"]'), 'No row yet to test on create.');
        self::assertCount(1, $crawler->filter('textarea[name="policy[validation]"]'));
    }

    public function testRefusesARuleThatDoesNotFitOrAnUnknownVariable(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/update');
        $this->client->submit($crawler->selectButton('Save')->form([
            'policy[item_rule]' => '{"field":"colour","op":"eq","value":"red"}',
            'policy[presets][name]' => '$NOBODY',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.gv-form-errors', 'There is no field "colour".');
        self::assertAnySelectorTextContains('.gv-form-errors', 'There is no variable $NOBODY.');
        self::assertNull($this->policies()->find('ROLE_VET', 'pet', RecordAction::Update));
    }

    public function testRemovingTheConditionsKeepsThePermission(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Delete, RuleJson::decodeString('{"field":"age","op":"gt","value":20}')));

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/delete');
        $this->client->submit($crawler->selectButton('Remove the conditions')->form());

        self::assertResponseRedirects('/admin/roles/ROLE_VET', 303);
        self::assertNull($this->policies()->find('ROLE_VET', 'pet', RecordAction::Delete));
        self::assertContains(Permissions::record('pet', RecordAction::Delete), $this->roles()->permissionsOf('ROLE_VET'));
    }

    public function testTheGridTurnsACustomCellPlainOrDenied(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->roles()->createRole('ROLE_VET', null, []);
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Read, fields: ['name']));
        $this->policies()->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Delete));

        // Read turned plain from its menu, Delete denied: what role_matrix_controller.js posts.
        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET');
        $form = $crawler->selectButton('Save')->form(['role[plain]' => 'pet.read']);
        foreach ($form->all() as $field) {
            if ($field instanceof ChoiceFormField && 'checkbox' === $field->getType()) {
                Permissions::record('pet', RecordAction::Read) === ($field->availableOptionValues()[0] ?? null) ? $field->tick() : $field->untick();
            }
        }
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/roles', 303);
        self::assertSame([], $this->policies()->ofRole('ROLE_VET'));
        self::assertSame([Permissions::record('pet', RecordAction::Read)], $this->roles()->permissionsOf('ROLE_VET'));
    }

    public function testOnlyWhoHoldsTheActionWithNoConditionSetsConditions(): void
    {
        $this->roles()->createRole('ROLE_VET', null, []);
        $this->roles()->createRole('ROLE_KEEPER', null, [Permissions::ROLES, Permissions::record('pet', RecordAction::Read), Permissions::record('pet', RecordAction::Update)]);
        self::signIn($this->client, 'keeper@example.com', ['ROLE_KEEPER']);
        // The keeper reads pets with conditions themselves.
        $this->policies()->save(new RecordPolicy('ROLE_KEEPER', 'pet', RecordAction::Read, RuleJson::decodeString('{"field":"species","op":"eq","value":"cat"}')));

        $crawler = $this->client->request('GET', '/admin/roles/ROLE_VET');
        // Held only with conditions: not given, plain or custom.
        self::assertCount(0, $crawler->filter('input[value="record.pet.read"]'));
        self::assertSelectorExists('.md-perm-matrix__toggle--fixed[title="You hold this action only with conditions: you can\'t give it."]');
        self::assertSame('/admin/roles/ROLE_VET/permissions/pet/update', $crawler->filter('td[data-cell="pet.update"]')->attr('data-custom-url'));

        // Forced into the submission, it is no valid choice.
        $token = $crawler->filter('input[name="role[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/roles/ROLE_VET', ['role' => ['permissions' => [Permissions::record('pet', RecordAction::Read)], '_token' => $token]]);
        self::assertResponseStatusCodeSame(422);
        self::assertNotContains(Permissions::record('pet', RecordAction::Read), $this->roles()->permissionsOf('ROLE_VET'));

        $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/read');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/roles/ROLE_VET/permissions/pet/update');
        self::assertResponseIsSuccessful();
    }

    private function policies(): RecordPoliciesInterface
    {
        return self::getContainer()->get(RecordPoliciesInterface::class);
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }
}
