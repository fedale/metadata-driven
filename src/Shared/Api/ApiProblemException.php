<?php

declare(strict_types=1);

namespace App\Shared\Api;

/**
 * An /api/ error with members of its own (problem details, RFC 9457): the errors of a record's
 * fields, for instance. Rendered by the Api module's exception listener, as an HTTP exception
 * is; anywhere else, a 500 as any exception.
 */
final class ApiProblemException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $extra members besides type, title, status and detail
     */
    public function __construct(
        public readonly int $status,
        string $detail,
        public readonly array $extra = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($detail, 0, $previous);
    }
}
