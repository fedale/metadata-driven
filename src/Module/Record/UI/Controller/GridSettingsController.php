<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\UI\Grid\GridSettingsForm;
use App\Module\Record\UI\Grid\ObjectGridSettings;
use App\Shared\SystemLog\SystemAdminLog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The options of the record grids, a page per level (docs/settings.md, "The grids"): an object's,
 * in the window above its grids and among its admin pages; the workspace's, under Settings in the admin's sidebar; the
 * system's, on the console.
 */
final class GridSettingsController extends AbstractController
{
    public function __construct(
        private readonly GridSettingsForm $form,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
    ) {
    }

    /**
     * The body of the window, in the turbo-frame gridview-ui-settings opens.
     */
    #[Route('/o/{object}/grid-settings', name: 'record_grid_settings', requirements: ['object' => '[a-z][a-z0-9_]*'], methods: ['GET', 'POST'])]
    public function object(
        string $object,
        Request $request,
    ): Response {
        $definition = $this->definition($object);
        $form = $this->form->handle($request, $this->generateUrl('record_grid_settings', ['object' => $object]), $definition);
        if ($form->isSubmitted() && $form->isValid()) {
            return $this->redirectToRoute('record_grid_settings', ['object' => $object, 'saved' => 1], Response::HTTP_SEE_OTHER);
        }

        return $this->render('record/_grid_settings_frame.html.twig', [
            'object' => $definition,
            'form' => $this->form->view($form, $definition),
            'groups' => GridSettingsForm::GROUPS,
            'saved' => $request->query->getBoolean('saved'),
        ], self::response($form));
    }

    /**
     * The same, as a page of the object's admin.
     */
    #[Route('/admin/objects/{object}/grids', name: 'admin_object_grids', methods: ['GET', 'POST'])]
    public function objectPage(string $object, Request $request): Response
    {
        $definition = $this->definition($object);
        $form = $this->form->handle($request, $this->generateUrl('admin_object_grids', ['object' => $object]), $definition);
        if ($form->isSubmitted() && $form->isValid()) {
            return $this->saved('admin_object_grids', ['object' => $object]);
        }

        return $this->render('record/object_grid_settings.html.twig', [
            'object' => $definition,
            'current' => 'grids',
            'form' => $this->form->view($form, $definition),
            'groups' => GridSettingsForm::GROUPS,
        ], self::response($form));
    }

    #[Route('/admin/settings/grids', name: 'admin_settings_grids', methods: ['GET', 'POST'])]
    public function workspace(Request $request, ObjectGridSettings $objects): Response
    {
        if (!$this->access->holds(Permissions::SETTINGS)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the workspace.');
        }
        $form = $this->form->handle($request, $this->generateUrl('admin_settings_grids'));
        if ($form->isSubmitted() && $form->isValid()) {
            return $this->saved('admin_settings_grids');
        }

        return $this->page('workspace', $form, array_map(fn (array $own): array => $own + [
            // Where its own are: a link for whoever may open it.
            'open' => $this->access->holds(Permissions::ADMINISTER),
        ], $objects->all()));
    }

    /**
     * On the console (its system admins, security.yaml), where there is no workspace: the values
     * are the system's.
     */
    #[Route('/console/settings/grids', name: 'console_settings_grids', methods: ['GET', 'POST'])]
    public function system(Request $request, SystemAdminLog $log): Response
    {
        $form = $this->form->handle($request, $this->generateUrl('console_settings_grids'));
        if ($form->isSubmitted() && $form->isValid()) {
            $changes = GridSettingsForm::changes($form);
            if ([] !== $changes) {
                $log->record('settings.system_changed', subject: ['settings' => 'grids'], details: $changes);
            }

            return $this->saved('console_settings_grids');
        }

        return $this->page('system', $form);
    }

    private function definition(string $object): ObjectDefinitionDto
    {
        if (!$this->access->holds(Permissions::ADMINISTER)) {
            throw $this->createAccessDeniedException('No permission to change the settings of the grids of an object.');
        }
        try {
            return $this->metadata->getObject($object);
        } catch (ObjectDefinitionNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function saved(string $route, array $parameters = []): Response
    {
        $this->addFlash('success', $this->translator->trans('preference.saved'));

        return $this->redirectToRoute($route, $parameters, Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<mixed>       $form
     * @param list<array<string, mixed>> $objects those with settings of their own
     */
    private function page(string $level, FormInterface $form, array $objects = []): Response
    {
        return $this->render('record/grid_settings.html.twig', [
            'level' => $level,
            'form' => $this->form->view($form),
            'groups' => GridSettingsForm::GROUPS,
            'objects' => $objects,
        ], self::response($form));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function response(FormInterface $form): Response
    {
        return new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }
}
