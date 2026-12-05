<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\Activity\HistoryChange;
use App\Module\Record\Application\Activity\HistoryEntry;
use App\Module\Record\Application\Activity\HistoryValue;
use App\Module\Record\Application\Activity\RecordHistory;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\RecordFinderInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The records of an object, read over the REST API (phase 1 of docs/internal/rest-api-plan.md;
 * docs/api.md): a page of them (filters, the object's search, a sort, a cursor), one of them, its
 * history. As its key's role may read them: the object's read permission, the restricted fields
 * left out and refused in a filter or a sort.
 */
#[Route('/api/v1/objects/{object}/records', name: 'api_record_', requirements: ['object' => ObjectApiController::OBJECT_REQUIREMENT])]
final class RecordApiController extends AbstractController
{
    public const int HISTORY_MAX_LIMIT = 100;

    public function __construct(
        private readonly ReadableApiObject $objects,
        private readonly RecordFinderInterface $finder,
        private readonly RecordJson $recordJson,
        private readonly RecordHistory $history,
        private readonly ApiCursor $cursors,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $object, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] RecordListQuery $query = new RecordListQuery()): JsonResponse
    {
        $definition = $this->objects->get($object);
        $sortField = null === $query->sort ? null : ltrim($query->sort, '-');
        $after = null === $query->after ? null : $this->cursors->decode($query->after, $definition->name, $query->sort);
        try {
            // One more than the page: whether there is a next one.
            $result = $this->finder->search($definition->name, self::filters($query->filter), $sortField, str_starts_with($query->sort ?? '', '-'), $query->limit + 1, $after, $query->q);
        } catch (InvalidRecordSearch $e) {
            throw new BadRequestHttpException($e->getMessage(), $e);
        }
        $records = \array_slice($result->records, 0, $query->limit);
        $last = end($records);

        return $this->json([
            'data' => $this->recordJson->many($definition, $records),
            'meta' => [
                'total' => $result->total,
                'next' => \count($result->records) > $query->limit && false !== $last ? $this->cursors->encode($definition->name, $last->id, $query->sort) : null,
            ],
        ]);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['GET'])]
    public function show(string $object, string $id): JsonResponse
    {
        $definition = $this->objects->get($object);

        return $this->json($this->recordJson->one($definition, $this->record($definition, $id)));
    }

    /**
     * Its history, newest first, as RecordHistory shows it to the key: the changes of the fields
     * it may read, a related record of an object it may not read unnamed. Paged by ?offset=,
     * meta.next the offset of the next page.
     */
    #[Route('/{id}/history', name: 'history', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['GET'])]
    public function history(string $object, string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] HistoryQuery $query = new HistoryQuery()): JsonResponse
    {
        $definition = $this->objects->get($object);
        $record = $this->record($definition, $id);
        $page = $this->history->page($definition, $record->id, $query->offset, $query->limit);

        return $this->json([
            'data' => array_map(self::entry(...), $page->entries),
            'meta' => ['next' => $page->next],
        ]);
    }

    private function record(ObjectDefinitionDto $object, string $id): RecordOutput
    {
        return $this->finder->find($object->name, $id) ?? throw new NotFoundHttpException(\sprintf('No record "%s" of "%s".', $id, $object->name));
    }

    /**
     * filter[<field>][<operator>]=<value>, filter[<field>]=<value> for eq; "in" and "between"
     * take their values separated by commas, "empty" and "not_empty" none.
     *
     * @param array<mixed> $filter
     *
     * @return list<RecordFilter>
     */
    private static function filters(array $filter): array
    {
        $filters = [];
        foreach ($filter as $field => $tests) {
            foreach (\is_array($tests) ? $tests : ['eq' => $tests] as $operator => $value) {
                if (!\is_string($value)) {
                    throw new BadRequestHttpException(\sprintf('filter[%s][%s] takes one value.', $field, $operator));
                }
                $filters[] = new RecordFilter((string) $field, (string) $operator, match ($operator) {
                    'in' => explode(',', $value),
                    'between' => explode(',', $value, 2),
                    'empty', 'not_empty' => null,
                    default => $value,
                });
            }
        }

        return $filters;
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(HistoryEntry $entry): array
    {
        $activity = $entry->activity;

        return [
            'id' => $activity->id,
            'action' => $activity->action->value,
            'at' => $activity->changedAt->format(\DATE_ATOM),
            'actor' => $activity->actor,
            'path' => $activity->path->value,
            'pathLabel' => $entry->pathLabel,
            'changes' => array_map(static fn (HistoryChange $change): array => array_filter([
                'field' => $change->field,
                'label' => $change->label,
                'kind' => $change->kind,
                'old' => null === $change->old ? null : self::historyValue($change->old),
                'new' => null === $change->new ? null : self::historyValue($change->new),
                'added' => HistoryChange::LINKS === $change->kind ? array_map(self::historyValue(...), $change->added) : null,
                'removed' => HistoryChange::LINKS === $change->kind ? array_map(self::historyValue(...), $change->removed) : null,
                'transition' => $change->transition,
            ], static fn (mixed $value): bool => null !== $value), $entry->changes),
        ];
    }

    /**
     * @return array{kind: string, value: string|bool|null}
     */
    private static function historyValue(HistoryValue $value): array
    {
        return ['kind' => $value->kind, 'value' => $value->value];
    }
}
