<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Message\Message;
use App\Tests\Support\CreatesPetObject;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The write policies applied (phase 5 of docs/internal/conditional-permissions-plan.md): a vet
 * edits and deletes dogs only, changes some fields only, writes pets lighter than 80, and their
 * writes are given presets.
 */
final class RecordWriteScopeTest extends KernelTestCase
{
    use CreatesPetObject;

    private const string DOGS = '{"field":"species","op":"eq","value":"dog"}';
    private const string LIGHT = '{"field":"weight","op":"lt","value":80}';

    private string $rex;

    private string $tom;

    protected function setUp(): void
    {
        $container = self::getContainer();
        self::createPetObject($container);
        $this->rex = $this->records()->create(new RecordInput('pet', ['name' => 'Rex', 'species' => 'dog', 'age' => 3, 'weight' => 20, 'chip_code' => '1']))->id;
        $this->tom = $this->records()->create(new RecordInput('pet', ['name' => 'Tom', 'species' => 'cat']))->id;

        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_VET', null, [Permissions::record('pet', RecordAction::Read)]);
        $roles->createRole('ROLE_CLERK', null, [Permissions::record('pet', RecordAction::Update)]);
        $policies = $container->get(RecordPoliciesInterface::class);
        $me = Reference::variable('CURRENT_USER.email');
        $policies->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Update, RuleJson::decodeString(self::DOGS), ['name', 'weight', 'vaccinated'], RuleJson::decodeString(self::LIGHT), ['owner_email' => $me]));
        $policies->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Create, fields: ['name', 'species', 'weight'], validation: RuleJson::decodeString(self::LIGHT), presets: ['vaccinated' => true, 'owner_email' => $me]));
        $policies->save(new RecordPolicy('ROLE_VET', 'pet', RecordAction::Delete, RuleJson::decodeString(self::DOGS)));
    }

    public function testAnEditReachesTheRowsOfTheRoleOnly(): void
    {
        $this->signInWith(['ROLE_VET']);

        self::assertSame('Rexy', $this->records()->update($this->rex, new RecordInput('pet', ['name' => 'Rexy']))->get('name'));
        self::assertTrue($this->records()->permits(RecordWriteAction::Update, 'pet', $this->rex));
        self::assertFalse($this->records()->permits(RecordWriteAction::Update, 'pet', $this->tom));
        self::assertSame(['' => ['record.value.policy_row']], $this->refusal(fn () => $this->records()->update($this->tom, new RecordInput('pet', ['name' => 'Tommy']))));
        // Nor out of them: a dog turned into a cat would leave the vet's reach.
        self::assertSame(['species' => ['record.value.restricted'], '' => ['record.value.policy_leaves']], $this->refusal(fn () => $this->records()->update($this->rex, new RecordInput('pet', ['species' => 'cat']))));
    }

    public function testAnEditChangesTheFieldsOfTheListOnly(): void
    {
        $this->signInWith(['ROLE_VET']);

        self::assertSame(['age' => ['record.value.restricted']], $this->refusal(fn () => $this->records()->update($this->rex, new RecordInput('pet', ['age' => 4]))));
        // A form sends the fields it shows, changed or not: the unchanged ones pass.
        self::assertSame('Rexy', $this->records()->update($this->rex, new RecordInput('pet', ['name' => 'Rexy', 'age' => 3, 'species' => 'dog', 'chip_code' => '1']))->get('name'));
        // A text compares as text: "1.0" would be written, so it is a change.
        self::assertSame(['chip_code' => ['record.value.restricted']], $this->refusal(fn () => $this->records()->update($this->rex, new RecordInput('pet', ['chip_code' => '1.0']))));

        $fields = self::getContainer()->get(FieldAccessInterface::class);
        $pet = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet');
        self::assertTrue($fields->canWrite($pet, $pet->field('name'), false));
        self::assertFalse($fields->canWrite($pet, $pet->field('age'), false));
        self::assertFalse($fields->canWrite($pet, $pet->field('species'), false));
        self::assertTrue($fields->canWrite($pet, $pet->field('species'), true), 'The create list has it.');
    }

    public function testAWriteMatchesTheValidationOfTheRole(): void
    {
        $this->signInWith(['ROLE_VET']);

        $refusal = $this->refusal(fn () => $this->records()->update($this->rex, new RecordInput('pet', ['weight' => 90])), messages: true);
        self::assertSame('record.value.policy_validation', $refusal[''][0]->key ?? null);
        self::assertSame('Weight is less than 80', $refusal[''][0]->parameters['%rule%'] ?? null);
        self::assertSame(['' => ['record.value.policy_validation']], $this->refusal(fn () => $this->records()->create(new RecordInput('pet', ['name' => 'Bolt', 'species' => 'dog', 'weight' => 90]))));
    }

    public function testACreateGivesTheFieldsOfItsListAndItsPresets(): void
    {
        $this->signInWith(['ROLE_VET']);

        $bolt = $this->records()->create(new RecordInput('pet', ['name' => 'Bolt', 'species' => 'dog', 'weight' => 10]));
        self::assertTrue($bolt->get('vaccinated'), 'Out of the list, so out of the form: the preset gives it.');
        self::assertSame('bruno@example.com', $bolt->get('owner_email'));
        self::assertSame(['age' => ['record.value.restricted']], $this->refusal(fn () => $this->records()->create(new RecordInput('pet', ['name' => 'Fido', 'weight' => 5, 'age' => 2]))));
        // False is a value too: a box out of the list can't be unticked past its preset.
        self::assertSame(['vaccinated' => ['record.value.restricted']], $this->refusal(fn () => $this->records()->create(new RecordInput('pet', ['name' => 'Fido', 'weight' => 5, 'vaccinated' => false]))));
    }

    public function testAnEditPresetsTheFieldsStillEmptyOnly(): void
    {
        $this->signInWith(['ROLE_VET']);

        self::assertSame('bruno@example.com', $this->records()->update($this->rex, new RecordInput('pet', ['name' => 'Rexy']))->get('owner_email'));
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $this->records()->update($this->rex, new RecordInput('pet', ['owner_email' => 'ada@example.com']));
        $this->signInWith(['ROLE_VET'], 'carla@example.com');
        self::assertSame('ada@example.com', $this->records()->update($this->rex, new RecordInput('pet', ['name' => 'Rex']))->get('owner_email'));
    }

    public function testADeleteReachesTheRowsOfTheRoleOnly(): void
    {
        $this->signInWith(['ROLE_VET']);

        try {
            $this->records()->delete('pet', $this->tom);
            self::fail('Refused.');
        } catch (RecordDeleteRestricted $e) {
            self::assertInstanceOf(Message::class, $e->text());
            self::assertSame('record.delete_policy', $e->text()->key);
        }
        self::assertFalse($this->records()->permits(RecordWriteAction::Delete, 'pet', $this->tom));
        $this->records()->delete('pet', $this->rex);
        self::assertNull(self::getContainer()->get(RecordFinderInterface::class)->find('pet', $this->rex));
    }

    public function testARoleWithNoConditionOrNoOneSignedInWritesAnyRow(): void
    {
        $this->records()->update($this->tom, new RecordInput('pet', ['name' => 'Tommy']));

        $this->signInWith(['ROLE_VET', 'ROLE_CLERK']);
        self::assertSame('Thomas', $this->records()->update($this->tom, new RecordInput('pet', ['name' => 'Thomas', 'age' => 9]))->get('name'));
    }

    public function testAWorkflowActingAsTheRoleWritesItsRows(): void
    {
        $fields = self::getContainer()->get(FieldAccessInterface::class);

        self::assertSame(['' => ['record.value.policy_row']], $this->refusal(fn () => $fields->asRole('ROLE_VET', fn () => $this->records()->update($this->tom, new RecordInput('pet', ['name' => 'Tommy'])))));
    }

    /**
     * @param list<string> $roles
     */
    private function signInWith(array $roles, string $email = 'bruno@example.com'): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser($email, 'correct horse battery staple', 'Bruno', 'Munari');
        foreach ($roles as $role) {
            $container->get(RbacManagerInterface::class)->assign($email, $role);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier($email);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    /**
     * @return array<string, list<string|Message>>|array<string, list<string>>
     */
    private function refusal(callable $write, bool $messages = false): array
    {
        try {
            $write();
        } catch (RecordValidationFailed $e) {
            return $messages ? $e->errors : array_map(static fn (array $list): array => array_map(static fn (string|Message $message): string => $message instanceof Message ? $message->key : $message, $list), $e->errors);
        }
        self::fail('Refused.');
    }

    private function records(): RecordManagerInterface
    {
        return self::getContainer()->get(RecordManagerInterface::class);
    }
}
