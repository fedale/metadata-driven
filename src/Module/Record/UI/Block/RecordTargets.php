<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Block;

use App\Module\Block\Contract\BlockTargetsInterface;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\TargetKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Home\HomeLink;
use App\Module\Record\Application\Home\HomePage;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * For the menus of the workspace: the objects, the grid views and the forms, each for whom the home
 * page shows it to, and the Records pages.
 */
final readonly class RecordTargets implements BlockTargetsInterface
{
    private const array PAGES = [
        'records' => ['app_home', 'home.title'],
        'forms' => ['app_home_forms', 'home.forms'],
        'views' => ['app_home_views', 'home.views'],
    ];

    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private HomePage $home,
        private TranslatorInterface $translator,
    ) {
    }

    public function names(TargetKind $kind): array
    {
        $names = [];
        switch ($kind) {
            case TargetKind::Object:
                foreach ($this->metadata->allObjects() as $object) {
                    $names[$object->name] = $object->labelPlural;
                }
                break;
            case TargetKind::View:
                foreach ($this->metadata->allObjects() as $object) {
                    foreach ($object->views as $view) {
                        if (ViewKind::Grid === $view->kind) {
                            $names[$object->name.'.'.$view->name] = HomePage::viewLink($object, $view->name)->label;
                        }
                    }
                }
                break;
            case TargetKind::Form:
                foreach ($this->metadata->allForms() as $form) {
                    $names[$form->name] = $form->label;
                }
                break;
            case TargetKind::Page:
                return array_map(fn (array $page): string => $this->translator->trans($page[1]), self::PAGES);
            default:
        }

        return $names;
    }

    public function links(TargetKind $kind, array $names, PageContext $page): array
    {
        $links = [];
        foreach ($names as $name) {
            $link = match ($kind) {
                TargetKind::Object => $this->home->link(NavigationItemKind::Object, $name),
                TargetKind::View => $this->home->link(NavigationItemKind::View, $name),
                TargetKind::Form => $this->home->link(NavigationItemKind::Form, $name),
                default => null,
            };
            if (null !== $link) {
                $links[$name] = new MenuItem($link->label, $link->route, $link->parameters, current: self::current($link, $page));
            } elseif (TargetKind::Page === $kind && isset(self::PAGES[$name])) {
                [$route, $label] = self::PAGES[$name];
                $links[$name] = new MenuItem($this->translator->trans($label), $route, current: Current::when(false, $page->is($route)));
            }
        }

        return $links;
    }

    /** An object's records and imports are under it, but not its views, which have links of their own. */
    private static function current(HomeLink $link, PageContext $page): Current
    {
        if ($link->parameters !== array_intersect_key($page->parameters, $link->parameters)) {
            return Current::No;
        }

        return Current::when(match ($link->kind) {
            NavigationItemKind::Object => $page->isUnder('record_') && !$page->is('record_grid'),
            NavigationItemKind::Form => $page->isUnder('form_'),
            default => false,
        }, $page->is($link->route));
    }
}
