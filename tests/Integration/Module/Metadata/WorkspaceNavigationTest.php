<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Metadata;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Metadata\Infrastructure\Translation\LocalizedNavigation;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The workspace's navigation (phase 2 of docs/internal/app-package-plan.md): sections in their
 * order, the items they hold by id, the hidden objects, and the rules between them.
 */
final class WorkspaceNavigationTest extends KernelTestCase
{
    private string $product;

    private string $category;

    protected function setUp(): void
    {
        $manager = $this->manager();
        $this->product = $manager->createObject('product', 'Product', 'Products');
        $this->category = $manager->createObject('category', 'Category', 'Categories');
    }

    public function testKeepsTheSectionsInTheirOrder(): void
    {
        $navigation = $this->navigation();
        $shop = $navigation->createSection('shop', 'Shop');
        $office = $navigation->createSection('office', 'Office');
        $navigation->createSection('reports', 'Reports');

        $navigation->moveSection($office, 0);
        $navigation->relabelSection($shop, '  Store ');

        self::assertSame([['office', 'Office'], ['shop', 'Store'], ['reports', 'Reports']], self::names($navigation->sections()));
        $navigation->moveSection($office, 99);
        $navigation->deleteSection($shop);
        self::assertSame([['reports', 'Reports'], ['office', 'Office']], self::names($navigation->sections()));
    }

    public function testRefusesAMalformedOrTakenNameAndAnEmptyLabel(): void
    {
        $this->navigation()->createSection('shop', 'Shop');

        self::assertSame(['name' => ['Lowercase letters and digits, words joined by underscores, 50 characters at most.'], 'label' => ['A label of 1 to 100 characters.']], $this->inputErrors(fn () => $this->navigation()->createSection('Shop items', ' ')));
        self::assertSame(['name' => ['Another section has this name.']], $this->inputErrors(fn () => $this->navigation()->createSection('shop', 'Shop')));
    }

    public function testHoldsObjectsGridViewsAndFormsById(): void
    {
        $manager = $this->manager();
        $manager->createField('product', 'sku', 'text', 'SKU');
        $grid = $manager->saveView('product', ViewKind::Grid, 'stock', "columns: [sku]\n");
        $navigation = $this->navigation();
        $shop = $navigation->createSection('shop', 'Shop');

        $view = $navigation->addItem($shop, NavigationItemKind::View, $grid);
        $object = $navigation->addItem($shop, NavigationItemKind::Object, $this->category);
        $manager->renameObject('category', 'family');

        self::assertEquals([new NavigationItemDto($view, NavigationItemKind::View, $grid), new NavigationItemDto($object, NavigationItemKind::Object, $this->category)], $navigation->sections()[0]->items);
        self::assertSame('"family" is in section "shop" already.', $this->refusal(fn () => $navigation->addItem($shop, NavigationItemKind::Object, $this->category)), 'Renamed, still the same object.');
        $form = $manager->saveView('product', ViewKind::Form, 'card', '<p>{sku}</p>');
        self::assertSame('"product/card" is a form view: a section lists records, through a grid view.', $this->refusal(fn () => $navigation->addItem($shop, NavigationItemKind::View, $form)));
        self::assertSame('There is no form "'.$this->product.'".', $this->refusal(fn () => $navigation->addItem($shop, NavigationItemKind::Form, $this->product)));

        // A view deleted takes its item with it.
        $manager->deleteView('product', ViewKind::Grid, 'stock');
        self::assertSame([$object], array_map(static fn (NavigationItemDto $item): string => $item->id, $navigation->sections()[0]->items));
    }

