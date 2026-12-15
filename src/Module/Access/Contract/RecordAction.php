<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * What a user may do with the records of an object; one permission per object and action.
 */
enum RecordAction: string
{
    /** List, open, search, export, and pick them in a relation. */
    case Read = 'read';
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
    /**
     * Share them with others. Only the permission so far: it can be given on a role's page, and
     * no feature checks it yet.
     */
    case Share = 'share';

    /**
     * The actions on the data itself, without sharing: what writing a many-to-many's rows needs
     * on its junction, and what the package format's roles name (read, create, update, delete).
     *
     * @return list<self>
     */
    public static function data(): array
    {
        return [self::Read, self::Create, self::Update, self::Delete];
    }
}
