<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Home;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The home page: the workspace's sections in their order, then what is in none, each link
 * shown only to whom may open it (an object's records to read, a form's objects to create). A
 * section with nothing to show the user is left out; so is an archived object, a hidden one,
 * and an object a section already lists (by itself or by a grid view of it).
 */
final readonly class HomePage
{
    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        #[Target('localizedNavigation')]
        private WorkspaceNavigationInterface $navigation,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @return array{sections: list<HomeSection>, objects: list<HomeLink>, forms: list<HomeLink>} the
     *                                                                                            sections; the objects and the forms in none
     */
    public function build(): array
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
        $sections = [];
        foreach ($this->navigation->sections() as $section) {
            $links = [];
            foreach ($section->items as $item) {
                $link = match ($item->kind) {
                    NavigationItemKind::Object => isset($objects[$item->targetId]) ? self::objectLink($objects[$item->targetId]) : null,
                    NavigationItemKind::Form => isset($forms[$item->targetId]) ? self::formLink($forms[$item->targetId]) : null,
                    NavigationItemKind::View => isset($views[$item->targetId]) ? new HomeLink(NavigationItemKind::View, \sprintf('%s · %s', $views[$item->targetId][0]->labelPlural, ucfirst(str_replace('_', ' ', $views[$item->targetId][1]))), 'record_grid', ['object' => $views[$item->targetId][0]->name, 'grid' => $views[$item->targetId][1]]) : null,
                };
                if (NavigationItemKind::Form === $item->kind) {
                    $placedForms[$item->targetId] = true;
                } elseif (NavigationItemKind::Object === $item->kind) {
                    $placed[$item->targetId] = true;
                } elseif (isset($views[$item->targetId])) {
                    $placed[$views[$item->targetId][0]->id] = true;
                }
                if (null !== $link) {
                    $links[] = $link;
                }
            }
            if ([] !== $links) {
                $sections[] = new HomeSection($section->label, $links);
            }
        }

        $hidden = array_flip($this->navigation->hiddenObjects());

        return [
            'sections' => $sections,
            'objects' => array_values(array_map(self::objectLink(...), array_filter($objects, static fn (ObjectDefinitionDto $object): bool => !isset($placed[$object->id]) && !isset($hidden[$object->id])))),
            'forms' => array_values(array_map(self::formLink(...), array_filter($forms, static fn (FormDefinitionDto $form): bool => !isset($placedForms[$form->id])))),
        ];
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

    private static function objectLink(ObjectDefinitionDto $object): HomeLink
    {
        return new HomeLink(NavigationItemKind::Object, $object->labelPlural, 'record_index', ['object' => $object->name]);
    }

    private static function formLink(FormDefinitionDto $form): HomeLink
    {
        return new HomeLink(NavigationItemKind::Form, $form->label, 'form_new', ['form' => $form->name]);
    }
}
