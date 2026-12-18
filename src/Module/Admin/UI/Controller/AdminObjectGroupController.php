<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\ObjectGroupsInterface;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The groups of objects, under Objects in the sidebar: each made, relabelled or deleted, and its
 * objects added and taken out. Every change is a small form of its own, posted here with its
 * action.
 *
 * The GET route outranks AdminController's /admin/objects/{object} (a redirect to an object's
 * fields): an object named "groups" is still reached at /admin/objects/groups/fields, as one
 * named "new" is.
 */
#[Route('/admin/objects/groups', name: 'admin_object_group_')]
final class AdminObjectGroupController extends AbstractController
{
    private const string CSRF = 'object_groups';

    public function __construct(
        private readonly ObjectGroupsInterface $groups,
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messageTranslator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'], priority: 1)]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $objects[$object->id] = ['id' => $object->id, 'label' => $object->labelPlural, 'name' => $object->name, 'archived' => false];
        }
        foreach ($this->metadata->archivedObjects() as $object) {
            $objects[$object->id] = ['id' => $object->id, 'label' => $object->labelPlural, 'name' => $object->name, 'archived' => true];
        }
        uasort($objects, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $this->render('admin/object_groups.html.twig', [
            'groups' => $this->groups->groups(),
            'objects' => $objects,
            'csrf' => self::CSRF,
        ]);
    }

    #[Route('', name: 'change', methods: ['POST'], priority: 1)]
    public function change(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        if (!$this->isCsrfTokenValid(self::CSRF, $request->request->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('admin.form_expired'));

            return $this->redirectToRoute('admin_object_group_index', [], Response::HTTP_SEE_OTHER);
        }
        $input = $request->request;
        $group = $input->getString('group');
        try {
            match ($input->getString('action')) {
                'create_group' => $this->groups->createGroup($input->getString('name'), $input->getString('label')),
                'relabel_group' => $this->groups->relabelGroup($group, $input->getString('label')),
                'delete_group' => $this->groups->deleteGroup($group),
                'add_object' => $this->groups->addObject($group, $input->getString('object')),
                'remove_object' => $this->groups->removeObject($group, $input->getString('object')),
                default => throw $this->createNotFoundException('Unknown action.'),
            };
            $this->addFlash('success', $this->translator->trans('admin.object_groups.saved'));
        } catch (MetadataInputInvalid $e) {
            $this->addFlash('error', implode(' ', $this->messageTranslator->transAll(array_merge(...array_values($e->errors)))));
        } catch (MetadataException $e) {
            $this->addFlash('error', $this->messageTranslator->trans($e->text()));
        }

        return $this->redirectToRoute('admin_object_group_index', [], Response::HTTP_SEE_OTHER);
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the objects.');
        }
    }
}
