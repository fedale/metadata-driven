<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A dashboard of the workspace, as it is kept: its machine name and the YAML it is written in
 * (docs/dashboards.md), checked when it was saved. A member's own (personal()) has no name: its id
 * stands for it, in its address too.
 */
final readonly class Dashboard
{
    /** What a name looks like: it goes in the dashboard's address, /d/<name>. */
    public const string NAME = '[a-z][a-z0-9_]*';

    public const int MAX_NAME_LENGTH = 63;

    /** The id of a member's own, never to be taken for a name: a name has no dash. */
    public const string PERSONAL = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /** What follows /d/ in an address. */
    public const string ADDRESS = '(?:'.self::NAME.'|'.self::PERSONAL.')';

    public function __construct(
        public string $id,
        public string $name,
        public string $source,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    public static function personal(string $id, string $source, \DateTimeImmutable $createdAt, \DateTimeImmutable $updatedAt): self
    {
        return new self($id, $id, $source, $createdAt, $updatedAt);
    }

    public static function isPersonal(string $address): bool
    {
        return 1 === preg_match('/^'.self::PERSONAL.'$/D', $address);
    }

    public function withSource(string $source): self
    {
        return new self($this->id, $this->name, $source, $this->createdAt, new \DateTimeImmutable());
    }

    public function named(string $name): self
    {
        return new self($this->id, $name, $this->source, $this->createdAt, new \DateTimeImmutable());
    }
}
