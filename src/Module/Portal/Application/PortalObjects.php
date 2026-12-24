<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Access\Contract\Event\RoleDeleted;
use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Event\FieldDefinitionPurged;
use App\Module\Metadata\Contract\Event\FieldDefinitionRenamed;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionRenamed;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\UniqueFieldDependentInterface;
use App\Module\Portal\Contract\Event\PortalObjectRenamed;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Portal\Domain\Repository\PortalObjectRepository;
use App\Shared\Message\Message;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Which objects of the workspace are portal objects, and their email field; kept in step with
 * the model (an object or a field renamed or purged), inside the transaction that changes it.
 */
final class PortalObjects implements UniqueFieldDependentInterface
{
    /** The field type an identity takes its address from. */
    public const string EMAIL_TYPE = 'email';

    /** The types of the fields a person may sign in with, when unique. */
    public const array LOGIN_TYPES = ['text', 'email', 'tel', 'number'];

    /**
     * Names an object may not have to be a portal object: its portal's address would be one of
     * the portal's own (/portal/login, /portal/link/<token>).
     */
    public const array RESERVED_NAMES = ['login', 'link'];

    public function __construct(
        private readonly PortalObjectRepository $objects,
        private readonly PortalIdentityRepository $identities,
        private readonly MetadataRegistryInterface $metadata,
        private readonly WorkspaceRolesInterface $roles,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    public function find(string $object): ?PortalObject
    {
        return $this->objects->find($object);
    }

    /**
     * @return array<string, PortalObject> by object name
     */
    public function all(): array
    {
        return $this->objects->all();
    }

    /**
     * Makes the object a portal object, or changes its email field and its login fields: the
     * email field one of its own fields of the email type; the login fields among its unique
     * fields of a login type (loginFields()), none meaning the email field.
     *
     * @param list<string> $loginFields
     *
     * @throws PortalRefused no such object, a reserved name, no such email field, or a field one may not sign in with
     */
    public function enable(string $object, string $emailField, array $loginFields = []): PortalObject
    {
        if (!$this->metadata->hasObject($object)) {
            throw new PortalRefused(new Message('portal.object.unknown', 'There is no object "%object%".', ['object' => $object]));
        }
        if (\in_array($object, self::RESERVED_NAMES, true)) {
            throw new PortalRefused(new Message('portal.object.reserved', 'An object named "%object%" can\'t be a portal object: its portal\'s address is taken. Rename it first.', ['object' => $object]));
        }
        $definition = $this->metadata->getObject($object);
        $field = $definition->fields[$emailField] ?? null;
        if (null === $field || self::EMAIL_TYPE !== $field->type) {
            throw new PortalRefused(new Message('portal.object.not_an_email_field', 'The email field must be one of the object\'s email fields: "%field%" is not.', ['field' => $emailField]));
        }
        $loginFields = array_values(array_unique($loginFields));
        $offered = $this->loginFields($object);
        foreach ($loginFields as $loginField) {
            // The email field signs in through the identities' own addresses, unique per object:
            // the field itself need not be unique. Any other needs to be.
            if (!\array_key_exists($loginField, $offered) || ($loginField !== $emailField && !$definition->field($loginField)->isUnique)) {
                throw new PortalRefused(new Message('portal.object.not_a_login_field', 'People sign in with a unique field of the object, of the text, email, phone or number type: "%field%" is not one.', ['field' => $loginField]));
            }
        }
        $current = $this->objects->find($object);
        $portalObject = new PortalObject($object, $emailField, $current->createdAt ?? new \DateTimeImmutable(), $loginFields, $current?->defaultRole, $current?->signupForm, $current?->signupRole, $current->signupDomains ?? []);
        $this->objects->save($portalObject);

        return $portalObject;
    }

    /**
     * The role each identity of the portal object is given as access is given (null: none), one
     * of the workspace's portal roles. Identities given access already keep the roles they have.
     *
     * @throws PortalRefused not a portal object, or not a portal role
     */
    public function setDefaultRole(string $object, ?string $role): PortalObject
    {
        $current = $this->objects->find($object);
        if (null === $current) {
            throw new PortalRefused(new Message('portal.object.not_a_portal', '"%object%" is not a portal object.', ['object' => $object]));
        }
        if (null !== $role && !\array_key_exists($role, $this->roles->roles(RoleAudience::Portal))) {
            throw new PortalRefused(new Message('portal.object.not_a_portal_role', '"%role%" is not a portal role.', ['role' => $role]));
        }
        $portalObject = new PortalObject($object, $current->emailField, $current->createdAt, $current->loginFields, $role, $current->signupForm, $current->signupRole, $current->signupDomains);
        $this->objects->save($portalObject);

        return $portalObject;
    }

    /**
     * The workspace's portal roles, offered as a default role.
     *
     * @return array<string, string|null> role => description
     */
    public function portalRoles(): array
    {
        return $this->roles->roles(RoleAudience::Portal);
    }

    /**
     * The object is no portal object any longer: refused while any of its records has access,
     * which would be taken from them all at once.
     *
     * @throws PortalRefused records still have access
     */
    public function disable(string $object): void
    {
        $count = $this->identities->countOf($object);
        if ($count > 0) {
            throw new PortalRefused(new Message('portal.object.has_identities', 'Remove the portal access of its %count% records first.', ['count' => $count]));
        }
        $this->objects->delete($object);
    }

    /**
     * The email fields an object offers, by name: its own fields of the email type.
     *
     * @return array<string, string> field name => label
     */
    public function emailFields(string $object): array
    {
        $fields = [];
        foreach ($this->metadata->getObject($object)->ownFields() as $field) {
            if (self::EMAIL_TYPE === $field->type) {
                $fields[$field->name] = $field->label;
            }
        }

        return $fields;
    }

    /**
     * The fields an object's people may sign in with, by name: its own unique fields of a login
     * type, and its email fields (the one chosen as the email field signs in through the
     * identities' addresses, unique or not; enable() refuses another that is not unique). One
     * chosen stays unique (usesOfUniqueField()).
     *
     * @return array<string, string> field name => label
     */
    public function loginFields(string $object): array
    {
        $fields = [];
        foreach ($this->metadata->getObject($object)->ownFields() as $field) {
            if (self::EMAIL_TYPE === $field->type || ($field->isUnique && \in_array($field->type, self::LOGIN_TYPES, true))) {
                $fields[$field->name] = $field->label;
            }
        }

        return $fields;
    }

    /**
     * A field the object's people sign in with, other than the email field (which signs in through
     * the identities' own addresses): no longer unique, it would name no one (PortalSignIn).
     */
    public function usesOfUniqueField(string $objectName, string $fieldName): array
    {
        $portalObject = $this->objects->find($objectName);
        if (null === $portalObject || $fieldName === $portalObject->emailField || !\in_array($fieldName, $portalObject->loginFields, true)) {
            return [];
        }

        return [new Message('portal.object.signs_in_with', 'people sign in to the portal of "%object%" with it', ['object' => $objectName])];
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->objects->renameRole($event->role, $event->newName);
    }

    #[AsEventListener]
    public function onRoleDeleted(RoleDeleted $event): void
    {
        $this->objects->renameRole($event->role, null);
    }

    #[AsEventListener]
    public function onObjectRenamed(ObjectDefinitionRenamed $event): void
    {
        if (null === $this->objects->find($event->before->name)) {
            return;
        }
        $this->objects->rename($event->before->name, $event->newName);
        $this->events->dispatch(new PortalObjectRenamed($event->before->name, $event->newName));
    }

    /**
     * The object's records are gone for good: so are their identities (the foreign key cascades).
     */
    #[AsEventListener]
    public function onObjectPurged(ObjectDefinitionPurged $event): void
    {
        $this->objects->delete($event->object->name);
    }

    #[AsEventListener]
    public function onFieldRenamed(FieldDefinitionRenamed $event): void
    {
        $this->objects->renameField($event->before->name, $event->fieldName, $event->newName);
    }

    /**
     * The email field purged: the identities keep their address and may still sign in, but no
     * longer follow the record's, and no access can be given until another field is chosen. A
     * login field purged leaves the list (the email field signs in when none is left).
     */
    #[AsEventListener]
    public function onFieldPurged(FieldDefinitionPurged $event): void
    {
        $this->objects->renameField($event->object->name, $event->field->name, null);
    }
}
