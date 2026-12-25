<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Shared\Mcp\McpToolFailed;

/**
 * The navigation as the MCP tools name it: a section by its name, an item by what it opens,
 * "object:<object>", "form:<form>", "view:<object>/<grid view>" or "dashboard:<dashboard>", never by
 * the ids the navigation keeps.
 */
final readonly class McpNavigation
{
    public function __construct(
        private WorkspaceNavigationInterface $navigation,
        private MetadataRegistryInterface $metadata,
        private WorkspaceDashboardsInterface $dashboards,
    ) {
    }

    /**
     * @return array{sections: list<array{name: string, label: string, items: list<string>}>, hidden: list<string>, elsewhere: list<string>}
     */
    public function describe(): array
    {
        $names = $this->targets();
        $sections = [];
        $placed = [];
        foreach ($this->navigation->sections() as $section) {
            $items = [];
            foreach ($section->items as $item) {
                $placed[$item->targetId] = true;
                $items[] = $names[$item->targetId] ?? $item->kind->value.':?';
            }
            $sections[] = ['name' => $section->name, 'label' => $section->label, 'items' => $items];
        }
        $hidden = array_flip($this->navigation->hiddenObjects());
        $hiddenNames = [];
        $elsewhere = [];
        foreach ($this->metadata->allObjects() as $object) {
            if (isset($hidden[$object->id])) {
                $hiddenNames[] = $object->name;
            } elseif (!isset($placed[$object->id])) {
                $elsewhere[] = $object->name;
            }
        }

        return ['sections' => $sections, 'hidden' => $hiddenNames, 'elsewhere' => $elsewhere];
    }

    /**
     * @throws McpToolFailed
     */
    public function section(string $name): NavigationSectionDto
    {
        foreach ($this->navigation->sections() as $section) {
            if ($section->name === $name) {
                return $section;
            }
        }

        throw new McpToolFailed(\sprintf('No section "%s": get_navigation lists them.', $name));
    }

    /**
     * What an item opens, from its name.
     *
     * @return array{NavigationItemKind, string} its kind and the id of what it opens
     *
     * @throws McpToolFailed
     */
    public function target(string $target): array
    {
        [$kind, $name] = array_pad(explode(':', $target, 2), 2, '');
        $id = match (NavigationItemKind::tryFrom($kind)) {
            NavigationItemKind::Object => $this->metadata->hasObject($name) ? $this->metadata->getObject($name)->id : null,
            NavigationItemKind::Form => $this->metadata->hasForm($name) ? $this->metadata->getForm($name)->id : null,
            NavigationItemKind::View => $this->view($name),
            NavigationItemKind::Dashboard => array_find($this->dashboards->all(), static fn (DashboardSource $dashboard): bool => $name === $dashboard->name)?->id,
            null => null,
        };
        if (null === $id) {
            throw new McpToolFailed(\sprintf('Nothing "%s" to open: name an object:<object>, a form:<form>, a view:<object>/<grid view> or a dashboard:<dashboard> of the workspace.', $target));
        }

        return [NavigationItemKind::from($kind), $id];
    }

    /**
     * The item opening the target, in whatever section.
     *
     * @throws McpToolFailed
     */
    public function item(string $target): NavigationItemDto
    {
        [, $id] = $this->target($target);
        foreach ($this->navigation->sections() as $section) {
            foreach ($section->items as $item) {
                if ($item->targetId === $id) {
                    return $item;
                }
            }
        }

        throw new McpToolFailed(\sprintf('"%s" is in no section.', $target));
    }

    private function view(string $name): ?string
    {
        [$object, $view] = array_pad(explode('/', $name, 2), 2, '');

        return $this->metadata->hasObject($object) ? $this->metadata->getObject($object)->view(ViewKind::Grid, $view)?->id : null;
    }

    /**
     * Every target's name, by id.
     *
     * @return array<string, string>
     */
    private function targets(): array
    {
        $names = [];
        foreach ($this->metadata->allObjects() as $object) {
            $names[$object->id] = 'object:'.$object->name;
            foreach ($object->views as $view) {
                if (ViewKind::Grid === $view->kind) {
                    $names[$view->id] = 'view:'.$object->name.'/'.$view->name;
                }
            }
        }
        foreach ($this->metadata->allForms() as $form) {
            $names[$form->id] = 'form:'.$form->name;
        }
        foreach ($this->dashboards->all() as $dashboard) {
            $names[$dashboard->id] = 'dashboard:'.$dashboard->name;
        }

        return $names;
    }
}
