<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\GridBoardDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Move\RecordMover;
use App\Module\Record\Application\Move\RecordOutOfDate;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\Exception\TransitionRefused;
use App\Module\Record\UI\Form\RecordMoveForm;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

/**
 * A card dropped in another lane of a board: the answers gridview-bundle's gridview-board
 * controller reads (its docs/05_layout.md, "Moving cards from lane to lane").
 */
final class RecordMoveController extends AbstractController
{
    /** The token of a move, one for every board of the session. */
    public const string CSRF = 'record_move';

    public function __construct(
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly RecordMover $mover,
        private readonly RecordMoveForm $forms,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('/o/{object}/move/{field}', name: 'record_move', requirements: ['object' => '[a-z][a-z0-9_]*', 'field' => '[a-z][a-z0-9_]*'], methods: ['POST'])]
    #[IsCsrfTokenValid(self::CSRF, tokenKey: '_token')]
    public function __invoke(string $object, string $field, Request $request): Response
    {
        [$object, $field] = $this->laneField($object, $field);
        $to = $request->request->getString('to');
        if (!\array_key_exists($to, $this->fieldTypes->get($field->type)->widget($field->settings)->choices())) {
            throw new BadRequestHttpException(\sprintf('"%s" is no lane of "%s".', $to, $field->name));
        }

        try {
            $record = $this->mover->record($object, $field, $request->request->getString('id'), $request->request->getString('from'));
            $transitions = $this->mover->transitions($object, $field, $record, $to);
            $asked = $this->forms->asked($object, $request);
            $values = [];
            $transition = 1 === \count($transitions) ? $transitions[0]->name : null;
            $form = null;
            if (null !== $asked) {
                $form = $this->forms->create($object, $record, $transitions, $asked)->handleRequest($request);
                if (!$form->isSubmitted() || !$form->isValid()) {
                    return $this->ask($form, Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $values = $this->forms->values($form);
                $transition ??= $this->forms->transition($form);
            }

            // What this lane needs, asked before anything is written.
            $missing = $this->mover->missing($object, $record, [$field->name => $to] + $values);
            if ([] !== $missing || (null === $form && \count($transitions) > 1)) {
                return $this->ask($this->forms->create($object, $record, $transitions, [...$asked ?? [], ...$missing]), Response::HTTP_OK);
            }

            try {
                $this->mover->move($object, $field, $record, $to, $values, $transition);
            } catch (RecordValidationFailed $failure) {
                if (null === $form || [] !== array_diff(array_keys($failure->errors), $asked)) {
                    throw $failure;
                }
                $this->forms->addErrors($form, $failure);

                return $this->ask($form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        } catch (RecordOutOfDate) {
            // Without a message, the board has its own.
            return $this->json(new \stdClass(), Response::HTTP_CONFLICT);
        } catch (TransitionRefused $e) {
            return $this->refuse($e->getMessage());
        } catch (RecordValidationFailed $failure) {
            return $this->refuse($this->reasons($object, $field, $failure));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * The object and the field whose values are the lanes, if they exist (404) and the user may
     * change the object's records (403). Whether they may write the field, and this record, is
     * the record manager's to say.
     *
     * @return array{ObjectDefinitionDto, FieldDefinitionDto}
     */
    private function laneField(string $objectName, string $fieldName): array
    {
        try {
            $object = $this->metadata->getObject($objectName);
        } catch (ObjectDefinitionNotFound $e) {
            throw $this->createNotFoundException($e->getMessage(), $e);
        }
        if (!$this->access->canRecords($object->name, RecordAction::Update)) {
            throw $this->createAccessDeniedException(\sprintf('No permission to update the records of "%s".', $object->name));
        }
        $field = $object->fields[$fieldName] ?? null;
        if (null === $field || !\in_array($field->type, GridBoardDto::GROUP_TYPES, true)) {
            throw $this->createNotFoundException(\sprintf('No field "%s" of "%s" makes the lanes of a board.', $fieldName, $object->name));
        }

        return [$object, $field];
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function ask(FormInterface $form, int $status): Response
    {
        return $this->render('record/move.html.twig', ['form' => $form], new Response(status: $status));
    }

    private function refuse(string $message): JsonResponse
    {
        return $this->json(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function reasons(ObjectDefinitionDto $object, FieldDefinitionDto $moved, RecordValidationFailed $failure): string
    {
        $reasons = [];
        foreach ($failure->errors as $path => $messages) {
            $text = implode(' ', $this->messages->transAll($messages));
            $name = explode('.', $path)[0];
            // The field of the lanes goes without saying.
            $reasons[] = $name !== $moved->name && $object->hasField($name) ? $object->field($name)->label.': '.$text : $text;
        }

        return implode(' ', $reasons);
    }
}
