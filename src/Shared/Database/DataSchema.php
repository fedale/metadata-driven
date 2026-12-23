<?php

declare(strict_types=1);

namespace App\Shared\Database;

/**
 * The naming of what lives in a workspace's data schema, the PostgreSQL schema holding the record
 * tables generated from its metadata, next to the tables of its roles (SYSTEM_TABLES). Each workspace has one, named by core.workspace.data_schema
 * ({@see \App\Shared\Workspace\CurrentWorkspace::dataSchema()}): "data_" and the last 12 digits of its id.
 * Static tables live in the "core" schema ({@see CoreSchema}) and are managed by Doctrine migrations.
 *
 * The naming is shared by the module building the tables (Schema) and the one reading and
 * writing them (Record).
 */
final class DataSchema
{
    /**
     * The application's own tables in the schema: fedale/rbac-bundle's, the record policies and
     * the portal's (WorkspaceProvisioner creates them). Never offered as tables to make objects
     * of: whoever edits the records of such an object would edit roles, permissions or the
     * portal's passwords.
     */
    public const array SYSTEM_TABLES = ['auth_assignment', 'auth_item', 'auth_item_child', 'auth_record_policy', 'auth_role_audience', 'auth_rule', 'portal_identity', 'portal_login_field', 'portal_object', 'portal_password_link', 'portal_signup'];

    // PostgreSQL silently truncates longer identifiers.
    private const int MAX_IDENTIFIER_LENGTH = 63;
    // "l_<object>__<field>": machine names never hold "__", so no two fields share a name.
    private const string LINK_TABLE_PREFIX = 'l_';
    private const string LINK_TABLE_SEPARATOR = '__';

    /**
     * The link table of a many-to-many field, unqualified.
     *
     * @return non-empty-string
     */
    public static function linkTable(string $objectName, string $columnName): string
    {
        return self::identifier(self::LINK_TABLE_PREFIX.$objectName.self::LINK_TABLE_SEPARATOR.$columnName);
    }

    /**
     * Keeps readable names when they fit, otherwise shortens them with a stable hash.
     *
     * @return non-empty-string
     */
    public static function identifier(string $name): string
    {
        if ('' === $name) {
            throw new \LogicException('Identifiers cannot be empty.');
        }
        if (\strlen($name) <= self::MAX_IDENTIFIER_LENGTH) {
            return $name;
        }

        return substr($name, 0, self::MAX_IDENTIFIER_LENGTH - 9).'_'.substr(hash('sha256', $name), 0, 8);
    }
}
