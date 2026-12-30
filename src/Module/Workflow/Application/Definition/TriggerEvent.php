<?php

declare(strict_types=1);

namespace App\Module\Workflow\Application\Definition;

use App\Module\Record\Contract\Event\RecordWriteAction;

/**
 * What starts a workflow: something happening to a record, someone, or the platform (the system
 * admin's workflows).
 */
enum TriggerEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case CreatedOrUpdated = 'created_or_updated';
    case Deleted = 'deleted';
    /** Run by someone, from a record's page or a command: no write starts it. */
    case Manual = 'manual';
    /** A Status field's transition taken: the update it makes. */
    case Transitioned = 'transitioned';
    /** A cron expression's time come (UTC): no record, no one behind it. */
    case Schedule = 'schedule';
    /** A request to its address (/hooks/<id>/<token>), from outside: no record, no one behind it. */
    case Webhook = 'webhook';
    /** A run_workflow step of another workflow: run inside its run, with the input it gives. */
    case Called = 'called';
    /** The platform's: a workspace created (the console, workspace:create). */
    case WorkspaceCreated = 'workspace_created';
    /** The platform's: a member added to a workspace. */
    case MemberAdded = 'member_added';
    /** The platform's: an account created, in no workspace (it may have joined some, or none). */
    case UserCreated = 'user_created';

    /**
     * An event of the platform: the system admin's workflows run on it, in no workspace's list.
     */
    public function isPlatform(): bool
    {
        return \in_array($this, [self::WorkspaceCreated, self::MemberAdded, self::UserCreated], true);
    }

    /**
     * A platform event of no workspace: its workflows enter none, so they take only the steps
     * that need none (StepType::forAccount()).
     */
    public function isOutsideWorkspaces(): bool
    {
        return self::UserCreated === $this;
    }

    public function matches(RecordWriteAction $action): bool
    {
        return match ($this) {
            self::Created => RecordWriteAction::Create === $action,
            self::Updated => RecordWriteAction::Update === $action,
            self::CreatedOrUpdated => \in_array($action, [RecordWriteAction::Create, RecordWriteAction::Update], true),
            self::Deleted => RecordWriteAction::Delete === $action,
            self::Manual, self::WorkspaceCreated, self::MemberAdded, self::UserCreated, self::Schedule, self::Webhook, self::Called => false,
            // Its transition says (Trigger::fires()).
            self::Transitioned => RecordWriteAction::Update === $action,
        };
    }
}
