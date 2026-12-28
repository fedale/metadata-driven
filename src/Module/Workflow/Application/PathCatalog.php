<?php

declare(strict_types=1);

namespace App\Module\Workflow\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Workflow\Application\Definition\Definition;
use App\Module\Workflow\Application\Definition\FormInput;
use App\Module\Workflow\Application\Definition\Step;
use App\Module\Workflow\Application\Definition\StepType;
use App\Module\Workflow\Application\Definition\TriggerEvent;
use App\Module\Workflow\Application\Engine\ActiveWorkflows;
use App\Module\Workflow\Application\Secrets\WorkflowSecrets;

/**
 * The paths a definition's steps can read, as the variable picker offers them: the trigger's
 * record and its fields, the context of the run, each step's output. Which step may read which
 * output is DefinitionValidator's to say.
 */
final class PathCatalog
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly ?WorkflowSecrets $secrets = null,
        private readonly ?ActiveWorkflows $workflows = null,
    ) {
    }

    /**
     * @return array{trigger: list<string>, context: list<string>, steps: array<string, list<string>>} the steps' paths by key
     */
    public function paths(?Definition $definition): array
    {
        $context = ['$user.email', '$user.roles', '$workspace.slug', '$workspace.name', '$now', '$today', '$last'];
        if (null === $definition) {
            return ['trigger' => ['$trigger.object', '$trigger.action', '$trigger.record.id', '$trigger.changed'], 'context' => $context, 'steps' => []];
        }

        $object = $definition->trigger->object;
        if ($definition->trigger->isPlatform()) {
            // No workspace's objects: the console's session has none.
            $trigger = TriggerEvent::UserCreated === $definition->trigger->on
                ? ['$trigger.account.email', '$trigger.account.first_name', '$trigger.account.last_name', '$trigger.account.password', '$trigger.workspaces']
                : ['$trigger.workspace.id', '$trigger.workspace.slug', '$trigger.workspace.name', ...(TriggerEvent::MemberAdded === $definition->trigger->on ? ['$trigger.member.email'] : [])];
            $steps = [];
            foreach ($definition->allSteps() as $step) {
                $steps[$step->key] = match ($step->type) {
                    StepType::If => [$step->key.'.branch'],
                    StepType::Filter => [$step->key.'.passed'],
                    StepType::InstallPackage => [$step->key.'.installed'],
                    StepType::AssignRole => [$step->key.'.given'],
                    StepType::HttpRequest => [$step->key.'.status', $step->key.'.body', $step->key.'.headers'],
                    StepType::SendEmail => [$step->key.'.recipients', $step->key.'.left_out', $step->key.'.sent'],
                    default => [],
                };
            }

            return ['trigger' => $trigger, 'context' => ['$workspace.slug', '$workspace.name', '$now', '$today', '$last'], 'steps' => array_filter($steps, static fn (array $paths): bool => [] !== $paths)];
        }
        if ($definition->trigger->isCalled()) {
            // Its input, from the workflow calling it; no record.
            $trigger = array_map(static fn (FormInput $input): string => '$trigger.input.'.$input->name, $definition->trigger->form);
        } elseif ($definition->trigger->isUnattended()) {
            // A time come, a request from outside: no record, no one.
            $trigger = $definition->trigger->isScheduled() ? ['$trigger.scheduled_at'] : ['$trigger.body', '$trigger.query'];
            $context = ['$workspace.slug', '$workspace.name', '$now', '$today', '$last'];
        } else {
            $trigger = $definition->trigger->runsOnAll()
                ? ['$trigger.object', '$trigger.action', '$trigger.records']
                : ['$trigger.object', '$trigger.action', '$trigger.record.id', ...array_map(static fn (string $field): string => '$trigger.record.'.$field, $this->fields($object))];
            if (\in_array($definition->trigger->on, [TriggerEvent::Updated, TriggerEvent::CreatedOrUpdated, TriggerEvent::Transitioned], true)) {
                $trigger = [...$trigger, '$trigger.before.id', ...array_map(static fn (string $field): string => '$trigger.before.'.$field, $this->fields($object))];
            }
            if ($definition->trigger->isManual()) {
                $trigger = [...$trigger, ...array_map(static fn (FormInput $input): string => '$trigger.input.'.$input->name, $definition->trigger->form)];
            } else {
                $trigger[] = '$trigger.changed';
            }
            if (TriggerEvent::Transitioned === $definition->trigger->on) {
                $trigger = [...$trigger, '$trigger.transition.name', '$trigger.transition.from', '$trigger.transition.to'];
            }
        }

        $steps = [];
        foreach ($definition->allSteps() as $step) {
            $key = $step->key;
            $itemObject = StepType::Iterator === $step->type ? $this->itemObject($definition, $step) : null;
            $steps[$key] = match ($step->type) {
                StepType::If => [$key.'.branch'],
                StepType::Filter => [$key.'.passed'],
                StepType::Refuse, StepType::Return => [],
                StepType::RunWorkflow => array_map(static fn (string $name): string => $key.'.'.$name, $this->returned((string) $step->string('workflow'))),
                StepType::SetValues => array_map(static fn (string $field): string => $key.'.'.$field, array_keys($step->values())),
                StepType::DeleteRecord => [$key.'.id'],
                StepType::Wait => [$key.'.until'],
                StepType::HttpRequest => [$key.'.status', $key.'.body', $key.'.headers'],
                StepType::SendEmail, StepType::Notify, StepType::SendMessage => [$key.'.recipients', $key.'.left_out', $key.'.sent'],
                StepType::SearchRecords => [
                    $key.'.records', $key.'.count', $key.'.total', $key.'.first.id',
                    ...array_map(static fn (string $field): string => $key.'.first.'.$field, $this->fields((string) $step->string('object'))),
                ],
                StepType::Iterator => [
                    $key.'.item',
                    ...(null === $itemObject ? [] : [$key.'.item.id', ...array_map(static fn (string $field): string => $key.'.item.'.$field, $this->fields($itemObject))]),
                    $key.'.index',
                    $key.'.count',
                ],
                StepType::Transition, StepType::CreateRecord, StepType::UpdateRecord, StepType::UpsertRecord => [
                    $key.'.id',
                    ...array_map(static fn (string $field): string => $key.'.'.$field, $this->fields((string) $step->string('object'))),
                    ...(StepType::UpsertRecord === $step->type ? [$key.'.created'] : []),
                ],
                // The system admin's: their paths come with their trigger (above).
                StepType::InstallPackage, StepType::AssignRole => [],
            };
        }

        // The workspace's secrets: for an http_request's url, headers and body only.
        $context = [...$context, ...array_map(static fn (string $name): string => '$secrets.'.$name, $this->secrets?->names() ?? [])];

        return ['trigger' => $trigger, 'context' => $context, 'steps' => array_filter($steps, static fn (array $paths): bool => [] !== $paths)];
    }

    /**
     * What a called workflow may return: the values of its return steps.
     *
     * @return list<string>
     */
    private function returned(string $workflow): array
    {
        $called = $this->workflows?->byName($workflow);
        if (null === $called) {
            return [];
        }
        $names = [];
        foreach ($called->definition->allSteps() as $step) {
            if (StepType::Return === $step->type) {
                $names = [...$names, ...array_keys($step->values())];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The object of an iterator's items, when it runs on a search's records or a selection's.
     */
    private function itemObject(Definition $definition, Step $iterator): ?string
    {
        if (1 === preg_match('/^\{\{\s*\$trigger\.records\s*\}\}$/', (string) $iterator->string('items'))) {
            return $definition->trigger->object;
        }
        if (1 !== preg_match('/^\{\{\s*([a-z][a-z0-9_]*)\.records\s*\}\}$/', (string) $iterator->string('items'), $match)) {
            return null;
        }
        foreach ($definition->allSteps() as $step) {
            if ($match[1] === $step->key && StepType::SearchRecords === $step->type) {
                return $step->string('object');
            }
        }

        return null;
    }

    /**
     * The fields of an object the chain holds: every one but the passwords.
     *
     * @return list<string>
     */
    private function fields(string $object): array
    {
        if (!$this->metadata->hasObject($object)) {
            return [];
        }
        $fields = [];
        foreach ($this->metadata->getObject($object)->fields as $name => $field) {
            if ('password' !== $field->type) {
                $fields[] = (string) $name;
            }
        }

        return $fields;
    }
}
