<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

use App\Shared\Message\Message;

/**
 * What uninstalling a package deletes, or has deleted, and what it leaves.
 */
final readonly class UninstallReport
{
    /**
     * @param list<UninstalledObject>     $objects
     * @param list<string>                $forms
     * @param list<string>                $workflows
     * @param list<string>                $dashboards
     * @param list<string>                $blocks
     * @param list<string>                $sections           of the navigation
     * @param array<string, list<string>> $roles              those that go => whom they are assigned to
     * @param list<string>                $keptRoles          those the user changed, left to the workspace
     * @param int                         $personalDashboards the members' own dashboards showing one of the objects: they stay, with tiles that show nothing
     * @param list<string>                $unneededPackages   the packages it required and no other requires: they stay
     * @param list<Message>               $refusals           why it cannot be uninstalled; none when it can
     */
    public function __construct(
        public string $name,
        public string $version,
        public array $objects,
        public array $forms,
        public array $workflows,
        public array $dashboards,
        public array $blocks,
        public array $sections,
        public array $roles,
        public array $keptRoles,
        public int $personalDashboards,
        public array $unneededPackages,
        public array $refusals,
    ) {
    }

    /**
     * What goes, items and numbers of records: the same one means that what the user confirmed is
     * still what would be deleted.
     */
    public function fingerprint(): string
    {
        $goes = [
            'version' => $this->version,
            'objects' => array_map(static fn (UninstalledObject $object): array => [$object->name, $object->records, $object->unchanged, $object->ownFields], $this->objects),
            'forms' => $this->forms,
            'workflows' => $this->workflows,
            'dashboards' => $this->dashboards,
            'blocks' => $this->blocks,
            'sections' => $this->sections,
            'roles' => array_map(static fn (string $role, array $assignees): array => [$role, $assignees], array_keys($this->roles), $this->roles),
        ];
        // In whatever order they were read.
        array_walk($goes, static function (mixed &$items): void {
            if (\is_array($items)) {
                sort($items);
            }
        });

        return hash('sha256', json_encode($goes, \JSON_THROW_ON_ERROR));
    }

    public function records(): int
    {
        return array_sum(array_map(static fn (UninstalledObject $object): int => (int) $object->records, $this->objects));
    }

    public function userRecords(): int
    {
        return array_sum(array_map(static fn (UninstalledObject $object): int => $object->userRecords(), $this->objects));
    }
}
