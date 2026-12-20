<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_form: the forms of the model, or one's definition to change with save_form.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetFormTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function name(): string
    {
        return 'get_form';
    }

    public function title(): string
    {
        return 'Get a form';
    }

    public function description(): string
    {
        return 'Without a form, lists the forms of the model (the multi-step forms opened from the navigation, which fill several objects at once). With one, gives its definition, the YAML save_form takes back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'form' => ['type' => 'string', 'description' => 'The form\'s name; leave it out for the list.', 'maxLength' => 63],
            ],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(false);
        if (!isset($arguments['form'])) {
            $forms = [];
            foreach ($this->metadata->allForms() as $form) {
                $forms[] = ['name' => $form->name, 'label' => $form->label];
            }

            return ['forms' => $forms];
        }
        $name = McpModel::text($arguments['form']);
        if (!$this->metadata->hasForm($name)) {
            throw new McpToolFailed(\sprintf('No form "%s": get_form without one lists them.', $name));
        }
        $form = $this->metadata->getForm($name);

        return ['name' => $form->name, 'label' => $form->label, 'definition' => $form->source];
    }
}
