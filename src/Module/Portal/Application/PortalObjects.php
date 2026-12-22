<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Metadata\Contract\Event\FieldDefinitionPurged;
use App\Module\Metadata\Contract\Event\FieldDefinitionRenamed;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionRenamed;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Portal\Domain\Repository\PortalObjectRepository;
use App\Shared\Message\Message;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Which objects of the workspace are portal objects, and their email field; kept in step with
 * the model (an object or a field renamed or purged), inside the transaction that changes it.
 */
final class PortalObjects
{
    /** The field type an identity takes its address from. */
    public const string EMAIL_TYPE = 'email';

    public function __construct(
        private readonly PortalObjectRepository $objects,
        private readonly PortalIdentityRepository $identities,
        private readonly MetadataRegistryInterface $metadata,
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
     * Makes the object a portal object, or changes its email field: one of its own fields, of
     * the email type, not archived.
     *
     * @throws PortalRefused no such object, or no such email field
     */
    public function enable(string $object, string $emailField): PortalObject
    {
        if (!$this->metadata->hasObject($object)) {
            throw new PortalRefused(new Message('portal.object.unknown', 'There is no object "%object%".', ['object' => $object]));
        }
        $definition = $this->metadata->getObject($object);
        $field = $definition->fields[$emailField] ?? null;
        if (null === $field || self::EMAIL_TYPE !== $field->type) {
            throw new PortalRefused(new Message('portal.object.not_an_email_field', 'The email field must be one of the object\'s email fields: "%field%" is not.', ['field' => $emailField]));
        }
        $portalObject = new PortalObject($object, $emailField, $this->objects->find($object)->createdAt ?? new \DateTimeImmutable());
        $this->objects->save($portalObject);

        return $portalObject;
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

    #[AsEventListener]
    public function onObjectRenamed(ObjectDefinitionRenamed $event): void
    {
        $this->objects->rename($event->before->name, $event->newName);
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
        $this->objects->renameEmailField($event->before->name, $event->fieldName, $event->newName);
    }

    /**
     * The email field purged: the identities keep their address and may still sign in, but no
     * longer follow the record's, and no access can be given until another field is chosen.
     */
    #[AsEventListener]
    public function onFieldPurged(FieldDefinitionPurged $event): void
    {
        $this->objects->renameEmailField($event->object->name, $event->field->name, null);
    }
}
