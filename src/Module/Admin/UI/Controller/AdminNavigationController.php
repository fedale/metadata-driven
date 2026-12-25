<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The workspace's navigation: the sections of the home page, what each lists, and the objects
 * hidden from it. Every change is a small form of its own, posted here with its action.
 */
#[Route('/admin/navigation', name: 'admin_navigation_')]
final class AdminNavigationController extends AbstractController
{
    private const string CSRF = 'navigation';

    public function __construct(
        private readonly WorkspaceNavigationInterface $navigation,
        private readonly MetadataRegistryInterface $metadata,
        private readonly WorkspaceDashboardsInterface $dashboards,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messageTranslator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();
        $targets = $this->targets();
        $sections = $this->navigation->sections();
        $placed = [];
        foreach ($sections as $section) {
            foreach ($section->items as $item) {
                $placed[$item->kind->value.':'.$item->targetId] = true;
            }
        }
        $hidden = array_flip($this->navigation->hiddenObjects());
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            if (!isset($placed[NavigationItemKind::Object->value.':'.$object->id])) {
                $objects[] = ['id' => $object->id, 'label' => $object->labelPlural, 'name' => $object->name, 'hidden' => isset($hidden[$object->id])];
            }
        }

        return $this->render('admin/navigation.html.twig', [
            'sections' => $sections,
            'targets' => $targets,
            // What a section may still take: anything in no section, a hidden object excepted.
            'available' => array_filter($targets, static fn (array $target, string $key): bool => !isset($placed[$key]) && !(NavigationItemKind::Object === $target['kind'] && isset($hidden[$target['id']])), \ARRAY_FILTER_USE_BOTH),
            'objects' => $objects,
            'csrf' => self::CSRF,
        ]);
    }

    #[Route('', name: 'change', methods: ['POST'])]
    public function change(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('admin.form_expired'));

            return $this->redirectToRoute('admin_navigation_index', [], Response::HTTP_SEE_OTHER);
        }
        $input = $request->request;
        $section = $input->getString('section');
        $item = $input->getString('item');
        $position = $input->getInt('position');
        try {
            match ($input->getString('action')) {
                'create_section' => $this->navigation->createSection($input->getString('name'), $input->getString('label')),
                'relabel_section' => $this->navigation->relabelSection($section, $input->getString('label')),
                'move_section' => $this->navigation->moveSection($section, $position),
                'delete_section' => $this->navigation->deleteSection($section),
                'add_item' => $this->addItem($section, $input->getString('target')),
                'move_item' => $this->navigation->moveItem($item, $section, $position),
                'remove_item' => $this->navigation->removeItem($item),
                'hide' => $this->hide($input->all('hidden')),
                default => throw $this->createNotFoundException('Unknown action.'),
            };
            $this->addFlash('success', $this->translator->trans('admin.navigation.saved'));
        } catch (MetadataInputInvalid $e) {
            $this->addFlash('error', implode(' ', $this->messageTranslator->transAll(array_merge(...array_values($e->errors)))));
        } catch (MetadataException $e) {
            $this->addFlash('error', $this->messageTranslator->trans($e->text()));
        }

        return $this->redirectToRoute('admin_navigation_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param string $target "<kind>:<id>", as the page lists them
     */
    private function addItem(string $section, string $target): string
    {
        [$kind, $id] = array_pad(explode(':', $target, 2), 2, '');

        return $this->navigation->addItem($section, NavigationItemKind::tryFrom($kind) ?? throw $this->createNotFoundException('Unknown kind.'), $id);
    }

    /**
     * Hides exactly the objects ticked among those in no section.
     *
     * @param array<mixed> $ticked
     */
    private function hide(array $ticked): void
    {
        $ticked = array_flip(array_filter($ticked, is_string(...)));
        $placed = [];
        foreach ($this->navigation->sections() as $section) {
            foreach ($section->items as $item) {
                $placed[$item->targetId] = true;
            }
        }
        $hidden = array_flip($this->navigation->hiddenObjects());
        foreach ($this->metadata->allObjects() as $object) {
            $wanted = isset($ticked[$object->id]);
            if (!isset($placed[$object->id]) && $wanted !== isset($hidden[$object->id])) {
                $this->navigation->hideObject($object->id, $wanted);
            }
        }
    }

    /**
     * Everything an item may open, by "<kind>:<id>": objects, their grid views, forms,
     * dashboards. The label
     * is the one of a select's option; title and name show the item in its section.
     *
     * @return array<string, array{kind: NavigationItemKind, id: string, label: string, title: string, name: string}>
     */
    private function targets(): array
    {
        $targets = [];
        foreach ($this->metadata->allObjects() as $object) {
            $targets[NavigationItemKind::Object->value.':'.$object->id] = ['kind' => NavigationItemKind::Object, 'id' => $object->id, 'label' => \sprintf('%s (%s)', $object->labelPlural, $object->name), 'title' => $object->labelPlural, 'name' => $object->name];
            foreach ($object->views as $view) {
                if (ViewKind::Grid === $view->kind) {
                    $targets[NavigationItemKind::View->value.':'.$view->id] = ['kind' => NavigationItemKind::View, 'id' => $view->id, 'label' => \sprintf('%s · %s (%s/%s)', $object->labelPlural, $view->name, $object->name, $view->name), 'title' => \sprintf('%s · %s', $object->labelPlural, $view->name), 'name' => $object->name.'/'.$view->name];
                }
            }
        }
        foreach ($this->metadata->allForms() as $form) {
            $targets[NavigationItemKind::Form->value.':'.$form->id] = ['kind' => NavigationItemKind::Form, 'id' => $form->id, 'label' => \sprintf('%s (%s)', $form->label, $form->name), 'title' => $form->label, 'name' => $form->name];
        }
        foreach ($this->dashboards->all() as $dashboard) {
            $targets[NavigationItemKind::Dashboard->value.':'.$dashboard->id] = ['kind' => NavigationItemKind::Dashboard, 'id' => $dashboard->id, 'label' => \sprintf('%s (%s)', $dashboard->label, $dashboard->name), 'title' => $dashboard->label, 'name' => $dashboard->name];
        }

        return $targets;
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the objects.');
        }
    }
}
