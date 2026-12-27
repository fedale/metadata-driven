<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\FormLocalizerInterface;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\UI\Form\FormDefinitionFormFactory;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A form being written, as its page would show it, for the Preview tab of its editor
 * (docs/forms.md): the definition posted is checked as on save and not saved, no record is read and
 * there is nothing to submit. Here rather than in the admin: the page of the forms is of this module.
 */
final class FormPreviewController extends AbstractController
{
    public function __construct(
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataManagerInterface $manager,
        private readonly FormLocalizerInterface $localizer,
        private readonly FormDefinitionFormFactory $forms,
        private readonly AccessCheckerInterface $access,
        private readonly MessageTranslator $messages,
    ) {
    }

    // Not under /admin/forms/, where it would take the place of a form named "preview".
    #[Route('/admin/form-preview', name: 'admin_form_preview', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the forms.');
        }

        try {
            $definition = $this->localizer->localize($this->manager->readForm($request->request->getString('definition')));
        } catch (MetadataInputInvalid $e) {
            return $this->render('form/preview_problems.html.twig', [
                'problems' => $this->messages->transAll(array_merge(...array_values($e->errors))),
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        return $this->render('form/preview.html.twig', [
            'definition' => $definition,
            'object' => $this->metadata->getObject($definition->root->object),
            'form' => $this->forms->preview($definition)->createView(),
            'id' => null,
            'can_list' => false,
            'can_save' => false,
        ]);
    }
}
