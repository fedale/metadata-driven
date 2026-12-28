<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

use App\Module\Block\Contract\Dto\PageContext;

/**
 * A set of pages that may have layouts of its own. A region an area has no layout for takes that of
 * every page.
 */
enum Area: string
{
    case Every = 'every';
    case Records = 'records';
    case Dashboards = 'dashboards';
    case Admin = 'admin';
    case Account = 'account';

    public static function of(PageContext $page): self
    {
        return match (true) {
            $page->isUnder('admin_', 'portal_admin_') => self::Admin,
            $page->isUnder('dashboard_') => self::Dashboards,
            $page->isUnder('app_account') => self::Account,
            $page->isUnder('app_home', 'record_', 'form_', 'workflow_run_') => self::Records,
            default => self::Every,
        };
    }
}
