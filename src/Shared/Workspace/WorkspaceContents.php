<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * What a workspace holds, counted: what a reset would empty, shown before it is confirmed.
 */
final readonly class WorkspaceContents
{
    public function __construct(
        public int $objects,
        public int $records,
        public int $forms,
        public int $views,
        public int $roles,
        public int $workflows,
        public int $packages,
        public int $files,
        public int $apiKeys,
    ) {
    }

    /**
     * @return array<string, int> by name, in the order they are shown
     */
    public function toArray(): array
    {
        return [
            'objects' => $this->objects,
            'records' => $this->records,
            'forms' => $this->forms,
            'views' => $this->views,
            'roles' => $this->roles,
            'workflows' => $this->workflows,
            'packages' => $this->packages,
            'files' => $this->files,
            'api_keys' => $this->apiKeys,
        ];
    }
}
