<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FileListSettings;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ManyToManyOnDelete;
use App\Module\Metadata\Contract\Dto\ManyToManySettings;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\OnDelete;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\Activity\RecordActivityRecorder;
use App\Module\Record\Application\Activity\RecordActivityScope;
use App\Module\Record\Application\State\StateGuard;
use App\Module\Record\Application\State\TransitionContext;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Dto\RecordAggregates;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordLabel;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Dto\RecordSearchResult;
use App\Module\Record\Contract\Dto\ReferencingGroup;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\Event\RecordWriting;
use App\Module\Record\Contract\Event\RecordWritten;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Domain\Exception\UniqueValueConflict;
use App\Module\Record\Domain\Repository\RecordStore;
use App\Module\Validation\Contract\RecordValidatorInterface;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Pipeline of every record write: RecordInput → denormalization → conditions (the fields
 * that do not apply are emptied) → validation → conversion to the stored form (e.g. password
 * hashes, uploads stored as files) → storage: the columns, then the links of the many-to-many
 * fields and the files of the file lists, in one transaction.
 *
 * The rows of a many-to-many field going through a junction object are records of the
 * junction: each one is checked, then written, through this same pipeline, after the record
 * (a new one gives them its id). Their errors are keyed by field, row and junction field:
 * "tags.0.role".
 *
 * Each write adds its line to the record's activity (RecordActivityRecorder) in its transaction,
 * whatever the event scope: a write rolled back leaves no line.
 *
 * The reads made for someone (find(), search(), the records pointing at one…) reach the rows of
 * their read scope only (FieldAccess::scope(), the roles' record policies): a row out of it is
 * not found, as a deleted one. A record's junction rows are part of its value and follow it.
 * Their writes pass their roles' policies of the action (RecordWritePolicies): the record
 * written itself, not the junction rows nor the records a delete cascades to.
 */
final class RecordManager implements RecordManagerInterface, RecordFinderInterface
{
    public function __construct(
        private readonly StateGuard $states,
        private readonly TransitionContext $transitions,
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordInputDenormalizer $denormalizer,
        private readonly RecordValidatorInterface $validator,
        private readonly RecordStore $store,
        private readonly RecordLookupInterface $lookup,
        private readonly TransactionRunner $transactions,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly EventDispatcherInterface $events,
        private readonly RecordEventScopeInterface $scope,
        private readonly FieldAccess $fields,
        private readonly RecordActivityRecorder $activity,
        private readonly RecordActivityScope $activitySources,
        private readonly RecordLabels $labels,
        private readonly RecordWritePolicies $policies,
    ) {
    }

    public function create(RecordInput $input): RecordOutput
    {
        $object = $this->metadata->getObject($input->objectName);
        $this->assertWritable($object, $input);
        $policies = $this->policies->of($object, RecordAction::Create);
        // A UUID is made here; an integer key by the database, when the record is written.
        $id = KeyType::Uuid === $object->keyType ? Uuid::v7()->toRfc4122() : null;

        // The listeners of RecordWriting first, in the transaction: the values they set are
        // validated as the others.
        $record = $this->transactions->run(function () use ($object, $input, $id, $policies): RecordOutput {
            $written = $this->beforeWrite($object, RecordWriteAction::Create, null, $input, null);
            if (null !== $policies) {
                $written = $this->policies->withPresets($written, $policies, null);
            }
            // The Status fields on the values as they will be stored: after the workflows before the
            // write, the conversions and the conditions, none of which may change one either.
            $values = $this->states->check($object, RecordWriteAction::Create, null, $this->validValues($object, $written, null), null);
            if (null !== $policies) {
                $this->policies->assertAllowed($object, $policies, self::given($input), $values, false);
            }
            $stored = $this->stored($object, $values);
            $now = new \DateTimeImmutable();
            $id = $this->write($object, $values, null, fn (): string => $this->transactions->run(function () use ($object, $id, $stored, $now): string {
                $id = $this->store->insert($object, $id, self::columns($object, $stored), $now);
                $this->writeLinks($object, $id, $stored, $now);

                return $id;
            }));

            $record = $this->withRows($object, $this->store->find($object, $id) ?? throw new \LogicException('The record just created cannot be read back.'));
            $this->activity->created($object, $record, $values);

            return $record;
        });
        $this->afterWrite($object, RecordWriteAction::Create, $record, null);

        return $this->visible($object, $record);
    }

    public function update(string $id, RecordInput $input): RecordOutput
    {
        $object = $this->metadata->getObject($input->objectName);
        $id = $object->keyType->normalize($id) ?? throw RecordNotFound::withId($object->name, $id);
        $this->assertWritable($object, $input);
        $found = $this->store->find($object, $id) ?? throw RecordNotFound::withId($object->name, $id);
        $before = $this->withRows($object, $found);
        $policies = $this->policies->of($object, RecordAction::Update, $before);
        if ([] === $policies) {
            throw new RecordValidationFailed($object->name, [RecordValidationFailed::GLOBAL_ERRORS => [new Message('record.value.policy_row', 'Your role may not change this record.')]]);
        }

        [$record, $written] = $this->transactions->run(function () use ($object, $id, $input, $before, $policies): array {
            $written = $this->beforeWrite($object, RecordWriteAction::Update, $id, $input, $before);
            if (null !== $policies) {
                $written = $this->policies->withPresets($written, $policies, $before);
            }
            $values = $this->states->check($object, RecordWriteAction::Update, $id, $this->validValues($object, $written, $id), $before);
            if (null !== $policies) {
                $this->policies->assertAllowed($object, $policies, self::changed($input, $values, $before), [...$before->values, ...$values], true);
            }
            if ([] !== $values) {
                $stored = $this->stored($object, $values);
                $now = new \DateTimeImmutable();
                // Columns or links alone: the update marks the record as changed either way.
                $updated = $this->write($object, $values, $id, fn (): bool => $this->transactions->run(function () use ($object, $id, $stored, $now): bool {
                    if (!$this->store->update($object, $id, self::columns($object, $stored), $now)) {
                        return false;
                    }
                    $this->writeLinks($object, $id, $stored, $now);

                    return true;
                }));
                if (!$updated) {
                    throw RecordNotFound::withId($object->name, $id);
                }
            }

            $record = $this->withRows($object, $this->store->find($object, $id) ?? throw RecordNotFound::withId($object->name, $id));
            if ([] !== $values) {
                $this->activity->updated($object, $before, $record, $values);
            }

            return [$record, [] !== $values];
        });
        if ($written) {
            $this->afterWrite($object, RecordWriteAction::Update, $record, $before);
        }

        return $this->visible($object, $record);
    }

    public function check(RecordInput $input, ?string $id = null): array
    {
        $object = $this->metadata->getObject($input->objectName);
        // An id that is not one of the object's can be no record's: nothing to leave out.
        $id = null === $id ? null : $object->keyType->normalize($id);
        // Refused before validating, as create() and update() are: an error of the validation on a
        // field the user may not read (a value already taken) would tell its values.
        $restricted = $this->fields->writeErrors($object, $input);
        if ([] !== $restricted) {
            return $restricted;
        }
        try {
            $this->validValues($object, $input, $id);
        } catch (RecordValidationFailed $e) {
            return $e->errors;
        }

        return [];
    }

    public function delete(string $objectName, string $id): void
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id) ?? throw RecordNotFound::withId($object->name, $id);
        // The record deleted itself; those its delete rules cascade to are their permissions'.
        $stored = $this->store->find($object, $id) ?? throw RecordNotFound::withId($object->name, $id);
        if ([] === $this->policies->of($object, RecordAction::Delete, $stored)) {
            throw RecordDeleteRestricted::refused(new Message('record.delete_policy', 'Your role may not delete this record.'));
        }
        $visited = [];
        $this->transactions->run(fn () => $this->deleteWithRules($object, $id, new \DateTimeImmutable(), $visited));
    }

    public function permits(RecordWriteAction $action, string $objectName, string $id): bool
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id);
        $stored = null === $id ? null : $this->store->find($object, $id);
        if (null === $stored) {
            return false;
        }

        return $this->policies->permits($object, match ($action) {
            RecordWriteAction::Create => RecordAction::Create,
            RecordWriteAction::Update => RecordAction::Update,
            RecordWriteAction::Delete, RecordWriteAction::Restore => RecordAction::Delete,
        }, $stored);
    }

    public function referencing(string $objectName, string $id, int $limit = 20): array
    {
        $id = $this->metadata->getObject($objectName)->keyType->normalize($id);
        $groups = [];
        if (null === $id) {
            return $groups;
        }
        $junctionSides = $this->junctionSides();
        // The relations pointing at it, then the many-to-many fields linking to it: both read
        // the same way, through the store.
        foreach ([...$this->metadata->incomingRelations($objectName), ...$this->metadata->incomingManyToMany($objectName)] as $reference) {
            // The records of a junction object are links: the rows of the field going through
            // it, and the list of its many-to-many inverse side, show them already.
            if (isset($junctionSides[$reference->object->name.'.'.$reference->field->name]) && null !== $reference->field->relation()) {
                continue;
            }
            // A relation the user may not read: which records point here is its value.
            if (!$this->fields->canRead($reference->object, $reference->field)) {
                continue;
            }
            $scope = $this->readScope($reference->object);
            $total = $this->store->countReferencing($reference->object, $reference->field, $id, $scope);
            if (0 === $total) {
                continue;
            }
            $ids = $this->store->referencingIds($reference->object, $reference->field, $id, $limit, $scope);
            $labels = $this->lookup->labels($reference->object->name, $ids);
            $records = array_map(static fn (string $recordId): RecordLabel => new RecordLabel($recordId, $labels[$recordId] ?? RecordLabels::fallback($recordId)), $ids);
            usort($records, static fn (RecordLabel $a, RecordLabel $b): int => strnatcasecmp($a->label, $b->label));

            $groups[] = new ReferencingGroup($reference->object->name, $reference->field->name, $reference->inverseLabel(), $records, $total);
        }

        return $groups;
    }

    public function find(string $objectName, string $id): ?RecordOutput
    {
        $object = $this->metadata->getObject($objectName);
        $id = $object->keyType->normalize($id);
        if (null === $id) {
            return null;
        }
        $record = $this->store->find($object, $id, $this->readScope($object));

        return null === $record ? null : $this->visible($object, $this->withRows($object, $record));
    }

    public function findBy(string $objectName, string $fieldName, string $value): ?RecordOutput
    {
        $object = $this->metadata->getObject($objectName);
        $field = $object->fields[$fieldName] ?? throw new \InvalidArgumentException(\sprintf('Object "%s" has no field "%s".', $objectName, $fieldName));
        $this->assertReadable($object, [$fieldName]);
        $id = $this->store->idsByValues($object, $field, [$value], $this->readScope($object))[$value] ?? null;

        return null === $id ? null : $this->find($objectName, $id);
    }

    public function findReferencing(string $objectName, string $fieldName, string $targetId): array
    {
        $object = $this->metadata->getObject($objectName);
        $records = [];
        $field = $object->field($fieldName);
        // Which records point at the target is the relation's value, read by elimination.
        $this->assertReadable($object, [$fieldName]);
        $target = $field->relation()->target ?? $field->manyToMany()?->target;
        $targetId = null === $target ? null : $this->metadata->getObject($target)->keyType->normalize($targetId);
        if (null === $targetId) {
            return $records;
        }
        // The store lists the newest first.
        $scope = $this->readScope($object);
        foreach (array_reverse($this->store->referencingIds($object, $field, $targetId, null, $scope)) as $id) {
            $record = $this->store->find($object, $id, $scope);
            if (null !== $record) {
                // A form's rows: they carry their own junction rows, as their form edits them.
                $records[] = $this->visible($object, $this->withRows($object, $record));
            }
        }

        return $records;
    }

    public function search(string $objectName, array $filters, ?string $sortField = null, bool $descending = false, int $limit = 50, ?string $after = null, ?string $term = null): RecordSearchResult
    {
        $object = $this->metadata->getObject($objectName);
        $this->assertPathsReadable($object, $filters);
        $this->assertReadable($object, null === $sortField ? [] : [$sortField]);
        if (null !== $after) {
            $after = $object->keyType->normalize($after) ?? throw new InvalidRecordSearch(\sprintf('"%s" is no id of "%s".', $after, $objectName));
        }
        $term = null === $term || '' === trim($term) ? null : trim($term);
        $result = $this->store->search($object, $filters, $sortField, $descending, $limit, $after, $term, $this->readScope($object));

        return new RecordSearchResult(array_map(fn (RecordOutput $record): RecordOutput => $this->fields->readable($object, $record), $result->records), $result->total);
    }

    public function aggregate(string $objectName, array $filters, array $measures = [], ?RecordGrouping $grouping = null, ?string $term = null): RecordAggregates
    {
        $object = $this->metadata->getObject($objectName);
        $this->assertPathsReadable($object, null === $grouping ? $filters : [...$filters, $grouping]);
        $this->assertReadable($object, array_map(static fn (RecordMeasure $measure): string => $measure->field, $measures));
        $term = null === $term || '' === trim($term) ? null : trim($term);

        return $this->store->aggregate($object, $filters, $measures, $grouping, $term, $this->readScope($object));
    }

    public function latest(string $objectName, int $limit = 50): array
    {
        $object = $this->metadata->getObject($objectName);

        return array_map(fn (RecordOutput $record): RecordOutput => $this->fields->readable($object, $record), $this->store->latest($object, $limit, $this->readScope($object)));
    }

    public function each(string $objectName): iterable
    {
        // Every row: a package's seeds and its upgrade read the table whole, whoever runs them.
        $object = $this->metadata->getObject($objectName);
        foreach ($this->store->each($object) as $record) {
            yield $this->fields->readable($object, $record);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RecordValidationFailed
     */
    private function validValues(ObjectDefinitionDto $object, RecordInput $input, ?string $recordId): array
    {
        ['values' => $values, 'errors' => $errors] = $this->denormalizer->denormalize($object, $input, complete: null === $recordId);
        $values = $this->applyConditions($object, $values, $recordId);
        $errors += $this->emptiedByConditions($object, $input, $values, $recordId);
        $errors += $this->checkHeldFiles($object, array_diff_key($values, $errors), $recordId);

        // Fields that could not be converted are already reported: validate the others only.
        $errors += $this->validator->validate($object, array_diff_key($values, $errors), $recordId);
        $errors += $this->checkRows($object, array_diff_key($values, $errors), $recordId);
        if ([] !== $errors) {
            throw new RecordValidationFailed($object->name, $errors);
        }

        return $values;
    }

    /**
     * Empties the fields whose condition is not met, so that a hidden field never keeps a value
     * (a course's hours once the qualification becomes a language). On update the deciding
     * fields the input leaves out are read from the record, and written back unchanged, so that
     * the validator sees them too; so are both sides of a cascade, when one of them is written.
     *
     * @param array<string, mixed> $values denormalized
     *
     * @return array<string, mixed>
     */
    private function applyConditions(ObjectDefinitionDto $object, array $values, ?string $recordId): array
    {
        // The fields the rules read: the deciding fields of the conditions, and both sides of a
        // cascade (region, province, municipality) as soon as one side is written.
        $deciding = [];
        foreach ($object->fields as $name => $field) {
            if (null !== $field->condition) {
                $deciding[$field->condition->field] = true;
            }
            $dependsOn = $field->relation()?->dependsOn;
            if (null !== $dependsOn && (\array_key_exists($name, $values) || \array_key_exists($dependsOn, $values))) {
                $deciding[$name] = true;
                $deciding[$dependsOn] = true;
            }
        }
        if ([] === $deciding) {
            return $values;
        }

        if (null !== $recordId && [] !== array_diff_key($deciding, $values)) {
            $current = $this->store->find($object, $recordId)->values ?? [];
            foreach (array_keys(array_diff_key($deciding, $values)) as $name) {
                $values[$name] = $current[$name] ?? null;
            }
        }
        foreach ($object->fields as $name => $field) {
            if (!$field->appliesTo($values)) {
                $values[$name] = null;
            }
        }

        return $values;
    }

    /**
     * A change making a condition empty a field the user may not write is an indirect write of
     * it: refused, on the deciding field, which the user changes. Only on update (a new record
     * has no value to lose), only for a field that applied before (one that did not holds no
     * value), and only when the field is not among the input's values (the user's are checked
     * already, a workflow's may set any field). Whether the field holds a value is not asked:
     * the answer would tell a value the user may not read.
     *
     * @param array<string, mixed> $values denormalized, after the conditions
     *
     * @return array<string, list<Message>> errors by deciding field
     */
    private function emptiedByConditions(ObjectDefinitionDto $object, RecordInput $input, array $values, ?string $recordId): array
    {
        if (null === $recordId) {
            return [];
        }
        $emptied = [];
        foreach ($object->fields as $name => $field) {
            if (null !== $field->condition && !$input->has($name) && !$field->appliesTo($values) && !$this->fields->canWrite($object, $field, false)) {
                $emptied[$name] = [$field, $field->condition->field];
            }
        }
        if ([] === $emptied) {
            return [];
        }
        $current = $this->store->find($object, $recordId)->values ?? [];
        $errors = [];
        foreach ($emptied as [$field, $deciding]) {
            if ($field->appliesTo($current)) {
                $errors[$deciding] = [new Message('record.value.empties_restricted', 'This change would empty a field you may not change.')];
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $values valid values
     *
     * @return array<string, mixed> the values as the columns store them
     */
    private function stored(ObjectDefinitionDto $object, array $values): array
    {
        foreach ($values as $name => $value) {
            $field = $object->field($name);
            $values[$name] = $this->fieldTypes->get($field->type)->toStorage($value, $field->settings);
        }

        return $values;
    }

    /**
     * The values stored in columns: a many-to-many field and a file list have none.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function columns(ObjectDefinitionDto $object, array $values): array
    {
        return array_filter($values, static fn (string $name): bool => $object->field($name)->storesColumn(), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Writes the links of the many-to-many fields (the junction rows of those going through
     * one) and the files of the file lists among $values; a field left out keeps them, a null
     * or empty one loses them all.
     *
     * @param array<string, mixed> $values stored values (a file list is a list of file ids)
     */
    private function writeLinks(ObjectDefinitionDto $object, string $id, array $values, \DateTimeImmutable $now): void
    {
        foreach ($values as $name => $value) {
            $field = $object->field($name);
            $ids = \is_array($value) ? array_values(array_filter($value, \is_string(...))) : [];
            if (null !== $field->fileList()) {
                $this->store->replaceFiles($object, $field, $id, $ids);
                continue;
            }
            $manyToMany = $field->manyToMany();
            if (null === $manyToMany) {
                continue;
            }
            if ($manyToMany->goesThrough()) {
                $this->writeRows($object, $name, $manyToMany, $id, \is_array($value) ? $value : []);
                continue;
            }
            $this->store->replaceLinks($object, $field, $id, $ids, $now);
        }
    }

    /**
     * Checks the rows of the fields going through a junction object, each one as a record of
     * the junction; the record itself is not there yet, so its own field is left out. The
     * unique set of the junction would refuse a target twice when the rows are written: the
     * error is given here instead, on the row.
     *
     * @param array<string, mixed> $values denormalized
     *
     * @return array<string, list<string|Message>> keyed by field, row and junction field
     */
    private function checkRows(ObjectDefinitionDto $object, array $values, ?string $recordId): array
    {
        $errors = [];
        foreach ($values as $name => $rows) {
            $settings = $object->field($name)->manyToMany();
            if (null === $settings || !$settings->goesThrough() || !\is_array($rows)) {
                continue;
            }
            [$junction, $source, $target] = $this->junction($settings);
            $existing = null === $recordId ? [] : $this->store->referencingIds($junction, $junction->field($source), $recordId);
            $linked = [];
            foreach ($rows as $key => $row) {
                $path = $name.'.'.$key;
                if (!\is_array($row)) {
                    continue;
                }
                $rowId = \is_string($row['id'] ?? null) ? $row['id'] : null;
                $row = self::rowValues($row);
                if (null !== $rowId && !\in_array($rowId, $existing, true)) {
                    $errors[$path][] = new Message('record.value.unknown_row', 'This row does not belong to the record.');
                    continue;
                }
                if (\array_key_exists($source, $row)) {
                    $errors[$path.'.'.$source][] = new Message('record.value.set_by_record', 'This field is set by the record.');
                    unset($row[$source]);
                }
                foreach ($this->check(new RecordInput($junction->name, $row), $rowId) as $field => $messages) {
                    if ($field !== $source) {
                        $errors[RecordValidationFailed::GLOBAL_ERRORS === $field ? $path : $path.'.'.$field] = $messages;
                    }
                }
                // A row updating its record without naming the target keeps the stored one.
                $targetId = \array_key_exists($target, $row) ? $row[$target] : (null === $rowId ? null : $this->store->find($junction, $rowId)?->get($target));
                // An integer key may come as an int (the form's choice).
                $targetId = KeyType::fromDatabase($targetId);
                if (null !== $targetId && '' !== trim($targetId)) {
                    $targetId = strtolower(trim($targetId));
                    if (isset($linked[$targetId])) {
                        $errors[$path.'.'.$target][] = new Message('record.value.linked_twice', 'This record is already linked.');
                    }
                    $linked[$targetId] = true;
                }
            }
        }

        return $errors;
    }

    /**
     * Writes the rows of a field going through a junction object: the records of the junction
     * missing from the rows are deleted first (a row added back may reuse the target of a
     * removed one), then each row updates its record or creates one pointing at the record.
     *
     * @param array<mixed> $rows checked by checkRows()
     *
     * @throws RecordValidationFailed a conflict the check could not see (a concurrent write), or
     *                                a junction record that cannot be deleted
     */
    private function writeRows(ObjectDefinitionDto $object, string $name, ManyToManySettings $settings, string $id, array $rows): void
    {
        [$junction, $source] = $this->junction($settings);
        $kept = [];
        foreach ($rows as $row) {
            if (\is_array($row) && \is_string($row['id'] ?? null)) {
                $kept[] = $row['id'];
            }
        }
        foreach (array_diff($this->store->referencingIds($junction, $junction->field($source), $id), $kept) as $removed) {
            try {
                $this->delete($junction->name, $removed);
            } catch (RecordDeleteRestricted $e) {
                throw new RecordValidationFailed($object->name, [$name => [$e->text()]]);
            }
        }
        foreach ($rows as $key => $row) {
            if (!\is_array($row)) {
                continue;
            }
            $rowId = \is_string($row['id'] ?? null) ? $row['id'] : null;
            $row = self::rowValues($row);
            unset($row[$source]);
            try {
                null === $rowId
                    ? $this->create(new RecordInput($junction->name, [$source => $id] + $row))
                    : $this->update($rowId, new RecordInput($junction->name, $row));
            } catch (RecordValidationFailed $e) {
                $errors = [];
                foreach ($e->errors as $field => $messages) {
                    $errors[RecordValidationFailed::GLOBAL_ERRORS === $field ? $name.'.'.$key : $name.'.'.$key.'.'.$field] = $messages;
                }
                throw new RecordValidationFailed($object->name, $errors);
            }
        }
    }

    /**
     * The values of a row: its junction fields, without its "id".
     *
     * @param array<mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function rowValues(array $row): array
    {
        $values = [];
        foreach ($row as $key => $value) {
            if (\is_string($key) && 'id' !== $key) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * The fields a new record's input gives a value: those the user writes. False is a value
     * (an unticked box): a form sends none for a field it doesn't offer (disabled), so a false
     * for a field out of the role's list is the user's, and refused.
     *
     * @return list<string>
     */
    private static function given(RecordInput $input): array
    {
        return array_keys(array_filter($input->values, static fn (mixed $value): bool => null !== $value && '' !== $value && [] !== $value));
    }

    /**
     * The fields of the input whose value differs from the stored one: those the user changes.
     * A form sends every field it shows, changed or not.
     *
     * @param array<string, mixed> $values the input's values, denormalized
     *
     * @return list<string>
     */
    private static function changed(RecordInput $input, array $values, RecordOutput $before): array
    {
        $changed = [];
        foreach ($values as $name => $value) {
            if ($input->has($name) && !self::same($value, $before->values[$name] ?? null)) {
                $changed[] = $name;
            }
        }

        return $changed;
    }

    /**
     * Strict, as what isn't the same is written: a text compares as text ("1.0" is no "1"), a
     * list item by item. Only a number read back as another kind of number (a decimal column's
     * text against a float given) compares as a number, and moments by their instant. Anything
     * else counts as a change: checked, never let through.
     */
    private static function same(mixed $a, mixed $b): bool
    {
        if ($a instanceof \DateTimeInterface && $b instanceof \DateTimeInterface) {
            return $a == $b;
        }
        $number = static fn (mixed $value): bool => \is_int($value) || \is_float($value);
        if (($number($a) || $number($b)) && is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private function readScope(ObjectDefinitionDto $object): RecordScope
    {
        return $this->fields->scope($object, RecordAction::Read);
    }

    /**
     * The record as it leaves the manager for whoever asked: the fields they may not read left
     * out (FieldAccess), its junction rows' too. Inside, the manager works on whole records: the
     * conditions, the validation and the workflows run after a write need every value.
     */
    private function visible(ObjectDefinitionDto $object, RecordOutput $record): RecordOutput
    {
        $record = $this->fields->readable($object, $record);
        if ([] === $record->rows) {
            return $record;
        }
        $rows = [];
        foreach ($record->rows as $name => $list) {
            $settings = $object->field($name)->manyToMany();
            $junction = null === $settings ? null : $this->junction($settings)[0];
            $rows[$name] = null === $junction ? $list : array_map(fn (RecordOutput $row): RecordOutput => $this->fields->readable($junction, $row), $list);
        }

        return $record->withRows($rows);
    }

    /**
     * A filter, a sort or a lookup by value on a field the user may not read is refused, as the
     * grid refuses it: which records come back would tell its values by elimination, although
     * the records themselves leave it out.
     *
     * @param list<string> $fieldNames "id" and unknown names are the store's to judge
     */
    private function assertReadable(ObjectDefinitionDto $object, array $fieldNames): void
    {
        foreach ($fieldNames as $name) {
            if ($object->hasField($name) && !$this->fields->canRead($object, $object->field($name))) {
                throw new InvalidRecordSearch(\sprintf('Field "%s" of "%s" cannot be read.', $name, $object->name));
            }
        }
    }

    /**
     * assertReadable() for what may name a field of a related record: the relation, on the object,
     * and the field, on the object it points at. Which of its records they may read is the store's
     * to apply, as for the object's own.
     *
     * @param list<RecordFilter|RecordGrouping> $paths
     *
     * @throws InvalidRecordSearch
     */
    private function assertPathsReadable(ObjectDefinitionDto $object, array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertReadable($object, [$path->via ?? $path->field]);
            $target = null === $path->via || !$object->hasField($path->via) ? null : $object->field($path->via)->relation()?->target;
            if (null !== $target && $this->metadata->hasObject($target)) {
                $this->assertReadable($this->metadata->getObject($target), [$path->field]);
            }
        }
    }

    /**
     * A user's input naming a field they may not write is refused, before any workflow adds its
     * own values (which a workflow run before the write may set on any field).
     *
     * @throws RecordValidationFailed
     */
    private function assertWritable(ObjectDefinitionDto $object, RecordInput $input): void
    {
        $errors = $this->fields->writeErrors($object, $input);
        if ([] !== $errors) {
            throw new RecordValidationFailed($object->name, $errors);
        }
    }

    /**
     * The rows of the fields going through a junction object, for a record read by itself.
     */
    private function withRows(ObjectDefinitionDto $object, RecordOutput $record): RecordOutput
    {
        $rows = [];
        foreach ($object->fields as $name => $field) {
            $settings = $field->manyToMany();
            if (null === $settings || !$settings->goesThrough()) {
                continue;
            }
            [$junction, $source] = $this->junction($settings);
            $rows[$name] = [];
            // The store lists the newest first.
            foreach (array_reverse($this->store->referencingIds($junction, $junction->field($source), $record->id)) as $rowId) {
                $row = $this->store->find($junction, $rowId);
                if (null !== $row) {
                    $rows[$name][] = $row;
                }
            }
        }

        return [] === $rows ? $record : $record->withRows($rows);
    }

    /**
     * The relation fields of junction objects that a many-to-many field goes through, as
     * "<junction>.<field>".
     *
     * @return array<string, true>
     */
    private function junctionSides(): array
    {
        $sides = [];
        foreach ($this->metadata->allObjects() as $object) {
            foreach ($object->fields as $field) {
                $settings = $field->manyToMany();
                if (null !== $settings && $settings->goesThrough()) {
                    $sides[$settings->through.'.'.$settings->throughSource] = true;
                    $sides[$settings->through.'.'.$settings->throughTarget] = true;
                }
            }
        }

        return $sides;
    }

    /**
     * @return array{ObjectDefinitionDto, string, string} the junction object, its field pointing at the record, its field pointing at the target
     */
    private function junction(ManyToManySettings $settings): array
    {
        return [$this->metadata->getObject((string) $settings->through), (string) $settings->throughSource, (string) $settings->throughTarget];
    }

    /**
     * The ids given to a file field must be files the record holds already, one file or a list:
     * a request must not attach somebody else's file by its id (uploads are new files, always
     * accepted). A new record holds none.
     *
     * @param array<string, mixed> $values denormalized
     *
     * @return array<string, list<string|Message>> errors by field
     */
    private function checkHeldFiles(ObjectDefinitionDto $object, array $values, ?string $recordId): array
    {
        $given = [];
        foreach ($values as $name => $value) {
            if (FileListSettings::FIELD_TYPE !== $object->field($name)->type) {
                continue;
            }
            $ids = array_map(strtolower(...), array_values(array_filter(\is_array($value) ? $value : [$value], \is_string(...))));
            if ([] !== $ids) {
                $given[$name] = $ids;
            }
        }
        if ([] === $given) {
            return [];
        }

        $held = null !== $recordId ? ($this->store->find($object, $recordId)->values ?? []) : [];
        $errors = [];
        foreach ($given as $name => $ids) {
            $current = $held[$name] ?? null;
            $current = array_map(strtolower(...), array_filter(\is_array($current) ? $current : [$current], \is_string(...)));
            if ([] !== array_diff($ids, $current)) {
                $errors[$name][] = null !== $object->field($name)->fileList() ? new Message('record.value.foreign_file', 'One of the files is not a file of this record.') : new Message('record.value.foreign_single_file', 'This file is not the file of this record.');
            }
        }

        return $errors;
    }

    /**
     * Runs a write; a unique index violation that slipped past validation (concurrent
     * write) is reported on the offending fields, found by validating again.
     *
     * @template T
     *
     * @param array<string, mixed> $values the values as validated (not as stored), to validate them again
     * @param callable(): T        $write
     *
     * @return T
     */
    private function write(ObjectDefinitionDto $object, array $values, ?string $recordId, callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueValueConflict) {
            $errors = $this->validator->validate($object, $values, $recordId);

            throw new RecordValidationFailed($object->name, [] !== $errors ? $errors : [RecordValidationFailed::GLOBAL_ERRORS => [new Message('record.value.conflict', 'This record conflicts with an existing one, please try again.')]]);
        }
    }

    /**
     * Restrict rules are all checked before anything changes; cascades recurse, and
     * $visited stops cycles (a record pointing at itself, or two records at each other).
     *
     * @param array<string, true> $visited
     */
    private function deleteWithRules(ObjectDefinitionDto $object, string $id, \DateTimeImmutable $now, array &$visited): void
    {
        $key = $object->name.':'.$id;
        if (isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;

        $references = $this->metadata->incomingRelations($object->name);
        // A many-to-many field going through a junction object has no rule of its own: the
        // relation fields of the junction object, among $references, carry them.
        $links = array_filter(
            $this->metadata->incomingManyToMany($object->name),
            static fn ($link): bool => !$link->settings->goesThrough(),
        );
        foreach ($references as $reference) {
            if (OnDelete::Restrict === $reference->settings->onDelete
                && 0 < $count = $this->store->countReferencing($reference->object, $reference->field, $id)) {
                throw RecordDeleteRestricted::referencedBy($count, $reference->inverseLabel());
            }
        }
        foreach ($links as $link) {
            if (ManyToManyOnDelete::Restrict === $link->settings->onDelete
                && 0 < $count = $this->store->countReferencing($link->object, $link->field, $id)) {
                throw RecordDeleteRestricted::referencedBy($count, $link->inverseLabel());
            }
        }

        $current = $this->store->find($object, $id) ?? throw RecordNotFound::withId($object->name, $id);
        $current = $this->withRows($object, $current);
        // What the delete changes elsewhere is its activity's "cascade", named by the record, as
        // labelled before it goes: from the row read whole, not the lookup, which reads the
        // deleting user's scope (a cascade can reach a record out of it).
        $cascades = [] !== array_filter($references, static fn ($reference): bool => OnDelete::Restrict !== $reference->settings->onDelete)
            || [] !== array_filter($links, static fn ($link): bool => ManyToManyOnDelete::Unlink === $link->settings->onDelete);
        $cascade = $cascades ? new RecordActivitySource(RecordActivityPath::Cascade, $object->name.':'.$id, $this->labels->of($object, $current)) : null;
        $this->beforeWrite($object, RecordWriteAction::Delete, $id, new RecordInput($object->name, []), $current);
        if (!$this->store->softDelete($object, $id, $now)) {
            throw RecordNotFound::withId($object->name, $id);
        }
        $this->activity->deleted($object, $id);
        $this->afterWrite($object, RecordWriteAction::Delete, $current, null);

        if (null === $cascade) {
            return;
        }
        $this->activitySources->within($cascade, function () use ($references, $links, $id, $now, &$visited): void {
            foreach ($references as $reference) {
                match ($reference->settings->onDelete) {
                    OnDelete::SetNull => $this->clearReferences($reference->object, $reference->field, $id, $now),
                    OnDelete::Cascade => array_map(
                        fn (string $referencingId) => $this->deleteWithRules($reference->object, $referencingId, $now, $visited),
                        $this->store->referencingIds($reference->object, $reference->field, $id),
                    ),
                    OnDelete::Restrict => null,
                };
            }
            // No cascade here: deleting a tag never deletes the contacts it was linked to.
            foreach ($links as $link) {
                if (ManyToManyOnDelete::Unlink === $link->settings->onDelete) {
                    $this->clearReferences($link->object, $link->field, $id, $now);
                }
            }
        });
    }

    /**
     * Empties a relation, or removes many-to-many links, pointing at a record deleted: in one
     * statement, each record touched a line of its activity.
     */
    private function clearReferences(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $id, \DateTimeImmutable $now): void
    {
        $ids = $this->store->referencingIds($object, $field, $id);
        if ([] === $ids) {
            return;
        }
        $this->store->clearReferences($object, $field, $id, $now);
        $this->activity->cleared($object, $field, $ids, $id);
    }

    /**
     * Raises RecordWriting, unless the scope says no: the values as the listeners left them, or
     * the write refused with the message of the first refusal.
     *
     * @throws RecordValidationFailed a create or an update refused
     * @throws RecordDeleteRestricted a delete refused
     */
    private function beforeWrite(ObjectDefinitionDto $object, RecordWriteAction $action, ?string $id, RecordInput $input, ?RecordOutput $current): RecordInput
    {
        if (!$this->scope->emitsEvents()) {
            return $input;
        }
        $event = $this->events->dispatch(new RecordWriting($object->name, $action, $id, $input->values, $current, $this->scope->origin(), $this->transitions->of($object->name, $id)));
        if (null !== $refusal = $event->refusal()) {
            throw RecordWriteAction::Delete === $action ? RecordDeleteRestricted::refused($refusal) : new RecordValidationFailed($object->name, [RecordValidationFailed::GLOBAL_ERRORS => [$refusal]]);
        }

        return new RecordInput($object->name, $event->values());
    }

    /**
     * Raises RecordWritten once the outermost transaction committed, unless the scope says no.
     */
    private function afterWrite(ObjectDefinitionDto $object, RecordWriteAction $action, RecordOutput $record, ?RecordOutput $before): void
    {
        if (!$this->scope->emitsEvents()) {
            return;
        }
        $changed = null === $before
            ? array_keys($object->fields)
            : array_values(array_filter(array_keys($object->fields), static fn (string $field): bool => ($before->values[$field] ?? null) != ($record->values[$field] ?? null) || $before->rows($field) != $record->rows($field)));
        $event = new RecordWritten($object->name, $action, $record->id, $record, $before, $changed, $this->scope->origin(), $this->transitions->of($object->name, $record->id));
        $this->transactions->whenDone(function (bool $committed) use ($event): void {
            if ($committed) {
                $this->events->dispatch($event);
            }
        });
    }
}
