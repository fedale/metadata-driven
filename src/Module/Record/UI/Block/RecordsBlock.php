<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Block;

use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\Icon;
use App\Module\Record\Application\Home\HomePage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The menu of the Records pages: the objects (/), the forms (/forms) and the views (/views), each
 * with how many it lists. A record's pages are under the objects, a grid view's under the views, a
 * form's under the forms.
 */
final readonly class RecordsBlock implements BlockProviderInterface
{
    public const string NAME = 'records';

    public function __construct(
        private HomePage $home,
        private TranslatorInterface $translator,
    ) {
    }

    public function info(): BlockInfo
    {
        return new BlockInfo(self::NAME, $this->translator->trans('nav.records'));
    }

    public function items(PageContext $page): array
    {
        $counts = $this->home->linkCounts();

        return [
            $this->item('app_home', 'home.title', $counts['objects'], Icon::OBJECTS, $page, $page->isUnder('record_') && !$page->is('record_grid')),
            $this->item('app_home_forms', 'home.forms', $counts['forms'], Icon::FORMS, $page, $page->isUnder('form_')),
            $this->item('app_home_views', 'home.views', $counts['views'], '<path d="M3 4h18l-7 8.5V19l-4 2v-8.5z"/>', $page, $page->is('record_grid')),
        ];
    }

    private function item(string $route, string $label, int $count, string $icon, PageContext $page, bool $under): MenuItem
    {
        return new MenuItem($this->translator->trans($label), $route, icon: $icon, count: $count, current: Current::when($under, $page->is($route)));
    }
}
