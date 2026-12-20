<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Api\ApiCaller;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * What the model tools of the MCP server share, the granular changes to an installed model as the
 * admin pages make them: who may use them (whoever administers the model, admin.metadata, as those
 * pages ask, or for the roles whoever manages them, admin.roles; and to change anything, a caller
 * allowed to: ApiCaller::changesModel()), an object found by name, a change's refusal in words.
 */
final readonly class McpModel
{
    public function __construct(
        private AccessCheckerInterface $access,
        private MetadataRegistryInterface $metadata,
        private Security $security,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * The caller, once checked: they administer the model, and, $changes, they may change it.
     *
     * @throws McpToolFailed
     */
    public function administrator(bool $changes): void
    {
        $this->caller($changes);
        if (!$this->access->canAdminister()) {
            throw new McpToolFailed('Changing the model needs the permission to administer it (admin.metadata), which you do not hold.');
        }
    }

    /**
     * The caller, once checked: they manage the roles, and, $changes, they may change the model.
     *
     * @throws McpToolFailed
     */
    public function roleManager(bool $changes): void
    {
        $this->caller($changes);
        if (!$this->access->canManageRoles()) {
            throw new McpToolFailed('Roles need the permission to manage them (admin.roles), which you do not hold.');
        }
    }

    /**
     * An object of the model, archived ones included: an administrator sees them all.
     *
     * @throws McpToolFailed
     */
    public function object(mixed $name): ObjectDefinitionDto
    {
        $name = self::text($name);
        if ($this->metadata->hasObject($name)) {
            return $this->metadata->getObject($name);
        }

        return $this->metadata->archivedObjects()[$name] ?? throw new McpToolFailed(\sprintf('No object "%s": list_objects gives them.', $name));
    }

    /**
     * Runs a change of the model; its refusal (a name taken, settings a type refuses, ...) comes
     * back in words, in the caller's language.
     *
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     *
     * @throws McpToolFailed
     */
    public function change(callable $change): mixed
    {
        try {
            return $change();
        } catch (MetadataException $e) {
            throw new McpToolFailed($this->messages->trans($e->text()), 0, $e);
        }
    }

    /**
     * An object as the model tools give it back: what an administrator changes of it.
     *
     * @return array<string, mixed>
     */
    public static function summary(ObjectDefinitionDto $object): array
    {
        $field = static fn (FieldDefinitionDto $field): array => [
            'name' => $field->name,
            'type' => $field->type,
            'label' => $field->label,
            'required' => $field->isRequired,
            'unique' => $field->isUnique,
            'settings' => $field->settings,
            'restricted' => $field->restriction?->value,
            'system' => $field->isSystem,
        ];

        return [
            'name' => $object->name,
            'label' => $object->labelSingular,
            'plural' => $object->labelPlural,
            'icon' => $object->icon,
            'key' => $object->keyType->value,
            'labelField' => $object->labelField,
            'archived' => !$object->isActive,
            'fields' => array_values(array_map($field, $object->fields)),
            'archivedFields' => array_keys($object->archivedFields),
        ];
    }

    /**
     * A field's settings argument, keyed by setting: the server checked it is an object.
     *
     * @return array<string, mixed>
     */
    public static function settings(mixed $value): array
    {
        $settings = [];
        foreach (\is_array($value) ? $value : [] as $key => $setting) {
            $settings[(string) $key] = $setting;
        }

        return $settings;
    }

    /**
     * A text argument: the server checked its type against the tool's schema before the call.
     */
    public static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @throws McpToolFailed
     */
    private function caller(bool $changes): void
    {
        $caller = $this->security->getUser();
        if (!$caller instanceof ApiCaller) {
            throw new McpToolFailed('An API key, a personal token or an application changes the model.');
        }
        if ($changes && !$caller->changesModel()) {
            throw new McpToolFailed('This connection may not change the model: its token reads only, or its application was not allowed model:write. Connect again allowing it.');
        }
    }
}
