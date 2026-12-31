<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Exception;

use App\Shared\Message\Message;

/**
 * The deleted record cannot come back: it points at a record deleted since, another record took its
 * values, or the user's role may not.
 *
 * getMessage() is the English text; text() the same for a page, in the user's language (see
 * MessageTranslator).
 */
final class RecordRestoreRefused extends \DomainException
{
    private function __construct(
        private readonly Message $text,
    ) {
        parent::__construct((string) $text);
    }

    /**
     * @param string|null $label the deleted record it points at; null when the user may not see it
     */
    public static function pointsAtDeleted(string $fieldLabel, ?string $label): self
    {
        return new self(null === $label
            ? new Message('record.restore_target_hidden', 'This record cannot come back: its %field% is deleted too. Bring that back first.', ['field' => $fieldLabel])
            : new Message('record.restore_target', 'This record cannot come back: its %field%, %label%, is deleted too. Bring that back first.', ['field' => $fieldLabel, 'label' => $label]));
    }

    /**
     * It points at a deleted record through a field the user may not read: neither is named.
     */
    public static function pointsAtHidden(): self
    {
        return new self(new Message('record.restore_needs_hidden', 'This record cannot come back: another record it needs, which you may not see, is deleted too.'));
    }

    public static function valuesTaken(): self
    {
        return new self(new Message('record.restore_conflict', 'This record cannot come back: another record now has the values only one may have.'));
    }

    public static function byPolicy(): self
    {
        return new self(new Message('record.restore_policy', 'Your role may not bring this record back.'));
    }

    public function text(): Message
    {
        return $this->text;
    }
}
