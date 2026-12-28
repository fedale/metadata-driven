<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\GridViewDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\UI\Grid\RecordGridFactory;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The first records of a grid view being written, for its visual editor (docs/admin.md): the
 * definition posted is checked as on save and not saved. The records and the fields are those its
 * reader may read, as on the grid itself. Here rather than in the admin: the grid is of this module.
 */
final class GridViewPreviewController extends AbstractController
{
    private const int ROWS = 5;
    /** No machine name: the columns a user chose on a grid of theirs are never applied to it. */
    private const string NAME = 'preview__';

    public function __construct(
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataManagerInterface $manager,
        private readonly RecordGridFactory $grids,
        private readonly AccessCheckerInterface $access,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('/admin/objects/{object}/grid-preview', name: 'admin_grid_preview', methods: ['POST'])]
    public function __invoke(string $object, Request $request): Response
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to manage the objects.');
        }
        if (!$this->metadata->hasObject($object)) {
            throw $this->createNotFoundException(\sprintf('Unknown object "%s".', $object));
        }
        if (!$this->access->canRecords($object, RecordAction::Read)) {
            return $this->render('admin/_grid_preview.html.twig', ['problems' => [], 'readable' => false]);
        }

        try {
            $grid = $this->manager->readGridView($object, $request->request->getString('definition'));
        } catch (MetadataInputInvalid $e) {
            return $this->render('admin/_grid_preview.html.twig', [
                'problems' => $this->messages->transAll(array_merge(...array_values($e->errors))),
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }
        // The records in a table, a board included: its lanes would not fit, nor tell more.
        $view = new ViewDefinitionDto('', ViewKind::Grid, self::NAME, '', false, new GridViewDto($grid->columns, $grid->sort, min(self::ROWS, $grid->pageSize ?? self::ROWS)));

        return $this->grids->create($this->metadata->getObject($object), $view, settings: false)
            ->renderGrid('admin/_grid_preview.html.twig', ['problems' => [], 'readable' => true]);
    }
}
