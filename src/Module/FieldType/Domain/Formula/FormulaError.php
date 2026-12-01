<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula;

use App\Shared\Message\Message;

/**
 * A formula that cannot be read, or whose types do not fit. Its message is the English text, with
 * where the error is ("at 1:7": line and column, from 1); $text is the same as a Message, shown in
 * the user's language (keys under "formula." in translations/errors.<locale>.yaml).
 */
final class FormulaError extends \DomainException
{
    public function __construct(
        public readonly Message $text,
        public readonly int $formulaLine,
        public readonly int $formulaColumn,
    ) {
        parent::__construct((string) $text);
    }

    /**
     * A message whose parameters include "at", the line and column of $offset in $source.
     *
     * @param \Closure(string): Message $message given "line:column"
     */
    public static function at(string $source, int $offset, \Closure $message): self
    {
        $before = substr($source, 0, $offset);
        $line = substr_count($before, "\n") + 1;
        $lastBreak = strrpos($before, "\n");
        $column = mb_strlen(false === $lastBreak ? $before : substr($before, $lastBreak + 1)) + 1;

        return new self($message($line.':'.$column), $line, $column);
    }
}
