<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Rule\Contract\Rule;

/**
 * What one action reaches of an object's records for whoever acts now (RecordScopeInterface):
 * no row, every row, or the rows a rule selects (the item rules of their roles, any of them
 * enough); and the fields, null for every field.
 */
final readonly class RecordScope
{
    /**
     * @param list<string>|null $fields
     */
    private function __construct(
        public bool $reachesRows,
        public ?Rule $rule,
        public ?array $fields,
    ) {
    }

    public static function none(): self
    {
        return new self(false, null, []);
    }

    /**
     * @param list<string>|null $fields
     */
    public static function all(?array $fields = null): self
    {
        return new self(true, null, $fields);
    }

    /**
     * @param list<string>|null $fields
     */
    public static function rows(Rule $rule, ?array $fields = null): self
    {
        return new self(true, $rule, $fields);
    }

    /** Every row: no condition to add to a query. */
    public function isUnrestricted(): bool
    {
        return $this->reachesRows && null === $this->rule;
    }

    public function allowsField(string $field): bool
    {
        return $this->reachesRows && (null === $this->fields || \in_array($field, $this->fields, true));
    }
}
