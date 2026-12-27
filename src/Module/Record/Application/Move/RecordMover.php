<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Move;

use App\Module\FieldType\Contract\Dto\StatusMachine;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\State\StateGuard;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Dto\TransitionOption;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\Exception\TransitionRefused;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\RecordTransitionsInterface;
use App\Module\Record\Domain\Repository\RecordStore;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;

/**
 * Moves a record from a lane of a board to another: its select takes the value of the lane, its
 * status the transition that leads there. An update as any other, through the record manager (its
 * permissions, workflows and history), made only if the record is still in the lane it was
 * dragged from.
 */
final class RecordMover
{
    public function __construct(
        private readonly RecordFinderInterface $finder,
        private readonly RecordManagerInterface $records,
        private readonly RecordTransitionsInterface $transitions,
        private readonly RecordStore $store,
        private readonly TransactionRunner $transactions,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly FieldAccess $access,
    ) {
    }

    /**
     * The record, still in the lane.
     *
     * @throws RecordOutOfDate
     */
    public function record(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $id, string $from): RecordOutput
    {
        $record = $this->finder->find($object->name, $id);
        if (null === $record || $record->get($field->name) !== $from) {
            throw new RecordOutOfDate(\sprintf('Record "%s" of "%s" is not in "%s".', $id, $object->name, $from));
        }

        return $record;
    }

    /**
     * The transitions the user may take from the record's state to that of the lane: none for a
     * select, which takes any value; more than one when they have to choose.
     *
     * @return list<TransitionOption>
     *
     * @throws RecordValidationFailed a status with no way there
     */
    public function transitions(ObjectDefinitionDto $object, FieldDefinitionDto $field, RecordOutput $record, string $to): array
    {
        if (StateGuard::FIELD_TYPE !== $field->type) {
            return [];
        }
        $options = array_values(array_filter(
            $this->transitions->available($object->name, $record),
            static fn (TransitionOption $option): bool => $option->field === $field->name && $option->to === $to,
        ));
        if ([] === $options) {
            $states = StatusMachine::fromSettings($field->settings)->states;
            $from = $record->get($field->name);
            $from = \is_string($from) ? $from : '';
            throw new RecordValidationFailed($object->name, [$field->name => [new Message('record.move.no_transition', 'You cannot move it from "%from%" to "%to%".', ['from' => $states[$from] ?? $from, 'to' => $states[$to] ?? $to])]]);
        }

        return $options;
    }

    /**
     * The fields the record needs in the new lane and does not have: required, by a condition
     * the given values meet, and empty. An update is checked on the values it carries only, so
     * nothing else would ask for them. A field the user may not fill in is not asked, as their
     * form of the record does not.
     *
     * @param array<string, mixed> $values the lane's field and what the user filled in already
     *
     * @return list<string>
     */
    public function missing(ObjectDefinitionDto $object, RecordOutput $record, array $values): array
    {
        $after = [...$record->values, ...$values];
        $missing = [];
        foreach ($object->fields as $name => $field) {
            if (!$field->isRequired || null === $field->condition || !\array_key_exists($field->condition->field, $values) || \array_key_exists($name, $values)) {
                continue;
            }
            if (\in_array($after[$name] ?? null, [null, '', []], true) && $field->appliesTo($after) && $this->canFillIn($object, $field)) {
                $missing[] = (string) $name;
            }
        }

        return $missing;
    }

    /**
     * Whether a move may ask the user for the field: one they may read and write, and input at
     * all (neither computed nor changed by transitions).
     */
    public function canFillIn(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool
    {
        $options = $this->fieldTypes->get($field->type)->widget($field->settings)->options;

        return true !== ($options['computed'] ?? false) && true !== ($options['locked'] ?? false)
            && $this->access->canRead($object, $field) && $this->access->canWrite($object, $field, false);
    }

    /**
     * @param array<string, mixed> $values     other fields to write with it
     * @param string|null          $transition the one that leads there, for a status
     *
     * @throws RecordOutOfDate
     * @throws RecordValidationFailed
     * @throws TransitionRefused
     */
    public function move(ObjectDefinitionDto $object, FieldDefinitionDto $field, RecordOutput $record, string $to, array $values = [], ?string $transition = null): void
    {
        $from = $record->get($field->name);
        $this->transactions->run(function () use ($object, $field, $record, $from, $to, $values, $transition): void {
            // Locked until the write is done: of two people moving it at once, one is told.
            if ($this->store->lockedValue($object, $record->id, $field) !== $from) {
                throw new RecordOutOfDate(\sprintf('Record "%s" of "%s" was moved meanwhile.', $record->id, $object->name));
            }
            try {
                if (null !== $transition) {
                    $this->transitions->apply($object->name, $record->id, $field->name, $transition, values: $values);
                } else {
                    $this->records->update($record->id, new RecordInput($object->name, [$field->name => $to] + $values));
                }
            } catch (RecordNotFound $e) {
                throw new RecordOutOfDate($e->getMessage(), 0, $e);
            }
        });
    }
}
