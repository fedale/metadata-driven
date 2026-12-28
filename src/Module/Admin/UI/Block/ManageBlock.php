<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Block;

use App\Module\Access\Contract\Permissions;
use App\Module\Admin\UI\Twig\TranslatableObjects;
use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\Icon;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Manage: the admin's sections, each for whoever holds its permission (docs/admin.md). A section of
 * several pages is a group of them. The one shown is found from the route: a page needs to name
 * nothing. A page none of the section's own is under its default one: a workflow's editor under
 * Add & List, an object's fields under List.
 */
final readonly class ManageBlock implements BlockProviderInterface
{
    /**
     * under: the prefixes of the routes of the section; those of none are the objects'. pages: by
     * label, the routes of each, the first the one it opens.
     */
    private const array SECTIONS = [
        'objects' => [
            'label' => 'admin.objects',
            'permission' => Permissions::ADMINISTER,
            'icon' => Icon::OBJECTS,
            'under' => [],
            'pages' => [
                'admin.object_groups.list' => ['admin_index'],
                'admin.object_groups.nav' => ['admin_object_group_index'],
            ],
            'default' => 'admin.object_groups.list',
        ],
        'forms' => [
            'label' => 'admin.forms',
            'permission' => Permissions::ADMINISTER,
            'icon' => Icon::FORMS,
            'under' => ['admin_form_'],
            'pages' => [
                'admin.forms' => ['admin_form_index'],
            ],
            'default' => 'admin.forms',
        ],
        'views' => [
            'label' => 'admin.views',
            'permission' => Permissions::ADMINISTER,
            'icon' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
            'under' => ['admin_view_'],
            'pages' => [
                'admin.views' => ['admin_view_index'],
            ],
            'default' => 'admin.views',
        ],
        'dashboards' => [
            'label' => 'admin.dashboards',
            'permission' => Permissions::ADMINISTER,
            'icon' => Icon::DASHBOARDS,
            'under' => ['admin_dashboard_'],
            'pages' => [
                'admin.dashboards' => ['admin_dashboard_index'],
            ],
            'default' => 'admin.dashboards',
        ],
        'translations' => [
            'label' => 'admin.translations',
            'permission' => Permissions::ADMINISTER,
            'icon' => '<path d="M4 5h8M8 3v2M6 5c0 4 2 7 6 9M10 5c0 4-3 8-6 9"/><path d="M13 21l4-9 4 9M14.5 18h5"/>',
            'under' => ['admin_translation_', 'admin_text_'],
            'pages' => [
                'admin.translations' => ['admin_translation_index'],
            ],
            'default' => 'admin.translations',
        ],
        'navigation' => [
            'label' => 'admin.navigation.title',
            'permission' => Permissions::ADMINISTER,
            'icon' => '<path d="M3 6h18M3 12h12M3 18h6"/>',
            'under' => ['admin_navigation_'],
            'pages' => [
                'admin.navigation.title' => ['admin_navigation_index'],
            ],
            'default' => 'admin.navigation.title',
        ],
        'blocks' => [
            'label' => 'admin.blocks.title',
            'permission' => Permissions::ADMINISTER,
            'icon' => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 9v12"/>',
            'under' => ['admin_block_'],
            'pages' => [
                'admin.blocks.list' => ['admin_block_index'],
                'admin.blocks.layout' => ['admin_block_layout'],
            ],
            'default' => 'admin.blocks.list',
        ],
        'packages' => [
            'label' => 'admin.packages',
            'permission' => Permissions::ADMINISTER,
            'icon' => '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8M12 13v8"/>',
            'under' => ['admin_package_'],
            'pages' => [
                'admin.package_admin.install' => ['admin_package_install', 'admin_package_uploaded'],
                'admin.package_admin.installed_page' => ['admin_package_index', 'admin_package_export', 'admin_package_uninstall'],
                'admin.package_admin.available' => ['admin_package_available', 'admin_package_details', 'admin_package_upgrade'],
                'admin.package_admin.indexes' => ['admin_package_indexes'],
            ],
            'default' => 'admin.package_admin.installed_page',
        ],
        'members' => [
            'label' => 'admin.members.title',
            'permission' => Permissions::MEMBERS,
            'icon' => '<circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M16 4a4 4 0 0 1 0 8M22 21a7 7 0 0 0-4-6.3"/>',
            'under' => ['admin_member_'],
            'pages' => [
                'admin.members.title' => ['admin_member_index'],
                'admin.members.invitations_page' => ['admin_member_invite', 'admin_member_add', 'admin_member_invitations'],
                'admin.members.create' => ['admin_member_create'],
            ],
            'default' => 'admin.members.title',
        ],
        'roles' => [
            'label' => 'admin.roles.nav',
            'permission' => Permissions::ROLES,
            'icon' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
            'under' => ['admin_role_'],
            'pages' => [
                'admin.roles.title' => ['admin_role_index', 'admin_role_edit'],
                'admin.add.role' => ['admin_role_new'],
                'admin.roles.permissions_page' => ['admin_role_permissions'],
            ],
            'default' => 'admin.roles.title',
        ],
        'workflows' => [
            'label' => 'admin.workflows',
            'permission' => Permissions::WORKFLOWS,
            'icon' => '<circle cx="6" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="M8.5 6H14a4 4 0 0 1 4 4v5.5"/>',
            'under' => ['admin_workflow_'],
            'pages' => [
                'admin.workflow.add_list' => ['admin_workflow_index', 'admin_workflow_new'],
                'admin.workflow.secrets' => ['admin_workflow_secret_index'],
            ],
            'default' => 'admin.workflow.add_list',
        ],
        'history' => [
            'label' => 'nav.history',
            'permission' => Permissions::HISTORY,
            'icon' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'under' => ['admin_history'],
            'pages' => [
                'nav.history' => ['admin_history'],
            ],
            'default' => 'nav.history',
        ],
        'api' => [
            'label' => 'nav.api_keys',
            'permission' => Permissions::API,
            'icon' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3M14 9l2 2"/>',
            'under' => ['admin_api_key_', 'admin_api_app_'],
            'pages' => [
                'admin.api_key.title' => ['admin_api_key_index'],
                'admin.api_app.title' => ['admin_api_app_index'],
            ],
            'default' => 'admin.api_key.title',
        ],
        'settings' => [
            'label' => 'nav.workspace_settings',
            'permission' => Permissions::SETTINGS,
            'icon' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
            'under' => ['admin_settings'],
            'pages' => [
                'preference.general' => ['admin_settings'],
                'branding.title' => ['admin_settings_branding'],
                'layout.title' => ['admin_settings_layout'],
                'record.grid_settings.title' => ['admin_settings_grids'],
                'assistant.admin.title' => ['admin_settings_assistant'],
            ],
            'default' => 'preference.general',
        ],
    ];

    public function __construct(
        private TranslatableObjects $objects,
        private TranslatorInterface $translator,
    ) {
    }

    public function info(): BlockInfo
    {
        return new BlockInfo('manage', $this->translator->trans('nav.admin'), folds: true, icon: '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>');
    }

    public function items(PageContext $page): array
    {
        $shown = self::sectionOf($page);
        $items = [];
        foreach (self::SECTIONS as $name => $section) {
            $pages = $section['pages'];
            $current = Current::when($name === $shown, false);
            if ('translations' === $name) {
                $children = $this->translations($page);
            } elseif (1 === \count($pages)) {
                $routes = array_first($pages);
                $items[] = new MenuItem($this->translator->trans($section['label']), $routes[0], icon: $section['icon'], current: Current::when($name === $shown, $page->is(...$routes)), visibleTo: [$section['permission']]);
                continue;
            } else {
                $children = $this->pages($pages, $name === $shown ? $section['default'] : null, $page);
            }
            $items[] = new MenuItem($this->translator->trans($section['label']), icon: $section['icon'], current: $current, visibleTo: [$section['permission']], children: $children);
        }

        return $items;
    }

    private static function sectionOf(PageContext $page): ?string
    {
        if (!$page->isUnder('admin_', 'portal_admin_')) {
            return null;
        }

        return array_find_key(self::SECTIONS, static fn (array $section): bool => $page->isUnder(...$section['under'])) ?? 'objects';
    }

    /**
     * @param array<string, non-empty-list<string>> $pages
     * @param string|null                           $default the page any other of the section's is under, null
     *                                                       when the section isn't the one shown
     *
     * @return list<MenuItem>
     */
    private function pages(array $pages, ?string $default, PageContext $page): array
    {
        $own = array_find_key($pages, static fn (array $routes): bool => $page->is(...$routes));
        $items = [];
        foreach ($pages as $label => $routes) {
            $items[] = new MenuItem($this->translator->trans($label), $routes[0], current: Current::when($label === ($own ?? $default), $label === $own));
        }

        return $items;
    }

    /**
     * Every label at once and the custom texts ({t:name}), then each object's texts (?object=<name>).
     *
     * @return list<MenuItem>
     */
    private function translations(PageContext $page): array
    {
        $labels = $page->isUnder('admin_translation_');
        $shown = $labels ? $page->query['object'] ?? null : null;
        $items = [
            new MenuItem($this->translator->trans('admin.translation.everything'), 'admin_translation_index', current: Current::when(false, $labels && null === $shown), special: true),
            new MenuItem($this->translator->trans('admin.translation.custom'), 'admin_text_index', current: Current::when(false, $page->is('admin_text_index')), special: true),
        ];
        foreach ($this->objects->all() as $name => $label) {
            $items[] = new MenuItem($label, 'admin_translation_index', ['object' => $name], icon: Icon::OBJECTS, current: Current::when(false, $name === $shown));
        }

        return $items;
    }
}
