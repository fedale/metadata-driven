<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Shared\Mcp\McpPrompt;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * design_app: the questions to ask, and the order of the work, to build an application on the
 * platform with the person ("Create a CRM with metadata-driven", docs/internal/mcp-plan.md).
 */
#[AutoconfigureTag(McpPrompt::TAG)]
final readonly class DesignAppPrompt implements McpPrompt
{
    private const string STEPS = <<<'TEXT'
        Help me build an application in this metadata-driven workspace, as a package you draft, check and install with me.

        Work in this order:
        1. Read describe_platform: the package format, the field types and their settings, how views, forms, dashboards and workflows are written, the example package, and the names this workspace already uses (a package may not take them again).
        2. Ask me, a few questions at a time, and wait for my answers:
           - what the application manages: the kinds of records (companies, people, deals, tickets...) and what each one holds;
           - how they relate: which record belongs to which (a relation), which link to several (many-to-many), what happens to the others when one is deleted (cascade, restrict, or emptied);
           - what moves along a process: a status with its states and the transitions between them, and who may take each one;
           - which values come from a fixed list (a select), which must be unique, which are required;
           - who uses it: the roles, and what each may read, create, change and delete;
           - what should happen by itself (a check before a change, a reminder, a notification): a workflow, only if I need one;
           - which numbers they follow day by day (a dashboard: totals, a trend, a breakdown), only if they do;
           - what the home page should show, and which records to start with (reference lists, an example or two).
        3. Sum up the model in a few lines (objects, their main fields, relations, statuses, roles) and ask me to confirm or correct it.
        4. Write it with write_draft (package.yaml first, then a file per object, the seeds, the roles, the navigation, and the views, forms, dashboards and workflows we agreed on), then validate_draft and fix every problem it names until there is none.
        5. Run preview_draft and tell me what it would make; fix whatever the workspace refuses.
        6. Only once I say yes, install_draft. Then tell me where to find it, and that the roles are assigned to no one yet: an admin gives them to members, and that the workflows, if any, are drafts until an admin activates them.

        Prefer few, clear objects to many; names in English, lowercase with underscores; labels in my language. Don't install anything I have not agreed to.
        TEXT;

    public function name(): string
    {
        return 'design_app';
    }

    public function title(): string
    {
        return 'Design an application';
    }

    public function description(): string
    {
        return 'Build an application (a CRM, a help desk, an inventory...) in this workspace with the assistant: the questions it asks, then a draft package checked, previewed and installed once you agree.';
    }

    public function arguments(): array
    {
        return [['name' => 'about', 'description' => 'What the application is for, in a few words: "a CRM for a small agency".', 'required' => false]];
    }

    public function messages(array $arguments): array
    {
        $about = $arguments['about'] ?? null;

        return [['role' => 'user', 'text' => (null === $about ? '' : 'The application: '.$about."\n\n").self::STEPS]];
    }
}
