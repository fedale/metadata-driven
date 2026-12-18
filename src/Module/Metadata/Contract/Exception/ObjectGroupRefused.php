<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Exception;

use App\Shared\Message\Message;

/**
 * A change of the groups of objects breaks one of their rules.
 */
final class ObjectGroupRefused extends MetadataException
{
    public static function noGroup(string $id): self
    {
        return new self(new Message('metadata.object_group.no_group', 'There is no group of objects "%id%".', ['id' => $id]));
    }

    public static function noObject(string $id): self
    {
        return new self(new Message('metadata.object_group.no_object', 'There is no object "%id%".', ['id' => $id]));
    }

    public static function alreadyThere(string $object, string $group): self
    {
        return new self(new Message('metadata.object_group.already_there', 'Object "%object%" is in group "%group%" already.', ['object' => $object, 'group' => $group]));
    }

    public static function notThere(string $object, string $group): self
    {
        return new self(new Message('metadata.object_group.not_there', 'Object "%object%" is not in group "%group%".', ['object' => $object, 'group' => $group]));
    }
}
