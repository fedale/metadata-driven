<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * Names of the RBAC items the application checks.
 */
final class Permissions
{
    /** The admin UI: objects, fields, search, tables. */
    public const string ADMINISTER = 'admin.metadata';

    /** The members of the workspace: who may sign in, with which roles (/admin/members). */
    public const string MEMBERS = 'admin.members';

    /** The roles of the workspace: which permissions each gives (/admin/roles). */
    public const string ROLES = 'admin.roles';

    /** The workflows of the workspace, their versions and their runs (/admin/workflows). */
    public const string WORKFLOWS = 'admin.workflows';

    /** The settings of the workspace: its theme and its language (/admin/settings). */
    public const string SETTINGS = 'admin.settings';

    /** The activity of the workspace's records, every object's (/admin/history). */
    public const string HISTORY = 'admin.history';

    /** The workspace's API keys, each acting as a role (/admin/api-keys). */
    public const string API = 'admin.api';

    /** The portal (docs/portal.md): which objects' records sign in to it, and their access. */
    public const string PORTAL = 'admin.portal';

    /** A member's own personal API tokens, acting as them (/account/api-tokens). */
    public const string API_TOKENS = 'api.tokens';

    /** Talking to the assistant in the application, as oneself (docs/assistant.md). */
    public const string ASSISTANT = 'assistant.use';

    /** Making dashboards of one's own, seen by nobody else (docs/dashboards.md). */
    public const string PERSONAL_DASHBOARDS = 'dashboards.personal';

    /** Writing to the other members who hold it, and reading them (docs/messages.md). */
    public const string MESSAGES = 'messages.use';

    /** Short-circuits every check (fedale_rbac.super_admin_role). */
    public const string SUPER_ADMIN_ROLE = 'ROLE_SUPER_ADMIN';

    public static function record(string $objectName, RecordAction $action): string
    {
        return \sprintf('record.%s.%s', $objectName, $action->value);
    }

    /**
     * The object and the action of a record permission, null for any other permission or a role.
     *
     * @return array{string, RecordAction}|null
     */
    public static function recordOf(string $permission): ?array
    {
        if (1 !== preg_match('/^record\.([a-z][a-z0-9_]*)\.([a-z]+)$/', $permission, $match)) {
            return null;
        }
        $action = RecordAction::tryFrom($match[2]);

        return null === $action ? null : [$match[1], $action];
    }

    /**
     * Reading or writing a restricted field, on top of its object's record permissions: made
     * when the field is restricted, removed when its restriction is lifted.
     */
    public static function field(string $objectName, string $fieldName, FieldAction $action): string
    {
        return \sprintf('field.%s.%s.%s', $objectName, $fieldName, $action->value);
    }

    /**
     * The object, the field and the action of a field permission (field.<object>.<field>.<action>),
     * null for the others.
     *
     * @return array{string, string, FieldAction}|null
     */
    public static function fieldOf(string $permission): ?array
    {
        return 1 === preg_match('/^field\.([a-z][a-z0-9_]*)\.([a-z][a-z0-9_]*)\.(read|write)$/', $permission, $match)
            ? [$match[1], $match[2], FieldAction::from($match[3])]
            : null;
    }

    /**
     * Running a manual workflow: created when a manual version of it is activated.
     */
    public static function workflowRun(string $workflowId): string
    {
        return \sprintf('workflow.%s.run', $workflowId);
    }

    /**
     * The workflow id of a workflow permission (workflow.<id>.run), null for the others.
     */
    public static function workflowOf(string $permission): ?string
    {
        return 1 === preg_match('/^workflow\.([0-9a-f-]{36})\.run$/', $permission, $match) ? $match[1] : null;
    }
}
