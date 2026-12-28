<?php

declare(strict_types=1);

namespace App\Module\Access\Application;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Event\FieldDefinitionPurged;
use App\Module\Metadata\Contract\Event\FieldDefinitionRenamed;
use App\Module\Metadata\Contract\Event\FieldRestrictionChanged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionCreated;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionRenamed;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Keeps the RBAC items the application checks: the four record permissions of every
 * object, the read and write permissions of every restricted field, the admin permission and
 * the super admin role. The permissions of an object or a field follow it: renamed with it (the
 * roles and users holding them keep them), removed when it is purged. A field's are made when
 * it is restricted and removed when its restriction is lifted: only a restricted field has any.
 */
final class PermissionSynchronizer implements AccessSetupInterface
{
    public function __construct(
        private readonly RbacManagerInterface $rbac,
        private readonly ItemStorageInterface $items,
        private readonly MetadataRegistryInterface $metadata,
    ) {
    }

    /**
     * Runs in the transaction creating the object: its permissions exist as soon as it does.
     */
    #[AsEventListener]
    public function onObjectCreated(ObjectDefinitionCreated $event): void
    {
        $this->syncObject($event->objectName);
    }

    #[AsEventListener]
    public function onObjectRenamed(ObjectDefinitionRenamed $event): void
    {
        foreach (RecordAction::cases() as $action) {
            $this->rename(Permissions::record($event->before->name, $action), Permissions::record($event->newName, $action));
        }
        foreach ([...$event->before->fields, ...$event->before->archivedFields] as $field) {
            foreach (FieldAction::cases() as $action) {
                $this->rename(Permissions::field($event->before->name, $field->name, $action), Permissions::field($event->newName, $field->name, $action));
            }
        }
        $this->syncObject($event->newName);
    }

    #[AsEventListener]
    public function onObjectPurged(ObjectDefinitionPurged $event): void
    {
        foreach (RecordAction::cases() as $action) {
            $this->removePermission(Permissions::record($event->object->name, $action));
        }
        foreach ([...$event->object->fields, ...$event->object->archivedFields] as $field) {
            foreach (FieldAction::cases() as $action) {
                $this->removePermission(Permissions::field($event->object->name, $field->name, $action));
            }
        }
    }

    /**
     * Runs in the transaction restricting the field: its permissions exist as soon as the
     * restriction does, and go with it.
     */
    #[AsEventListener]
    public function onFieldRestrictionChanged(FieldRestrictionChanged $event): void
    {
        foreach (self::fieldActions($event->restriction) as $action => $wanted) {
            $name = Permissions::field($event->objectName, $event->fieldName, FieldAction::from($action));
            if ($wanted) {
                $this->ensure($name, AuthItemType::PERMISSION, self::fieldDescription($event->objectName, $event->fieldName, FieldAction::from($action)));
            } else {
                $this->removePermission($name);
            }
        }
    }

    #[AsEventListener]
    public function onFieldRenamed(FieldDefinitionRenamed $event): void
    {
        foreach (FieldAction::cases() as $action) {
            $this->rename(Permissions::field($event->before->name, $event->fieldName, $action), Permissions::field($event->before->name, $event->newName, $action));
        }
    }

    #[AsEventListener]
    public function onFieldPurged(FieldDefinitionPurged $event): void
    {
        foreach (FieldAction::cases() as $action) {
            $this->removePermission(Permissions::field($event->object->name, $event->field->name, $action));
        }
    }

    /**
     * @return list<string> the items created
     */
    public function syncAll(): array
    {
        $created = $this->syncBase();
        foreach (array_keys($this->metadata->allObjects()) as $objectName) {
            $created = [...$created, ...$this->syncObject($objectName)];
        }

        return $created;
    }

