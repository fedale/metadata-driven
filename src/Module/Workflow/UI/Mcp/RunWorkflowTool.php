<?php

declare(strict_types=1);

namespace App\Module\Workflow\UI\Mcp;

use App\Module\Workflow\Application\Engine\RunLog;
use App\Module\Workflow\Application\ManualRunRefused;
use App\Module\Workflow\Application\ManualRuns;
use App\Shared\Api\ApiCaller;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Uid\Uuid;

/**
 * run_workflow: a manual workflow run, as its button on a record's page or on a grid's selection,
 * as the caller (who must hold its permission and read the records).
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class RunWorkflowTool implements McpTool
{
    public function __construct(
        private ManualRuns $runs,
        private MessageTranslator $messages,
        private Security $security,
    ) {
    }

    public function name(): string
    {
        return 'run_workflow';
    }

    public function title(): string
    {
        return 'Run a workflow';
    }

    public function description(): string
    {
        return 'Runs a manual workflow (from list_workflows) on a record, or on several when it runs on a selection, with the answers of its form by input name. Its steps may create, change or delete records, send notifications or call other systems, as the workflow says: ask the person before calling it. Gives each run\'s id and status (completed, waiting: it goes on later, failed or refused, with why).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'workflow' => ['type' => 'string', 'description' => 'The workflow\'s id, from list_workflows.', 'maxLength' => 36],
                'record' => ['type' => 'string', 'description' => 'The record it runs on, for a workflow without selection.', 'maxLength' => 64],
                'records' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 64], 'minItems' => 1, 'maxItems' => 500, 'description' => 'The records it runs on, for a workflow with a selection.'],
                'answers' => ['type' => 'object', 'description' => 'Input name => answer: a text, a number, true or false, a date YYYY-MM-DD, one of a select\'s options.'],
            ],
            'required' => ['workflow'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function call(array $arguments): array
    {
        $caller = $this->security->getUser();
        if (!$caller instanceof ApiCaller || !$caller->writes()) {
            throw new McpToolFailed('This connection may only read: its token or application was given reading only (records:read). Connect again allowing it to write.');
        }
        $id = \is_string($arguments['workflow'] ?? null) ? $arguments['workflow'] : '';
        $answers = [];
        foreach (\is_array($arguments['answers'] ?? null) ? $arguments['answers'] : [] as $name => $answer) {
            $answers[(string) $name] = $answer;
        }
        try {
            if (!Uuid::isValid($id)) {
                throw new McpToolFailed(\sprintf('"%s" is no workflow id: call list_workflows.', $id));
            }
            $workflow = $this->runs->get($id);
            if (null !== $workflow->definition->trigger->selection) {
                $records = \is_array($arguments['records'] ?? null) ? $arguments['records'] : (\is_string($arguments['record'] ?? null) ? [$arguments['record']] : []);
                $runs = $this->runs->runOnSelection($workflow, array_values(array_map(static fn (mixed $one): string => \is_scalar($one) ? (string) $one : '', $records)), $answers);
            } else {
                if (isset($arguments['records'])) {
                    throw new McpToolFailed(\sprintf('The workflow "%s" runs on one record at a time: give record, not records.', $workflow->name));
                }
                $runs = [$this->runs->run($workflow, \is_string($arguments['record'] ?? null) ? $arguments['record'] : null, $answers)];
            }
        } catch (ManualRunRefused $e) {
            $lines = [$this->messages->trans($e->text())];
            foreach ($e->errors as $input => $error) {
                $lines[] = $input.': '.$this->messages->trans($error);
            }
            throw new McpToolFailed(implode(' ', $lines), 0, $e);
        }

        return ['runs' => array_map(fn (RunLog $run): array => [
            'id' => $run->id,
            'record' => $run->recordId,
            'status' => $run->status,
            'error' => null === $run->error ? null : $this->messages->trans($run->error),
        ], $runs)];
    }
}
