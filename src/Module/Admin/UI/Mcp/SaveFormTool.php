<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * save_form: a form of the model made, or its definition replaced.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SaveFormTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function name(): string
    {
        return 'save_form';
    }

    public function title(): string
    {
        return 'Save a form';
    }

    public function description(): string
    {
        return 'Makes a form of the model, or replaces the definition of the one of that name: its YAML definition, as get_form gives it. It is the spec.definition of a package\'s form, but naming objects and fields by name (object: deal, via: company), not by id. A form is opened from the navigation (change_navigation).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'form' => ['type' => 'string', 'description' => 'The form\'s name, snake_case.', 'maxLength' => 63],
                'definition' => ['type' => 'string', 'description' => 'Its YAML definition.', 'maxLength' => 262144],
            ],
            'required' => ['form', 'definition'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // The definition it replaces is gone.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $name = McpModel::text($arguments['form']);
        $this->mcp->change(fn (): string => $this->manager->saveForm($name, McpModel::text($arguments['definition'])));
        $form = $this->metadata->getForm($name);

        return ['name' => $form->name, 'label' => $form->label, 'definition' => $form->source];
    }
}