    /**
     * @return list<string> the items created
     */
    public function syncBase(): array
    {
        return array_values(array_filter([
            $this->ensure(Permissions::ADMINISTER, AuthItemType::PERMISSION, 'Manage objects, fields, search and tables'),
            $this->ensure(Permissions::MEMBERS, AuthItemType::PERMISSION, 'Manage the members of the workspace and their roles'),
            $this->ensure(Permissions::ROLES, AuthItemType::PERMISSION, 'Define the roles of the workspace'),
            $this->ensure(Permissions::WORKFLOWS, AuthItemType::PERMISSION, 'Define the workflows of the workspace and see their runs'),
            $this->ensure(Permissions::SETTINGS, AuthItemType::PERMISSION, 'Change the settings of the workspace: its theme and its language'),
            $this->ensure(Permissions::HISTORY, AuthItemType::PERMISSION, 'See the history of every record of the workspace, as far as the other permissions let read them'),
            $this->ensure(Permissions::API, AuthItemType::PERMISSION, 'Make and revoke the API keys of the workspace, each acting as a role one may give'),
            $this->ensure(Permissions::PORTAL, AuthItemType::PERMISSION, 'Choose the objects whose records sign in to the portal, and give or take their access'),
            $this->ensure(Permissions::API_TOKENS, AuthItemType::PERMISSION, 'Make personal API tokens, each acting as oneself'),
            $this->ensure(Permissions::ASSISTANT, AuthItemType::PERMISSION, 'Talk to the assistant of the application, which acts as oneself'),
            $this->ensure(Permissions::PERSONAL_DASHBOARDS, AuthItemType::PERMISSION, 'Make dashboards of one\'s own, seen by nobody else'),
            $this->ensure(Permissions::MESSAGES, AuthItemType::PERMISSION, 'Write to the other members who hold it, and read their messages'),
            $this->ensure(Permissions::SUPER_ADMIN_ROLE, AuthItemType::ROLE, 'Every permission, now and future'),
        ]));
    }

    /**
     * @return list<string> the items created
     */
    public function syncObject(string $objectName): array
    {
        $created = [];
        foreach (RecordAction::cases() as $action) {
            $name = $this->ensure(
                Permissions::record($objectName, $action),
                AuthItemType::PERMISSION,
                \sprintf('%s the records of "%s"', ucfirst($action->value), $objectName),
            );
            if (null !== $name) {
                $created[] = $name;
            }
        }
        $object = $this->metadata->allObjects()[$objectName] ?? null;
        foreach (null === $object ? [] : $object->fields as $field) {
            foreach (self::fieldActions($field->restriction) as $action => $wanted) {
                $name = $wanted ? $this->ensure(Permissions::field($objectName, $field->name, FieldAction::from($action)), AuthItemType::PERMISSION, self::fieldDescription($objectName, $field->name, FieldAction::from($action))) : null;
                if (null !== $name) {
                    $created[] = $name;
                }
            }
        }

        return $created;
    }

    /**
     * The field's permissions a restriction calls for: write when it is restricted at all, read
     * when it is restricted for reading.
     *
     * @return array<string, bool> action => wanted
     */
    private static function fieldActions(?FieldRestriction $restriction): array
    {
        return [
            FieldAction::Read->value => FieldRestriction::Read === $restriction,
            FieldAction::Write->value => null !== $restriction,
        ];
    }

    private static function fieldDescription(string $objectName, string $fieldName, FieldAction $action): string
    {
        return \sprintf('%s the restricted field "%s" of "%s"', ucfirst($action->value), $fieldName, $objectName);
    }

    private function rename(string $old, string $new): void
    {
        if (null !== $this->items->getItem($old)) {
            $this->rbac->renameItem($old, $new);
        }
    }

    public function ensurePermission(string $name, string $description): void
    {
        $this->ensure($name, AuthItemType::PERMISSION, $description);
    }

    public function removePermission(string $name): void
    {
        if (null === $this->items->getItem($name)) {
            return;
        }
        $this->rbac->removeItem($name);
    }

    private function ensure(string $name, AuthItemType $type, string $description): ?string
    {
        if (null !== $this->items->getItem($name)) {
            return null;
        }
        $this->rbac->addItem($name, $type, $description);

        return $name;
    }
}
