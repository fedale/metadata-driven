<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\File\Contract\Dto\StoredFile;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Record\Domain\Repository\FileReferences;

/**
 * The files of the records whoever reads now may download: those a record they may read holds,
 * through a field they may read (a file field restricted for reading restricts its downloads,
 * docs/internal/field-permissions-plan.md, decision 8). The pages' downloads and the API's.
 */
final readonly class ReadableFiles
{
    public function __construct(
        private FileStorageInterface $files,
        private FileReferences $references,
        private AccessCheckerInterface $access,
        private FieldAccess $fieldAccess,
    ) {
    }

    /**
     * Null for a file no one may read here, the same as an unknown one: its existence is not told.
     */
    public function find(string $id): ?StoredFile
    {
        $file = $this->files->find($id);
        $readable = null !== $file && array_any(
            $this->references->fieldsHolding($id),
            fn (array $holding): bool => $this->access->canRecords($holding[0]->name, RecordAction::Read) && $this->fieldAccess->canRead($holding[0], $holding[1]),
        );

        return $readable ? $file : null;
    }
}
