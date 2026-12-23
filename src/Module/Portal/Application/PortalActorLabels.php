<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Contract\RecordActorLabelInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A portal user in the records' history by their record ("Acme · Customer portal") instead of
 * "portal:<id>". Their record named only to whoever may read it (RecordLookupInterface labels
 * the reader's read scope only): to anyone else, "A customer portal user". An access removed
 * since leaves "A portal user, removed": its identity, and so its record, is gone.
 */
#[AutoconfigureTag(RecordActorLabelInterface::TAG)]
final class PortalActorLabels implements RecordActorLabelInterface
{
    public function __construct(
        private readonly PortalIdentityRepository $identities,
        private readonly RecordLookupInterface $lookup,
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function label(string $actor): ?string
    {
        if (!str_starts_with($actor, PortalIdentity::RBAC_PREFIX)) {
            return null;
        }
        $id = substr($actor, \strlen(PortalIdentity::RBAC_PREFIX));
        $identity = Uuid::isValid($id) ? $this->identities->find(Uuid::fromString($id)) : null;
        if (null === $identity || !$this->metadata->hasObject($identity->object)) {
            return $this->translator->trans('portal.actor.removed');
        }
        $object = $this->metadata->getObject($identity->object)->labelSingular;
        $record = $this->lookup->labels($identity->object, [$identity->recordId])[$identity->recordId] ?? null;

        return null === $record
            ? $this->translator->trans('portal.actor.unnamed', ['%object%' => $object])
            : $this->translator->trans('portal.actor.named', ['%record%' => $record, '%object%' => $object]);
    }
}
