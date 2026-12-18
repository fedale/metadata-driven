<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\ObjectGroup;

use App\Module\Metadata\Contract\Dto\ObjectGroup\ObjectGroupDto;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\Exception\ObjectGroupRefused;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\ObjectGroupsInterface;
use App\Module\Metadata\Domain\Repository\ObjectGroupRepository;
use App\Shared\Message\Message;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/**
 * The groups of objects as the admin page edits them.
 */
#[AsAlias(ObjectGroupsInterface::class)]
final class ObjectGroups implements ObjectGroupsInterface
{
    /** As a navigation section's: lowercase words joined by underscores. */
    public const string NAME_PATTERN = '/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/';

    private const int MAX_NAME_LENGTH = 50;

    private const int MAX_LABEL_LENGTH = 100;

    public function __construct(
        private readonly ObjectGroupRepository $groups,
        private readonly MetadataRegistryInterface $metadata,
    ) {
    }

    public function groups(): array
    {
        $members = $this->groups->members();

        return array_map(
            static fn (array $group): ObjectGroupDto => new ObjectGroupDto($group['id'], $group['name'], $group['label'], $members[$group['id']] ?? []),
            $this->groups->groups(),
        );
    }

    public function createGroup(string $name, string $label): string
    {
        $nameError = $this->nameError($name);
        $errors = null === $nameError ? [] : ['name' => [$nameError]];
        $errors += self::labelErrors($label);
        if ([] !== $errors) {
            throw new MetadataInputInvalid($errors);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->groups->insertGroup($id, $name, trim($label));

        return $id;
    }

    public function relabelGroup(string $id, string $label): void
    {
        $this->group($id);
        $errors = self::labelErrors($label);
        if ([] !== $errors) {
            throw new MetadataInputInvalid($errors);
        }
        $this->groups->relabelGroup($id, trim($label));
    }

    public function deleteGroup(string $id): void
    {
        $this->groups->deleteGroup($this->group($id)['id']);
    }

    public function addObject(string $groupId, string $objectId): void
    {
        $group = $this->group($groupId);
        $object = $this->objectName($objectId);
        if (\in_array($objectId, $this->groups->members()[$groupId] ?? [], true)) {
            throw ObjectGroupRefused::alreadyThere($object, $group['name']);
        }
        $this->groups->insertMember($groupId, $objectId);
    }

    public function removeObject(string $groupId, string $objectId): void
    {
        $group = $this->group($groupId);
        if (!\in_array($objectId, $this->groups->members()[$groupId] ?? [], true)) {
            throw ObjectGroupRefused::notThere($this->objectName($objectId), $group['name']);
        }
        $this->groups->deleteMember($groupId, $objectId);
    }

    /**
     * @return array{id: string, name: string, label: string}
     */
    private function group(string $id): array
    {
        foreach ($this->groups->groups() as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }

        throw ObjectGroupRefused::noGroup($id);
    }

    /**
     * Archived objects included: a group keeps them, and an admin may still take them out.
     */
    private function objectName(string $id): string
    {
        foreach ($this->metadata->allObjects() + $this->metadata->archivedObjects() as $object) {
            if ($object->id === $id) {
                return $object->name;
            }
        }

        throw ObjectGroupRefused::noObject($id);
    }

    private function nameError(string $name): ?Message
    {
        return match (true) {
            1 !== preg_match(self::NAME_PATTERN, $name) || \strlen($name) > self::MAX_NAME_LENGTH => new Message('metadata.object_group.name_invalid', 'Lowercase letters and digits, words joined by underscores, %max% characters at most.', ['max' => self::MAX_NAME_LENGTH]),
            [] !== array_filter($this->groups->groups(), static fn (array $group): bool => $group['name'] === $name) => new Message('metadata.object_group.name_taken', 'Another group has this name.'),
            default => null,
        };
    }

    /**
     * @return array<string, list<Message>>
     */
    private static function labelErrors(string $label): array
    {
        $label = trim($label);
        if ('' === $label || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            return ['label' => [new Message('metadata.object_group.label_invalid', 'A label of 1 to %max% characters.', ['max' => self::MAX_LABEL_LENGTH])]];
        }

        return [];
    }
}
