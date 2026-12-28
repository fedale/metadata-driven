<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Home;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Record\Contract\RecordCounterInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The Records pages: the workspace's sections in their order, then what is in none, each link
 * shown only to whom may open it (an object's records to read, a form's objects to create).
 * Split in three, as the sidebar of the pages is: the objects, the forms and the grid views, each
 * a section's links of that kind (its dashboards are on their own page, the Dashboard module's).
 * A section with nothing of a kind to show the user is left out of that page; what no section
 * lists comes last, but a hidden object and its views. An archived object is nowhere.
 */
final readonly class HomePage
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        #[Target('localizedNavigation')]
        private WorkspaceNavigationInterface $navigation,
        private AccessCheckerInterface $access,
        private RecordCounterInterface $records,
    ) {
    }

    /**
     * @return array{objects: list<HomeSection>, forms: list<HomeSection>, views: list<HomeSection>} each page's sections,
     *                                                                                               the last one unlabelled
     *                                                                                               with what is in none
     */
    public function build(): array
    {
        return $this->pages(countRecords: true);
    }

    /**
     * The link to one of them by its name ("<object>.<view>" for a view), in a section or not, hidden
     * or not; null when there is none, or none for the user.
     */
    public function link(NavigationItemKind $kind, string $name): ?HomeLink
    {
        if (NavigationItemKind::Form === $kind) {
            return $this->metadata->hasForm($name) && $this->mayFill($form = $this->metadata->getForm($name)) ? self::formLink($form) : null;
        }
        [$objectName, $view] = NavigationItemKind::View === $kind ? [...explode('.', $name, 2), ''] : [$name, ''];
        if (NavigationItemKind::Dashboard === $kind || !$this->metadata->hasObject($objectName) || !$this->access->canRecords($objectName, RecordAction::Read)) {
            return null;
        }
        $object = $this->metadata->getObject($objectName);
        if (NavigationItemKind::Object === $kind) {
            return $this->objectLink($object, false);
        }

        return array_any($object->views, static fn (ViewDefinitionDto $candidate): bool => ViewKind::Grid === $candidate->kind && $view === $candidate->name) ? self::viewLink($object, $view) : null;
    }

    /**
     * How many links each page holds, for the sidebar of the pages that don't show them: without
     * counting the records of every object.
     *
     * @return array{objects: int, forms: int, views: int}
     */
    public function linkCounts(): array
    {
        return array_map(self::countLinks(...), $this->pages(countRecords: false));
    }

    /**
     * @param list<HomeSection> $sections
     */
    public static function countLinks(array $sections): int
    {
        return array_sum(array_map(static fn (HomeSection $section): int => \count($section->links), $sections));
    }

    /**
     * @return array{objects: list<HomeSection>, forms: list<HomeSection>, views: list<HomeSection>}
     */
    private function pages(bool $countRecords): array
    {
        $objects = [];
        $views = [];
        foreach ($this->metadata->allObjects() as $object) {
            if (!$this->access->canRecords($object->name, RecordAction::Read)) {
                continue;
            }
            $objects[$object->id] = $object;
            foreach ($object->views as $view) {
                if (ViewKind::Grid === $view->kind) {
                    $views[$view->id] = [$object, $view->name];
                }
            }
        }
        $forms = [];
        foreach ($this->metadata->allForms() as $form) {
            if ($this->mayFill($form)) {
                $forms[$form->id] = $form;
            }
        }

        $placed = [];
        $placedForms = [];
        $placedViews = [];
        $objectSections = [];
        $formSections = [];
        $viewSections = [];
        foreach ($this->navigation->sections() as $section) {
            $links = [];
            foreach ($section->items as $item) {
                if (NavigationItemKind::Dashboard === $item->kind) {
                    continue;
                }
                $link = match ($item->kind) {
                    NavigationItemKind::Object => isset($objects[$item->targetId]) ? $this->objectLink($objects[$item->targetId], $countRecords) : null,
                    NavigationItemKind::Form => isset($forms[$item->targetId]) ? self::formLink($forms[$item->targetId]) : null,
                    NavigationItemKind::View => isset($views[$item->targetId]) ? self::viewLink(...$views[$item->targetId]) : null,
                };
                if (NavigationItemKind::Form === $item->kind) {
                    $placedForms[$item->targetId] = true;
                } elseif (NavigationItemKind::Object === $item->kind) {
                    $placed[$item->targetId] = true;
                } else {
                    $placedViews[$item->targetId] = true;
                }
                if (null !== $link) {
                    $links[] = $link;
                }
            }
            $ofKind = static fn (NavigationItemKind $kind): array => array_values(array_filter($links, static fn (HomeLink $link): bool => $kind === $link->kind));
            if ([] !== $objectLinks = $ofKind(NavigationItemKind::Object)) {
                $objectSections[] = new HomeSection($section->label, $objectLinks);
            }
            if ([] !== $formLinks = $ofKind(NavigationItemKind::Form)) {
                $formSections[] = new HomeSection($section->label, $formLinks);
            }
            if ([] !== $viewLinks = $ofKind(NavigationItemKind::View)) {
                $viewSections[] = new HomeSection($section->label, $viewLinks);
            }
        }

        $hidden = array_flip($this->navigation->hiddenObjects());
        $otherObjects = array_values(array_map(fn (ObjectDefinitionDto $object): HomeLink => $this->objectLink($object, $countRecords), array_filter($objects, static fn (ObjectDefinitionDto $object): bool => !isset($placed[$object->id]) && !isset($hidden[$object->id]))));
        $otherForms = array_values(array_map(self::formLink(...), array_filter($forms, static fn (FormDefinitionDto $form): bool => !isset($placedForms[$form->id]))));
        $otherViews = [];
        foreach ($views as $id => [$object, $view]) {
            if (!isset($placedViews[$id]) && !isset($hidden[$object->id])) {
                $otherViews[] = self::viewLink($object, $view);
            }
        }

        return [
            'objects' => self::withOthers($objectSections, $otherObjects),
            'forms' => self::withOthers($formSections, $otherForms),
            'views' => self::withOthers($viewSections, $otherViews),
        ];
    }

    /**
     * @param list<HomeSection> $sections
     * @param list<HomeLink>    $others   the links in no section
     *
     * @return list<HomeSection>
     */
    private static function withOthers(array $sections, array $others): array
    {
        if ([] !== $others) {
            $sections[] = new HomeSection(null, $others);
        }

        return $sections;
    }

    /**
     * Filling a form in creates records of every object it touches.
     */
    private function mayFill(FormDefinitionDto $form): bool
    {
        foreach ($form->root->objects() as $object) {
            if (!$this->access->canRecords($object, RecordAction::Create)) {
                return false;
            }
        }

        return true;
    }

    /**
     * With how many records the object holds, if asked for (a query for each object), as its grid
     * counts them (the deleted ones left out).
     */
    private function objectLink(ObjectDefinitionDto $object, bool $countRecords): HomeLink
    {
        return new HomeLink(NavigationItemKind::Object, $object->labelPlural, 'record_index', ['object' => $object->name], $countRecords ? $this->records->count($object->name) : null);
    }

    /**
     * Named after its object: "Products · Low stock".
     */
    public static function viewLink(ObjectDefinitionDto $object, string $view): HomeLink
    {
        return new HomeLink(NavigationItemKind::View, \sprintf('%s · %s', $object->labelPlural, ucfirst(str_replace('_', ' ', $view))), 'record_grid', ['object' => $object->name, 'grid' => $view]);
    }

    private static function formLink(FormDefinitionDto $form): HomeLink
    {
        return new HomeLink(NavigationItemKind::Form, $form->label, 'form_new', ['form' => $form->name]);
    }
}
