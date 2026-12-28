<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Block;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Block\Contract\BlockTargetsInterface;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\TargetKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * For the menus of the workspace: the admin's pages one may want at hand, each for whoever holds its
 * permission.
 */
final readonly class AdminTargets implements BlockTargetsInterface
{
    /** By the name an item gives: the route, its label, its permission, the prefixes of the routes under it. */
    private const array PAGES = [
        'manage' => ['admin_home', 'nav.admin', Permissions::ADMINISTER, []],
        'translations' => ['admin_translation_index', 'admin.translations', Permissions::ADMINISTER, ['admin_translation_', 'admin_text_']],
        'packages' => ['admin_package_index', 'admin.packages', Permissions::ADMINISTER, ['admin_package_']],
        'members' => ['admin_member_index', 'admin.members.title', Permissions::MEMBERS, ['admin_member_']],
        'roles' => ['admin_role_index', 'admin.roles.nav', Permissions::ROLES, ['admin_role_']],
        'workflows' => ['admin_workflow_index', 'admin.workflows', Permissions::WORKFLOWS, ['admin_workflow_']],
        'history' => ['admin_history', 'nav.history', Permissions::HISTORY, []],
        'api' => ['admin_api_key_index', 'nav.api_keys', Permissions::API, ['admin_api_']],
        'settings' => ['admin_settings', 'nav.workspace_settings', Permissions::SETTINGS, ['admin_settings']],
    ];

    public function __construct(
        private AccessCheckerInterface $access,
        private TranslatorInterface $translator,
    ) {
    }

    public function names(TargetKind $kind): array
    {
        return TargetKind::Page === $kind ? array_map(fn (array $page): string => $this->translator->trans($page[1]), self::PAGES) : [];
    }

    public function links(TargetKind $kind, array $names, PageContext $page): array
    {
        $links = [];
        foreach (TargetKind::Page === $kind ? array_intersect_key(self::PAGES, array_flip($names)) : [] as $name => [$route, $label, $permission, $under]) {
            if ($this->access->holds($permission)) {
                $links[$name] = new MenuItem($this->translator->trans($label), $route, current: Current::when($page->isUnder(...$under), $page->is($route)));
            }
        }

        return $links;
    }
}
