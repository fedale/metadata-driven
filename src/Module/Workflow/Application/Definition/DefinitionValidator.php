<?php

declare(strict_types=1);

namespace App\Module\Workflow\Application\Definition;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\FieldType\Contract\Dto\StatusMachine;
use App\Module\FieldType\Contract\Dto\StatusTransition;
use App\Module\Messaging\Contract\WorkflowMessagesInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Workflow\Application\Engine\ActiveWorkflows;
use App\Module\Workflow\Application\Secrets\WorkflowSecrets;
use App\Module\Workflow\Domain\Exception\InvalidWorkflowDefinition;
use App\Shared\Message\Message;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks what a definition names, when a version is activated: the objects and fields, each
 * path against what the chain holds at that point (the trigger, and the steps run before it on
 * the way there), each role a step acts as against what the person activating may give.
 *
 * The values themselves are checked when they are written, by the record's own validation.
 */
final class DefinitionValidator
{
    /** The roots of the chain that are always there. */
    public const array ROOTS = ['$trigger', '$user', '$workspace', '$last', '$now', '$today'];

    /** Field types a workflow does not write in phase 1: files come from an upload. */
    private const array UNWRITABLE_TYPES = ['file'];

    /** @var array<string, list<Message>> */
    private array $errors = [];

    /** Checking an HTTP request's url, headers or body: the only places a secret is read. */
    private bool $secretsAllowed = false;

    /** @var list<string>|null the workspace's secrets, read once per validation */
    private ?array $secretNames = null;

