<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * Through what a record was written (docs/internal/audit-timeline-plan.md, decision 5).
 */
enum RecordActivityPath: string
{
    /** Someone signed in, through a page of the application. */
    case Form = 'form';
    case Import = 'import';
    /** A workflow's run: path_ref is the run's id. */
    case Workflow = 'workflow';
    /** A package's seeds or upgrades. */
    case Package = 'package';
    case Command = 'command';
    /** No one: a write of the application itself. */
    case System = 'system';
    /** A record changed by the delete of another (a relation's set_null, a link removed). */
    case Cascade = 'cascade';
    /** An API key's request (docs/api.md): path_ref is the key's id, path_label its name. */
    case Api = 'api';
    /** A personal token's request: the member is the actor; path_ref the token's id, path_label its name. */
    case ApiToken = 'api_token';
    /** An application a member allowed (OAuth 2): the member is the actor; path_ref the application's id, path_label its name. */
    case ApiApp = 'api_app';
    /**
     * An assistant through the MCP server (docs/mcp.md), with an API key, a personal token or an
     * application: the member is the actor for the last two; path_ref the key's, token's or
     * application's id, path_label its name.
     */
    case Mcp = 'mcp';
    /**
     * The assistant in the application (docs/assistant.md), for the signed-in member, who is the
     * actor: path_ref the conversation's id, path_label the assistant's name.
     */
    case Assistant = 'assistant';
}