    public function testMovesAndRemovesItemsWithoutGaps(): void
    {
        $navigation = $this->navigation();
        $shop = $navigation->createSection('shop', 'Shop');
        $office = $navigation->createSection('office', 'Office');
        $product = $navigation->addItem($shop, NavigationItemKind::Object, $this->product);
        $category = $navigation->addItem($shop, NavigationItemKind::Object, $this->category);

        $navigation->moveItem($category, $shop, 0);
        self::assertSame([[$category, $product], []], self::items($navigation->sections()));
        $navigation->moveItem($category, $office, 5);
        self::assertSame([[$product], [$category]], self::items($navigation->sections()));
        $navigation->removeItem($product);
        $back = $navigation->addItem($shop, NavigationItemKind::Object, $this->product);
        self::assertSame([[$back], [$category]], self::items($navigation->sections()));
    }

    public function testAHiddenObjectIsInNoSection(): void
    {
        $navigation = $this->navigation();
        $shop = $navigation->createSection('shop', 'Shop');
        $navigation->addItem($shop, NavigationItemKind::Object, $this->product);

        $navigation->hideObject($this->category, true);
        self::assertSame([$this->category], $navigation->hiddenObjects());
        self::assertSame('Object "category" is hidden from the navigation: show it first.', $this->refusal(fn () => $navigation->addItem($shop, NavigationItemKind::Object, $this->category)));
        self::assertSame('Object "product" is in section "shop": take it out first.', $this->refusal(fn () => $navigation->hideObject($this->product, true)));
        $navigation->hideObject($this->category, false);
        self::assertSame([], $navigation->hiddenObjects());
    }

    public function testASectionsLabelIsTranslatedLikeTheOthers(): void
    {
        $navigation = $this->navigation();
        $shop = $navigation->createSection('shop', 'Shop');
        $translations = self::getContainer()->get(MetadataTranslationsInterface::class);
        $locale = array_values(array_diff($translations->locales(), [$translations->defaultLocale()]))[0] ?? self::markTestSkipped('One language only.');

        $this->manager()->translate($locale, 'navigation.shop', 'Negozio');
        $keys = array_map(static fn ($entry): string => $entry->key, $translations->entries($locale));
        self::assertContains('navigation.shop', $keys);
        $localized = self::getContainer()->get(LocalizedNavigation::class);
        $localized->setLocale($locale);
        self::assertSame('Negozio', $localized->sections()[0]->label);
        self::assertSame('Shop', $navigation->sections()[0]->label);

        // Gone with its section: a new one of that name starts untranslated.
        $navigation->deleteSection($shop);
        $navigation->createSection('shop', 'Shop');
        self::assertSame('Shop', $localized->sections()[0]->label);
    }

    private function navigation(): WorkspaceNavigationInterface
    {
        return self::getContainer()->get(WorkspaceNavigationInterface::class);
    }

    private function manager(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }

    /**
     * @param \Closure(): mixed $change
     */
    private function refusal(\Closure $change): string
    {
        try {
            $change();
        } catch (MetadataException $e) {
            return self::getContainer()->get(MessageTranslator::class)->trans($e->text(), 'en');
        }

        return '';
    }

    /**
     * @param \Closure(): mixed $change
     *
     * @return array<string, list<string>>
     */
    private function inputErrors(\Closure $change): array
    {
        try {
            $change();
        } catch (MetadataInputInvalid $e) {
            $translator = self::getContainer()->get(MessageTranslator::class);

            return array_map(static fn (array $messages): array => array_map(static fn ($message): string => \is_string($message) ? $message : $translator->trans($message, 'en'), $messages), $e->errors);
        }

        return [];
    }

    /**
     * @param list<NavigationSectionDto> $sections
     *
     * @return list<array{string, string}>
     */
    private static function names(array $sections): array
    {
        return array_map(static fn (NavigationSectionDto $section): array => [$section->name, $section->label], $sections);
    }

    /**
     * @param list<NavigationSectionDto> $sections
     *
     * @return list<list<string>>
     */
    private static function items(array $sections): array
    {
        return array_map(static fn (NavigationSectionDto $section): array => array_map(static fn (NavigationItemDto $item): string => $item->id, $section->items), $sections);
    }
}
