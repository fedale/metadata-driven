<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\CascadeTargets;
use App\Module\Record\Application\DeletedRecordLine;
use App\Module\Record\Application\DeletedRecords;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordRestoreRefused;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An object's deleted records, for whoever may delete them: brought back one at a time.
 */
#[Route('/o/{object}', name: 'record_', requirements: ['object' => '[a-z][a-z0-9_]*'])]
final class DeletedRecordController extends AbstractController
{
    private const int PER_PAGE = 50;

    public function __construct(
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly DeletedRecords $deleted,
        private readonly AccessCheckerInterface $access,
        private readonly CascadeTargets $cascadeTargets,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('/deleted', name: 'deleted', methods: ['GET'])]
    public function index(string $object, Request $request): Response
    {
        $definition = $this->objectFor($object);
        $page = max(1, $request->query->getInt('page', 1));
        // One more than shown: whether there is a next page.
        $lines = $this->deleted->page($definition, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return $this->render('record/deleted.html.twig', [
            'object' => $definition,
            'page' => $page,
            'has_next' => \count($lines) > self::PER_PAGE,
            'lines' => array_map(fn (DeletedRecordLine $line): array => [
                'record' => $line,
                'form' => $line->mayReturn ? $this->restoreForm($definition, $line->id)->createView() : null,
            ], \array_slice($lines, 0, self::PER_PAGE)),
        ]);
    }

    #[Route('/{id}/restore', name: 'restore', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['POST'])]
    public function restore(string $object, string $id, Request $request): Response
    {
        $definition = $this->objectFor($object);
        $list = $this->redirectToRoute('record_deleted', ['object' => $definition->name], Response::HTTP_SEE_OTHER);
        // The records deleted with it come back too: as the deletion, it needs the permission on them.
        foreach ($this->cascadeTargets->of($definition->name) as $target) {
            if (!$this->access->canRecords($target->name, RecordAction::Delete)) {
                $this->addFlash('error', $this->translator->trans('flash.restore_denied', ['%objects%' => $target->labelPlural]));

                return $list;
            }
        }
        $form = $this->restoreForm($definition, $id)->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $list;
        }
        try {
            $restored = $this->deleted->restore($definition->name, $id);
        } catch (RecordNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        } catch (RecordRestoreRefused $e) {
            $this->addFlash('error', $this->messages->trans($e->text()));

            return $list;
        }
        $this->addFlash('success', $this->translator->trans('flash.restored', ['%object%' => $definition->labelSingular]));
        if ($restored->with > 0) {
            $this->addFlash('success', $this->translator->trans('flash.restored_with', ['%count%' => $restored->with]));
        }
        if ($restored->left > 0) {
            $this->addFlash('warning', $this->translator->trans('flash.restored_left', ['%count%' => $restored->left]));
        }

        return $this->redirectToRoute('record_edit', ['object' => $definition->name, 'id' => $id], Response::HTTP_SEE_OTHER);
    }

    /**
     * The object, if it exists (404) and the user may read and delete its records (403).
     */
    private function objectFor(string $name): ObjectDefinitionDto
    {
        try {
            $object = $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
        foreach ([RecordAction::Read, RecordAction::Delete] as $action) {
            if (!$this->access->canRecords($object->name, $action)) {
                throw $this->createAccessDeniedException(\sprintf('No permission to %s the records of "%s".', $action->value, $object->name));
            }
        }

        return $object;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function restoreForm(ObjectDefinitionDto $object, string $id): FormInterface
    {
        return $this->container->get('form.factory')
            ->createNamedBuilder('restore_record', options: [
                'action' => $this->generateUrl('record_restore', ['object' => $object->name, 'id' => $id]),
            ])
            ->getForm();
    }
}
