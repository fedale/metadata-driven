<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * change_navigation: one change of the navigation, as the admin's navigation page makes them.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ChangeNavigationTool implements McpTool
{
    private const array ACTIONS = ['add_section', 'relabel_section', 'move_section', 'delete_section', 'add_item', 'move_item', 'remove_item', 'hide_object', 'show_object'];

    public function __construct(
        private McpModel $mcp,
        private McpNavigation $names,
        private WorkspaceNavigationInterface $navigation,
    ) {
    }

    public function name(): string
    {
        return 'change_navigation';
    }

    public function title(): string
    {
        return 'Change the navigation';
    }

    public function description(): string
    {
        return 'Makes one change of the navigation of the workspace, the sections of its home page. add_section (name, label), relabel_section (section, label), move_section (section, position), delete_section (section: its items go, what they open stays); add_item (section, target, put last), move_item (target, section, position), remove_item (target); hide_object and show_object (target, an object in no section: hidden, it is opened only through others). A target is what an item opens: object:<object>, form:<form>, view:<object>/<grid view> or dashboard:<dashboard>. Positions count from 0. get_navigation gives the result.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'section' => ['type' => 'string', 'description' => 'A section\'s name.', 'maxLength' => 63],
                'name' => ['type' => 'string', 'description' => 'A new section\'s name, snake_case.', 'maxLength' => 63],
                'label' => ['type' => 'string', 'maxLength' => 255],
                'target' => ['type' => 'string', 'description' => 'object:<object>, form:<form>, view:<object>/<grid view> or dashboard:<dashboard>.', 'maxLength' => 200],
                'position' => ['type' => 'integer', 'minimum' => 0],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // A section deleted is gone, its items with it.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $text = static fn (string $argument): string => isset($arguments[$argument]) ? McpModel::text($arguments[$argument]) : throw new McpToolFailed(\sprintf('This action needs %s.', $argument));
        $section = fn (): string => $this->names->section($text('section'))->id;
        $position = static fn (): int => \is_int($arguments['position'] ?? null) ? $arguments['position'] : throw new McpToolFailed('This action needs position.');
        $object = function () use ($text): string {
            [$kind, $id] = $this->names->target($text('target'));

            return NavigationItemKind::Object === $kind ? $id : throw new McpToolFailed('Only an object is hidden or shown: target object:<object>.');
        };
        $this->mcp->change(fn () => match ($arguments['action'] ?? null) {
            'add_section' => $this->navigation->createSection($text('name'), $text('label')),
            'relabel_section' => $this->navigation->relabelSection($section(), $text('label')),
            'move_section' => $this->navigation->moveSection($section(), $position()),
            'delete_section' => $this->navigation->deleteSection($section()),
            'add_item' => $this->navigation->addItem($section(), ...$this->names->target($text('target'))),
            'move_item' => $this->navigation->moveItem($this->names->item($text('target'))->id, $section(), $position()),
            'remove_item' => $this->navigation->removeItem($this->names->item($text('target'))->id),
            'hide_object' => $this->navigation->hideObject($object(), true),
            'show_object' => $this->navigation->hideObject($object(), false),
            default => throw new McpToolFailed('Unknown action.'),
        });

        return $this->names->describe();
    }
}
