<?php

declare(strict_types=1);

namespace App\Module\Portal\UI;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Contract\Dto\RecordColumn;
use App\Module\Record\Contract\RecordColumnsInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Portal access column of a portal object's grids, for whoever holds admin.portal: none,
 * invited, active or deactivated, read from the identities (never stored on the record), one
 * query per page of rows.
 */
final class PortalRecordColumns implements RecordColumnsInterface
{
    private const string COLUMN = 'portal_access';

    public function __construct(
        private readonly PortalObjects $objects,
        private readonly PortalIdentityRepository $identities,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function columnsFor(string $objectName): array
    {
        if (!$this->access->holds(Permissions::PORTAL) || null === $this->objects->find($objectName)) {
            return [];
        }

        return [new RecordColumn(self::COLUMN, $this->translator->trans('portal.panel.title'))];
    }

    public function valuesFor(string $objectName, array $recordIds): array
    {
        $values = [];
        $identities = $this->identities->findByRecords($objectName, $recordIds);
        foreach ($recordIds as $id) {
            $status = isset($identities[$id]) ? $identities[$id]->status()->value : 'none';
            $values[$id] = [self::COLUMN => $this->translator->trans('portal.status.'.$status)];
        }

        return $values;
    }
}
