<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Portal\Contract\Dto\PortalIdentityView;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;

final readonly class PortalIdentities implements PortalIdentitiesInterface
{
    public function __construct(
        private PortalIdentityRepository $identities,
        private PortalObjects $objects,
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function active(string $identifier): ?PortalIdentityView
    {
        if (!str_starts_with($identifier, PortalIdentity::RBAC_PREFIX)) {
            return null;
        }
        $id = substr($identifier, \strlen(PortalIdentity::RBAC_PREFIX));
        $identity = Uuid::isValid($id) ? $this->identities->find(Uuid::fromString($id)) : null;
        if (null === $identity || PortalIdentityStatus::Active !== $identity->status() || null === $this->objects->find($identity->object)) {
            return null;
        }

        return new PortalIdentityView($identity->rbacId(), $identity->id->toRfc4122(), $identity->email(), $identity->object, $identity->recordId);
    }

    public function objects(): array
    {
        $objects = [];
        foreach (array_keys($this->objects->all()) as $object) {
            if ($this->metadata->hasObject($object)) {
                $objects[$object] = $this->metadata->getObject($object)->labelSingular;
            }
        }

        return $objects;
    }
}
