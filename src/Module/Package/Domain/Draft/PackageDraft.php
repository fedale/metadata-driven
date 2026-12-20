<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Draft;

/**
 * A package being written, by an assistant through the MCP server (docs/mcp.md): its files, as
 * text, by their path in the package. Its owner's only: a member (by email) or an API key.
 */
final readonly class PackageDraft
{
    /**
     * @param string                $name  the package's name, vendor/name
     * @param array<string, string> $files path => content, sorted by path
     */
    public function __construct(
        public string $id,
        public string $owner,
        public string $name,
        public array $files,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * @param array<string, string> $files
     */
    public function with(array $files, \DateTimeImmutable $at): self
    {
        ksort($files);

        return new self($this->id, $this->owner, $this->name, $files, $this->createdAt, $at);
    }

    public function size(): int
    {
        return array_sum(array_map(strlen(...), $this->files));
    }
}
