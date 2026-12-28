<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Block;

use App\Module\Access\Contract\Permissions;
use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The links of the top bar, as it comes: Manage (the admin), Records, Members, Workflows, Settings.
 * Roles, History and API are in Manage (docs/admin.md).
 */
final readonly class ShortcutsBlock implements BlockProviderInterface
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function info(): BlockInfo
    {
        return new BlockInfo('shortcuts', $this->translator->trans('nav.shortcuts'));
    }

    public function items(PageContext $page): array
    {
        return [
            new MenuItem($this->translator->trans('nav.admin'), 'admin_home', visibleTo: [Permissions::ADMINISTER]),
            new MenuItem($this->translator->trans('nav.records'), 'app_home'),
            new MenuItem($this->translator->trans('nav.members'), 'admin_member_index', visibleTo: [Permissions::MEMBERS]),
            new MenuItem($this->translator->trans('nav.workflows'), 'admin_workflow_index', visibleTo: [Permissions::WORKFLOWS]),
            new MenuItem($this->translator->trans('nav.workspace_settings'), 'admin_settings', visibleTo: [Permissions::SETTINGS]),
        ];
    }
}
