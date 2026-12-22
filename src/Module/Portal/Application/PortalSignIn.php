<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Module\Record\Contract\RecordUniqueValuesInterface;

/**
 * Whose identity a value typed on a portal's sign-in names: the value looked up in each of the
 * portal object's sign-in fields (PortalObject::signInFields()). The email field through the
 * identities' own addresses, ignoring case, as the members' sign-in does; any other field in the
 * record table, exactly as stored, trimmed (a tax code typed in another case is not found).
 *
 * The lookup reads with no read scope (RecordUniqueValuesInterface): no one is signed in yet, or
 * someone of another portal is, and the answer is an identity, never a record shown. Two fields
 * naming two different identities (a username equal to another record's phone) name none: the
 * sign-in fails as for an unknown value, rather than guessing whom the person meant.
 */
final class PortalSignIn
{
    public function __construct(
        private readonly PortalObjects $objects,
        private readonly PortalIdentityRepository $identities,
        private readonly RecordUniqueValuesInterface $uniqueValues,
    ) {
    }

    public function identityFor(string $object, string $value): ?PortalIdentity
    {
        $portalObject = $this->objects->find($object);
        $value = trim($value);
        if (null === $portalObject || '' === $value) {
            return null;
        }
        $found = [];
        foreach ($portalObject->signInFields() as $field) {
            $identity = $field === $portalObject->emailField
                ? $this->identities->findByEmail($object, $value)
                : $this->byRecordField($object, $field, $value);
            if (null !== $identity) {
                $found[$identity->id->toRfc4122()] = $identity;
            }
        }

        return 1 === \count($found) ? array_values($found)[0] : null;
    }

    private function byRecordField(string $object, string $field, string $value): ?PortalIdentity
    {
        try {
            $recordId = $this->uniqueValues->idOf($object, $field, $value);
        } catch (ObjectDefinitionNotFound|\InvalidArgumentException) {
            // A field purged between two reads of the settings: it names no one.
            return null;
        }

        return null === $recordId ? null : $this->identities->findByRecord($object, $recordId);
    }
}