    /** @var array<string, string> iterator key => the object of the records it runs on, when known */
    private array $itemObjects = [];

    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly WorkspaceRolesInterface $roles,
        #[Autowire('%app.workflow.max_records%')]
        private readonly int $maxRecords = 200,
        private readonly ?CurrentWorkspace $workspace = null,
        private readonly ?WorkflowSecrets $secrets = null,
        private readonly ?ActiveWorkflows $workflows = null,
        private readonly ?WorkflowMessagesInterface $messages = null,
    ) {
    }

    /**
     * @throws InvalidWorkflowDefinition
     */
    public function validate(Definition $definition): void
    {
        $this->errors = [];
        $this->itemObjects = [];
        $this->secretNames = null;
        $trigger = $definition->trigger;
        // The platform's events are the system admin's, in the console; the others a workspace's.
        $inWorkspace = $this->workspace?->isSelected() ?? true;
        if ($trigger->isPlatform() && $inWorkspace) {
            $this->error('trigger.on', new Message('workflow.definition.platform_in_workspace', 'The platform\'s events are the system admin\'s: a workflow on them is defined in the system console.'));
        } elseif (!$trigger->isPlatform() && !$inWorkspace) {
            $this->error('trigger.on', new Message('workflow.definition.workspace_in_console', 'The system console\'s workflows run on the platform\'s events: %events%.', ['events' => implode(', ', array_column(array_filter(TriggerEvent::cases(), static fn (TriggerEvent $on): bool => $on->isPlatform()), 'value'))]));
        }
        if ([] !== $this->errors) {
            // In the wrong place: nothing it names is there to check.
            throw new InvalidWorkflowDefinition($this->errors);
        }
        $object = $trigger->isPlatform() || $trigger->isUnattended() || $trigger->isCalled() ? null : $this->object($trigger->object, 'trigger.object');
        if (null !== $object && TriggerEvent::Transitioned === $trigger->on) {
            $this->transitionOf($object, (string) $trigger->statusField, $trigger->transition, 'trigger.field', 'trigger.transition');
        }
        if (null !== $object) {
            foreach ($trigger->fields as $i => $field) {
                if (!isset($object->fields[$field])) {
                    $this->error('trigger.fields.'.$i, new Message('workflow.definition.field_unknown', 'Object "%object%" has no field "%field%".', ['object' => $object->name, 'field' => $field]));
                }
            }
        }
        $this->steps($definition->steps, 'steps', $definition, $object, []);

        if ([] !== $this->errors) {
            throw new InvalidWorkflowDefinition($this->errors);
        }
    }

    /**
     * @param list<Step>   $steps
     * @param list<string> $before the keys of the steps run before these, on the way here
     */
    private function steps(array $steps, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        foreach ($steps as $i => $step) {
            $at = $path.'.'.$i;
            $this->step($step, $at, $definition, $trigger, $before);
            foreach ($step->branches as $b => $branch) {
                if (null !== $branch->when) {
                    $this->condition($branch->when, $at.'.branches.'.$b.'.when', $definition, $trigger, $before);
                }
                $this->steps($branch->steps, $at.'.branches.'.$b.'.steps', $definition, $trigger, $before);
            }
            if (StepType::Iterator === $step->type) {
                // Its steps read its item; the steps after it, its count only.
                $this->steps($step->steps, $at.'.steps', $definition, $trigger, [...$before, $step->key]);
            }
            $before[] = $step->key;
        }
    }

    /**
     * @param list<string> $before
     */
    private function step(Step $step, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        if (null !== $step->when) {
            $this->condition($step->when, $path.'.when', $definition, $trigger, $before);
        }
        $target = match ($step->type) {
            StepType::SetValues => $trigger,
            default => null === $step->string('object') ? null : $this->object((string) $step->string('object'), $path.'.object'),
        };
        foreach ($step->values() as $field => $value) {
            if (null !== $target) {
                $definitionOfField = $target->fields[$field] ?? null;
                if (null === $definitionOfField) {
                    $this->error($path.'.values.'.$field, new Message('workflow.definition.field_unknown', 'Object "%object%" has no field "%field%".', ['object' => $target->name, 'field' => $field]));
                } elseif (\in_array($definitionOfField->type, self::UNWRITABLE_TYPES, true)) {
                    $this->error($path.'.values.'.$field, new Message('workflow.definition.field_not_written', 'A workflow does not write a field of type %type%.', ['type' => $definitionOfField->type]));
                }
            }
            $this->paths($value, $path.'.values.'.$field, $definition, $trigger, $before);
        }
        if (StepType::Transition === $step->type && null !== $target) {
            $transition = $this->transitionOf($target, (string) $step->string('field'), (string) $step->string('name'), $path.'.field', $path.'.name');
            if (null !== $transition && [] !== $transition->roles) {
                $role = $step->actAs();
                if (null !== $role && [] === array_filter($transition->roles, fn (string $needed): bool => $needed === $role || $this->access->roleGives($role, $needed))) {
                    $this->error($path.'.act_as', new Message('workflow.definition.transition_role', '"%transition%" is taken by %roles% only: %role% is none of them.', ['transition' => $transition->label, 'roles' => implode(', ', $transition->roles), 'role' => $role]));
                }
                if (null === $role && [] === array_filter($transition->roles, $this->access->holds(...))) {
                    // No way to more power: the users who may take it would take it for you.
                    $this->error($path.'.name', new Message('workflow.definition.transition_not_yours', 'You hold none of %roles%: a step taking "%transition%" as whoever triggered the event may not do what you cannot. Give it an act_as.', ['roles' => implode(', ', $transition->roles), 'transition' => $transition->label]));
                }
            }
        }
        if (StepType::SearchRecords === $step->type && null !== $target) {
            $this->search($step, $path, $target, $definition, $trigger, $before);
        }
        if (StepType::Iterator === $step->type && null !== $items = $step->string('items')) {
            $this->paths($items, $path.'.items', $definition, $trigger, $before);
            // Over a search's records: its item's fields are that object's.
            $source = 1 === preg_match('/^\{\{\s*([a-z][a-z0-9_]*)\.records\s*\}\}$/', $items, $match)
                ? array_values(array_filter($definition->allSteps(), static fn (Step $other): bool => $other->key === $match[1] && StepType::SearchRecords === $other->type))[0] ?? null
                : null;
            if (null !== $source && null !== $object = $source->string('object')) {
                $this->itemObjects[$step->key] = $object;
            }
            // Over a selection's records: the trigger's object.
            if ($definition->trigger->runsOnAll() && 1 === preg_match('/^\{\{\s*\$trigger\.records\s*\}\}$/', $items)) {
                $this->itemObjects[$step->key] = $definition->trigger->object;
            }
        }
        if (StepType::HttpRequest === $step->type) {
            $this->secretsAllowed = true;
            try {
                foreach (['url', 'headers', 'body'] as $option) {
                    $this->paths($step->options[$option] ?? null, $path.'.'.$option, $definition, $trigger, $before);
                }
            } finally {
                $this->secretsAllowed = false;
            }
        }
        foreach (['id', 'message', 'email', 'until'] as $option) {
            if (null !== $step->string($option)) {
                $this->paths($step->string($option), $path.'.'.$option, $definition, $trigger, $before);
            }
        }
        if (StepType::RunWorkflow === $step->type) {
            $this->call($step, $path, $definition, $trigger, $before);
        }
        if (StepType::SendMessage === $step->type) {
            $this->message($step, $path);
        }
        if (\in_array($step->type, [StepType::SendEmail, StepType::Notify, StepType::SendMessage], true)) {
            $this->recipients($step, $path, $definition, $trigger, $before);
            foreach (['subject', 'body', 'title', 'text'] as $option) {
                if (null !== $step->string($option)) {
                    $this->paths($step->string($option), $path.'.'.$option, $definition, $trigger, $before);
                }
            }
            if (null !== $link = $step->link()) {
                $this->object($link['object'], $path.'.link.object');
                $this->paths($link['id'], $path.'.link.id', $definition, $trigger, $before);
            }
        }
        if (StepType::UpsertRecord === $step->type && null !== $target && null !== $match = $step->string('match')) {
            if (true !== ($target->fields[$match] ?? null)?->isUnique) {
                $this->error($path.'.match', new Message('workflow.definition.match_not_unique', 'A unique field of "%object%": the one that tells the record to update.', ['object' => $target->name]));
            }
            if (!\array_key_exists($match, $step->values())) {
                $this->error($path.'.values', new Message('workflow.definition.match_value_required', 'The value of "%field%", the field it matches on, is required.', ['field' => $match]));
            }
        }
        if (StepType::SetValues === $step->type && null !== $trigger) {
            // It changes what someone else writes: the person activating must hold that write too.
            $actions = match ($definition->trigger->on) {
                TriggerEvent::Created => [RecordAction::Create],
                TriggerEvent::Updated, TriggerEvent::Transitioned => [RecordAction::Update],
                TriggerEvent::CreatedOrUpdated => [RecordAction::Create, RecordAction::Update],
                TriggerEvent::Deleted, TriggerEvent::Manual, TriggerEvent::WorkspaceCreated, TriggerEvent::MemberAdded, TriggerEvent::UserCreated, TriggerEvent::Schedule, TriggerEvent::Webhook, TriggerEvent::Called => [],
            };
            if (TriggerEvent::Deleted === $definition->trigger->on) {
                $this->error($path.'.type', new Message('workflow.definition.set_values_on_delete', 'set_values changes the values being written: a delete writes none.'));
            }
            foreach ($actions as $action) {
                $permission = Permissions::record($trigger->name, $action);
                if (!$this->access->holds($permission)) {
                    $this->error($path.'.type', new Message('workflow.definition.set_values_not_yours', 'You do not hold %permission%: a workflow of yours may not change what others write there.', ['permission' => $permission]));
                } elseif (!$this->access->canGrant($permission)) {
                    $this->error($path.'.type', new Message('workflow.definition.set_values_with_conditions', 'You hold %permission% with conditions only: a workflow of yours may not change what others write there.', ['permission' => $permission]));
                }
            }
        }
        if (null === $step->actAs() && ($step->type->writes() || $step->type->reads()) && $definition->trigger->isUnattended()) {
            // No one is behind a time come or a request from outside: no one's permissions.
            $this->error($path.'.act_as', $definition->trigger->isScheduled() ? new Message('workflow.definition.act_as_schedule', 'No one is behind a schedule: a step that reads or writes records acts as a role you may give.') : new Message('workflow.definition.act_as_webhook', 'No one is behind a webhook: a step that reads or writes records acts as a role you may give.'));
        }
        if (null === $step->actAs() && ($step->type->writes() || $step->type->reads()) && null !== $target) {
            // As whoever triggered the event: the person activating must hold it too, or they
            // would write (or read) through the users who do (no way to more power).
            foreach (self::actions($step->type) as $action) {
                $permission = Permissions::record($target->name, $action);
                if (!$this->access->holds($permission)) {
                    $this->error($path.'.type', new Message('workflow.definition.permission_not_yours', 'You do not hold %permission%: a step acting as whoever triggered the event may not do what you cannot. Give it an act_as, a role you may give.', ['permission' => $permission]));
                } elseif (!$this->access->canGrant($permission)) {
                    $this->error($path.'.type', new Message('workflow.definition.permission_with_conditions', 'You hold %permission% with conditions only: a step acting as whoever triggered the event may reach what you cannot. Give it an act_as, a role you may give.', ['permission' => $permission]));
                }
            }
        }
        if (null !== $role = $step->actAs()) {
            if (!\array_key_exists($role, $this->roles->roles())) {
                $this->error($path.'.act_as', new Message('workflow.definition.role_unknown', '"%role%" is no role of this workspace.', ['role' => $role]));
            } elseif (!$this->access->canGrant($role)) {
                // No way to more power: acting as a role is giving it to the workflow.
                $this->error($path.'.act_as', new Message('workflow.definition.role_not_yours', 'You cannot give the role %role%: a workflow you activate may not act as it.', ['role' => $role]));
            }
        }
    }

    /**
     * @param list<string> $before
     */
    private function condition(Condition $condition, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        foreach ($condition->conditions as $i => $nested) {
            $this->condition($nested, $path.'.'.$condition->group.'.'.$i, $definition, $trigger, $before);
        }
        if (null !== $condition->path) {
            $this->path($condition->path, $path.'.field', $definition, $trigger, $before);
            $this->paths($condition->value, $path.'.value', $definition, $trigger, $before);
        }
    }

    /**
     * Checks the {{ … }} of a value, nested in lists and maps.
     *
     * @param list<string> $before
     */
    private function paths(mixed $value, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        if (\is_array($value)) {
            foreach ($value as $key => $nested) {
                $this->paths($nested, $path.'.'.$key, $definition, $trigger, $before);
            }

            return;
        }
        if (\is_string($value) && preg_match_all(DefinitionParser::TEMPLATE, $value, $matches) > 0) {
            foreach ($matches[1] as $found) {
                $this->path($found, $path, $definition, $trigger, $before);
            }
        }
    }

    /**
     * @param list<string> $before
     */
    private function path(string $path, string $at, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        $segments = explode('.', $path);
        $root = $segments[0];
        if ('$secrets' === $root) {
            if (!$this->secretsAllowed) {
                $this->error($at, new Message('workflow.definition.secret_misplaced', 'A secret is read in an http_request\'s url, headers and body only: nowhere it could be written down.'));
            } elseif (!isset($segments[1]) || !\in_array($segments[1], $this->secretNames ??= $this->secrets?->names() ?? [], true)) {
                $this->error($at, new Message('workflow.definition.secret_unknown', 'There is no secret "%secret%": add it on the page of the secrets.', ['secret' => $segments[1] ?? '']));
            }

            return;
        }
        if (!\in_array($root, self::ROOTS, true) && !\in_array($root, $before, true)) {
            $this->error($at, \in_array($root, array_map(static fn (Step $step): string => $step->key, $definition->allSteps()), true)
                ? new Message('workflow.definition.step_not_before', '"%step%" is not run before this point on every way here: its output cannot be read.', ['step' => $root])
                : new Message('workflow.definition.root_unknown', '"%root%" is no step and no root of the chain (%roots%).', ['root' => $root, 'roots' => implode(', ', self::ROOTS)]));

            return;
        }
        if (isset($this->itemObjects[$root], $segments[2]) && 'item' === $segments[1] && 'id' !== $segments[2]) {
            $object = $this->metadata->getObject($this->itemObjects[$root]);
            if (!isset($object->fields[$segments[2]])) {
                $this->error($at, new Message('workflow.definition.field_unknown', 'Object "%object%" has no field "%field%".', ['object' => $object->name, 'field' => $segments[2]]));
            }
        }
        if ('$trigger' !== $root || !isset($segments[1])) {
            return;
        }
        $manual = $definition->trigger->isManual();
        $holds = match (true) {
            TriggerEvent::Called === $definition->trigger->on => ['input'],
            TriggerEvent::WorkspaceCreated === $definition->trigger->on => ['workspace'],
            TriggerEvent::Schedule === $definition->trigger->on => ['scheduled_at'],
            TriggerEvent::Webhook === $definition->trigger->on => ['body', 'query'],
            TriggerEvent::MemberAdded === $definition->trigger->on => ['workspace', 'member'],
            TriggerEvent::UserCreated === $definition->trigger->on => ['account', 'workspaces'],
            $definition->trigger->runsOnAll() => ['object', 'action', 'records', 'input'],
            $manual => ['object', 'action', 'record', 'input'],
            TriggerEvent::Transitioned === $definition->trigger->on => ['object', 'action', 'record', 'before', 'changed', 'transition'],
            default => ['object', 'action', 'record', 'before', 'changed'],
        };
        if (!\in_array($segments[1], $holds, true)) {
            $this->error($at, new Message('workflow.definition.trigger_holds', '$trigger holds %holds%: not "%name%".', ['holds' => implode(', ', $holds), 'name' => $segments[1]]));

            return;
        }
        if ('workspaces' === $segments[1]) {
            // A list, of the workspaces the account joined (id, slug, name each): any index.
            return;
        }
        $platform = ['workspace' => ['id', 'slug', 'name'], 'member' => ['email'], 'account' => ['email', 'first_name', 'last_name', 'password']];
        if (isset($platform[$segments[1]])) {
            if (isset($segments[2]) && !\in_array($segments[2], $platform[$segments[1]], true)) {
                $this->error($at, new Message('workflow.definition.trigger_part_holds', '$trigger.%part% holds %holds%: not "%name%".', ['part' => $segments[1], 'holds' => implode(', ', $platform[$segments[1]]), 'name' => $segments[2]]));
            }

            return;
        }
        if ('input' === $segments[1]) {
            if (isset($segments[2]) && null === $definition->trigger->input($segments[2])) {
                $this->error($at, $definition->trigger->isCalled() ? new Message('workflow.definition.input_unknown', 'It takes no input "%input%".', ['input' => $segments[2]]) : new Message('workflow.definition.form_input_unknown', 'The form has no input "%input%".', ['input' => $segments[2]]));
            }

            return;
        }
        if ('before' === $segments[1] && !\in_array($definition->trigger->on, [TriggerEvent::Updated, TriggerEvent::CreatedOrUpdated, TriggerEvent::Transitioned], true)) {
            $this->error($at, new Message('workflow.definition.before_unavailable', '$trigger.before is the record as it was before an update: not there for this trigger.'));
        }
        $field = $segments[2] ?? null;
        if (\in_array($segments[1], ['record', 'before'], true) && null !== $field && 'id' !== $field && null !== $trigger && !isset($trigger->fields[$field])) {
            $this->error($at, new Message('workflow.definition.field_unknown', 'Object "%object%" has no field "%field%".', ['object' => $trigger->name, 'field' => $field]));
        }
    }

    /**
     * A workflow called: active and on called, its inputs given (the required ones at least, no
     * other), and the person activating may run it (no way to more power: its steps' roles are
     * its own activator's to give).
     *
     * @param list<string> $before
     */
    private function call(Step $step, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        $given = $step->input();
        $this->paths($given, $path.'.input', $definition, $trigger, $before);
        $name = (string) $step->string('workflow');
        $called = $this->workflows?->byName($name);
        if (null === $called || !$called->definition->trigger->isCalled()) {
            $this->error($path.'.workflow', new Message('workflow.definition.called_unknown', 'There is no active workflow "%workflow%" on called.', ['workflow' => $name]));

            return;
        }
        foreach (array_keys($given) as $input) {
            if (null === $called->definition->trigger->input((string) $input)) {
                $this->error($path.'.input.'.$input, new Message('workflow.definition.called_input_unknown', '"%workflow%" takes no input "%input%".', ['workflow' => $name, 'input' => $input]));
            }
        }
        foreach ($called->definition->trigger->form as $input) {
            if ($input->required && !\array_key_exists($input->name, $given)) {
                $this->error($path.'.input', new Message('workflow.definition.called_input_required', '"%workflow%" requires the input "%input%".', ['workflow' => $name, 'input' => $input->name]));
            }
        }
        if (!$this->access->holds(Permissions::workflowRun($called->workflowId))) {
            $this->error($path.'.workflow', new Message('workflow.definition.called_not_yours', 'You may not run "%workflow%": a role of yours must give it, on the roles page.', ['workflow' => $name]));
        }
    }

    /**
     * A send_message's sender, whoever activates the workflow: they may write, to that group too.
     */
    private function message(Step $step, string $path): void
    {
        if (!$this->access->holds(Permissions::MESSAGES)) {
            $this->error($path.'.type', new Message('workflow.definition.messages_not_yours', 'It writes in your name, and you may not use the messages: it takes %permission%.', ['permission' => Permissions::MESSAGES]));
        } elseif (null !== ($group = $step->string('group')) && null !== $this->messages && !isset($this->messages->groups()[$group])) {
            $this->error($path.'.group', new Message('workflow.definition.group_not_yours', 'It writes in your name, and you are in no group with this id.'));
        }
    }

    /**
     * A send_email's, a notify's or a send_message's recipients: roles of the workspace, members' paths, and email
     * fields of a record (the trigger's, its values before, an iterator's item): an address is
     * read from the data only where the metadata says it is one.
     *
     * @param list<string> $before
     */
    private function recipients(Step $step, string $path, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        foreach ($step->recipients() as $i => ['kind' => $kind, 'value' => $value]) {
            $at = $path.'.to.'.$i.'.'.$kind;
            if ('role' === $kind) {
                if (!\array_key_exists($value, $this->roles->roles())) {
                    $this->error($at, new Message('workflow.definition.role_unknown', '"%role%" is no role of this workspace.', ['role' => $value]));
                }
                continue;
            }
            $this->paths($value, $at, $definition, $trigger, $before);
            if ('field' !== $kind || 1 !== preg_match(DefinitionParser::TEMPLATE, $value, $match)) {
                continue;
            }
            $segments = explode('.', $match[1]);
            $object = match (true) {
                '$trigger' === $segments[0] && \in_array($segments[1] ?? null, ['record', 'before'], true) => $trigger,
                isset($this->itemObjects[$segments[0]]) && 'item' === ($segments[1] ?? null) => $this->metadata->hasObject($this->itemObjects[$segments[0]]) ? $this->metadata->getObject($this->itemObjects[$segments[0]]) : null,
                default => null,
            };
            $field = null === $object || !isset($segments[2]) || isset($segments[3]) ? null : ($object->fields[$segments[2]] ?? null);
            if (null === $field || 'email' !== $field->type) {
                $this->error($at, new Message('workflow.definition.email_path_invalid', 'An email field of a record: $trigger.record.<field>, $trigger.before.<field>, or the item of an iterator over records, <key>.item.<field>.'));
            }
        }
    }

    /**
     * A search's tests and sort: fields it may search on; its values' paths; its limit.
     *
     * @param list<string> $before
     */
    private function search(Step $step, string $path, ObjectDefinitionDto $object, Definition $definition, ?ObjectDefinitionDto $trigger, array $before): void
    {
        foreach ($step->where() as $i => $test) {
            $this->searchable($object, $test['field'], $path.'.where.'.$i.'.field');
            if (\array_key_exists('value', $test)) {
                $this->paths($test['value'], $path.'.where.'.$i.'.value', $definition, $trigger, $before);
            }
        }
        if (null !== $sort = $step->string('sort')) {
            $this->searchable($object, $sort, $path.'.sort');
        }
        $limit = $step->options['limit'] ?? null;
        if (\is_int($limit) && $limit > $this->maxRecords) {
            $this->error($path.'.limit', new Message('workflow.definition.too_many_records', 'At most %max% records.', ['max' => $this->maxRecords]));
        }
    }

    /**
     * A Status field of the object, and one of its transitions when named.
     */
    private function transitionOf(ObjectDefinitionDto $object, string $field, ?string $name, string $fieldPath, string $namePath): ?StatusTransition
    {
        $definition = $object->fields[$field] ?? null;
        if (null === $definition || 'status' !== $definition->type) {
            $this->error($fieldPath, new Message('workflow.definition.status_field_unknown', 'Object "%object%" has no status field "%field%".', ['object' => $object->name, 'field' => $field]));

            return null;
        }
        if (null === $name) {
            return null;
        }
        $transition = StatusMachine::fromSettings($definition->settings)->transitions[$name] ?? null;
        if (null === $transition) {
            $this->error($namePath, new Message('workflow.definition.transition_unknown', 'The status "%field%" has no transition "%transition%".', ['field' => $field, 'transition' => $name]));
        }

        return $transition;
    }

    private function searchable(ObjectDefinitionDto $object, string $name, string $path): void
    {
        if ('id' === $name) {
            return;
        }
        $field = $object->fields[$name] ?? null;
        if (null === $field) {
            $this->error($path, new Message('workflow.definition.field_unknown', 'Object "%object%" has no field "%field%".', ['object' => $object->name, 'field' => $name]));
        } elseif (!$field->storesColumn() || null !== $field->fileList() || \in_array($field->type, ['file', 'password'], true)) {
            $this->error($path, new Message('workflow.definition.field_not_searchable', 'A search cannot test or sort on "%field%": a many-to-many, file or password field.', ['field' => $name]));
        }
    }

    /**
     * The record actions a step that writes needs: an upsert creates or updates.
     *
     * @return list<RecordAction>
     */
    private static function actions(StepType $type): array
    {
        return match ($type) {
            StepType::CreateRecord => [RecordAction::Create],
            StepType::UpdateRecord, StepType::Transition => [RecordAction::Update],
            StepType::DeleteRecord => [RecordAction::Delete],
            StepType::UpsertRecord => [RecordAction::Create, RecordAction::Update],
            StepType::SearchRecords => [RecordAction::Read],
            default => [],
        };
    }

    private function object(string $name, string $path): ?ObjectDefinitionDto
    {
        if (!$this->metadata->hasObject($name)) {
            $this->error($path, new Message('workflow.definition.object_unknown', 'There is no object "%object%".', ['object' => $name]));

            return null;
        }

        return $this->metadata->getObject($name);
    }

    private function error(string $path, Message $message): void
    {
        $this->errors[$path][] = $message;
    }
}
