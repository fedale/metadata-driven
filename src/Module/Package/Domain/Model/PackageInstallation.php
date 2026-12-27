<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Model;

use Symfony\Component\Uid\Uuid;

/**
 * A package installed on this instance: which version, from where, and its documents as they
 * were installed. That snapshot is the base an upgrade compares the new version and the local
 * changes against.
 */
class PackageInstallation
{
    private ?\DateTimeImmutable $upgradedAt = null;

    /** @var array<string, array<string, array{id: string, prints: array<string, string>}>>|null */
    private ?array $samples = null;

    /**
     * @param array<string, mixed> $snapshot the documents, by path, each as {kind, id, spec}
     */
    public function __construct(
        private Uuid $id,
        private string $name,
        private string $version,
        /** The directory, archive or index it came from. */
        private string $source,
        private array $snapshot,
        private \DateTimeImmutable $installedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $snapshot the documents as now installed: the next upgrade's base
     */
    public function upgradeTo(string $version, string $source, array $snapshot): void
    {
        $this->version = $version;
        $this->source = $source;
        $this->snapshot = $snapshot;
        $this->upgradedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSnapshot(): array
    {
        return $this->snapshot;
    }

    /**
     * The package's sample records loaded here (SampleRecords), by object id and key: apart from the
     * snapshot, which an upgrade writes again from a version that may have others. Null: none.
     *
     * @return array<string, array<string, array{id: string, prints: array<string, string>}>>|null
     */
    public function getSamples(): ?array
    {
        return $this->samples;
    }

    /**
     * @param array<string, array<string, array{id: string, prints: array<string, string>}>>|null $samples
     */
    public function setSamples(?array $samples): void
    {
        $this->samples = [] === $samples ? null : $samples;
    }

    public function getInstalledAt(): \DateTimeImmutable
    {
        return $this->installedAt;
    }

    public function getUpgradedAt(): ?\DateTimeImmutable
    {
        return $this->upgradedAt;
    }
}
