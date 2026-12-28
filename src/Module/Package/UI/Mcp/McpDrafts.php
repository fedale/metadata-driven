<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Domain\Draft\PackageDraft;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;

/**
 * What the draft tools of the MCP server share: who owns the drafts (the member, or the API
 * key), who may use them (whoever administers the model, admin.metadata, as the packages page
 * asks; and to change the model, a caller allowed to: McpCaller::$changesModel), a draft found,
 * an install's report and refusals in words.
 */
final readonly class McpDrafts
{
    public function __construct(
        private PackageDrafts $drafts,
        private AccessCheckerInterface $access,
        private McpCallers $callers,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * The caller's key to their drafts, once checked: they administer the model, and, $changes,
     * they may change it.
     *
     * @throws McpToolFailed
     */
    public function owner(bool $changes): string
    {
        $caller = $this->callers->current();
        if (null === $caller) {
            throw new McpToolFailed('An API key, a personal token, an application or the assistant of the application works on drafts.');
        }
        if (!$this->access->canAdminister()) {
            throw new McpToolFailed('Building the model needs the permission to administer it (admin.metadata), which you do not hold.');
        }
        if ($changes && !$caller->changesModel) {
            throw new McpToolFailed('This connection may not change the model: its token reads only, or its application was not allowed model:write. Connect again allowing it.');
        }

        // A member's drafts are theirs whatever connects them; a key's are the key's.
        return $caller->owner;
    }

    /**
     * @throws McpToolFailed
     */
    public function draft(string $owner, mixed $name): PackageDraft
    {
        $name = \is_string($name) ? $name : '';

        return $this->drafts->find($owner, $name) ?? throw new McpToolFailed(\sprintf('You have no draft "%s": list_drafts gives yours, write_draft makes one.', $name));
    }

    /**
     * @return array<string, mixed>
     */
    public static function report(InstallReport $report): array
    {
        return [
            'package' => $report->name.' '.$report->version,
            'objects' => $report->objects,
            'fields' => $report->fields,
            'views' => $report->views,
            'forms' => $report->forms,
            'translations' => $report->translations,
            'records' => $report->records,
            'samples' => ['records' => $report->samples, 'loaded' => $report->samplesLoaded, 'problems' => array_map(strval(...), $report->samplesRefused)],
            'workflows' => $report->workflows,
            'roles' => $report->roles,
            'sections' => $report->sections,
            'dashboards' => $report->dashboards,
            'blocks' => $report->blocks,
            'skippedLanguages' => $report->skippedLocales,
        ];
    }

    /**
     * @param list<string|Message> $reasons
     *
     * @return list<string>
     */
    public function reasons(array $reasons): array
    {
        return array_map(fn (string|Message $reason): string => $reason instanceof Message ? $this->messages->trans($reason) : $reason, $reasons);
    }
}
