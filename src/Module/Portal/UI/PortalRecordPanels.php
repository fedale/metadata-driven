<?php

declare(strict_types=1);

namespace App\Module\Portal\UI;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\UI\Controller\PortalAdminController;
use App\Module\Record\Contract\Dto\RecordPanel;
use App\Module\Record\Contract\RecordPanelsInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Portal access card on the page of a portal object's record, for whoever holds
 * admin.portal (PortalAdminController serves it).
 */
final class PortalRecordPanels implements RecordPanelsInterface
{
    public function __construct(
        private readonly PortalObjects $objects,
        private readonly AccessCheckerInterface $access,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function panelsFor(string $objectName, string $recordId): array
    {
        if (!$this->access->holds(Permissions::PORTAL) || null === $this->objects->find($objectName)) {
            return [];
        }

        return [new RecordPanel(
            PortalAdminController::PANEL_ID,
            $this->translator->trans('portal.panel.title'),
            $this->urls->generate('portal_admin_record', ['object' => $objectName, 'id' => $recordId]),
        )];
    }
}
