<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Block;

use App\Module\Block\Application\Layouts;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LayoutsTest extends TestCase
{
    private Layouts $layouts;

    protected function setUp(): void
    {
        $this->layouts = new Layouts(new ChosenLayouts());
    }

    public function testAnAreaTakesTheLayoutOfEveryPageUntilItHasItsOwn(): void
    {
        $this->layouts->place(Region::Footer, Area::Every, 'one');
        self::assertSame(['one'], $this->layouts->of(Region::Footer, Area::Admin));

        // Its first change starts from what it showed.
        $this->layouts->place(Region::Footer, Area::Admin, 'four');
        self::assertSame(['one', 'four'], $this->layouts->of(Region::Footer, Area::Admin));
        self::assertSame(['one'], $this->layouts->of(Region::Footer, Area::Records));

        $this->layouts->forget(Region::Footer, Area::Admin);
        self::assertSame(['one'], $this->layouts->of(Region::Footer, Area::Admin));
    }

    public function testMovesPlacesAndRemoves(): void
    {
        $this->layouts->move(Region::Sidebar, Area::Every, 'manage', -1);
        self::assertSame(['page', 'manage', 'records'], $this->layouts->of(Region::Sidebar, Area::Every));
        // Past the end, or one that isn't there: nothing.
        $this->layouts->move(Region::Sidebar, Area::Every, 'records', 1);
        $this->layouts->move(Region::Sidebar, Area::Every, 'nothing', 1);
        // Placed once in a region.
        $this->layouts->place(Region::Sidebar, Area::Every, 'manage');
        self::assertSame(['page', 'manage', 'records'], $this->layouts->of(Region::Sidebar, Area::Every));

        $this->layouts->remove(Region::Sidebar, Area::Every, 'manage');
        self::assertSame(['page', 'records'], $this->layouts->of(Region::Sidebar, Area::Every));
        $this->layouts->forgetAll();
        self::assertSame(['page', 'records', 'manage'], $this->layouts->of(Region::Sidebar, Area::Every));
    }

    public function testWhatThePageAddsStaysInTheSidebarAndNowhereElse(): void
    {
        $this->layouts->remove(Region::Sidebar, Area::Every, 'page');
        self::assertContains('page', $this->layouts->of(Region::Sidebar, Area::Every));
        $this->layouts->place(Region::Header, Area::Every, 'page');
        self::assertSame(['shortcuts'], $this->layouts->of(Region::Header, Area::Every));
    }

    public function testARegionMayBeEmptied(): void
    {
        $this->layouts->remove(Region::Header, Area::Every, 'shortcuts');
        self::assertSame([], $this->layouts->of(Region::Header, Area::Every));
    }

    #[TestWith(['app_home_forms', Area::Records])]
    #[TestWith(['record_edit', Area::Records])]
    #[TestWith(['form_new', Area::Records])]
    #[TestWith(['dashboard_show', Area::Dashboards])]
    #[TestWith(['admin_dashboard_index', Area::Admin])]
    #[TestWith(['portal_admin_object', Area::Admin])]
    #[TestWith(['app_account_security', Area::Account])]
    #[TestWith(['notification_index', Area::Every])]
    public function testThePagesOfAnArea(string $route, Area $area): void
    {
        self::assertSame($area, Area::of(new PageContext($route)));
    }
}
