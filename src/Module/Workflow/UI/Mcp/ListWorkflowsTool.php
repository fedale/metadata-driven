<?php

declare(strict_types=1);

namespace App\Module\Workflow\UI\Mcp;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Workflow\Application\Definition\FormInput;
use App\Module\Workflow\Application\Engine\ActiveWorkflow;
use App\Module\Workflow\Application\ManualRuns;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_workflows: the manual workflows of an object the caller may run (docs/workflows.md).
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListWorkflowsTool implements McpTool
{
    public function __construct(
        private ManualRuns $runs,
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function name(): string
    {
        return 'list_workflows';
    }

    public function title(): string
    {
        return 'List workflows';
    }

    public function description(): string
    {
        return 'Lists the manual workflows of an object you may run with run_workflow: the actions a person starts from a record\'s page (or on several records at once). Each with its id, its name, its button\'s label, whether it runs on one record or on a selection (selection: "each", a run per record, or "all", one run on them all), and the inputs of its form, which run_workflow takes as answers.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64]],
            'required' => ['object'],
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
        $name = \is_string($arguments['object'] ?? null) ? $arguments['object'] : '';
        try {
            $object = $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw new McpToolFailed(\sprintf('No object "%s". Call list_objects for those you may read.', $name), 0, $e);
        }

        return ['workflows' => array_map(static fn (ActiveWorkflow $workflow): array => [
            'id' => $workflow->workflowId,
            'name' => $workflow->name,
            'label' => $workflow->definition->trigger->label,
            'selection' => $workflow->definition->trigger->selection,
            'inputs' => array_map(static fn (FormInput $input): array => $input->toArray(), $workflow->definition->trigger->form),
        ], $this->runs->runnableOn($object->name))];
    }
}
