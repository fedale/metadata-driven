<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;

/**
 * Port implemented by a module that adds items at the end of another's menu, which knows nothing
 * of it: the dashboards, in the Records module's.
 *
 * Implementations are tagged "app.menu_extension" automatically (config/services.yaml).
 */
interface MenuExtensionInterface
{
    /** The name of the block extended. */
    public function extends(): string;

    /**
     * @return list<MenuItem> as BlockProviderInterface::items()
     */
    public function items(PageContext $page): array;
}
