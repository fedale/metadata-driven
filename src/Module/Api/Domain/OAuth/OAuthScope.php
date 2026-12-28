<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * What a member lets an application do for them (docs/internal/mcp-plan.md, decision 5), always
 * within their own rights: as a personal token's scope.
 */
enum OAuthScope: string
{
    case RecordsRead = 'records:read';
    case RecordsWrite = 'records:write';
    /** Change the model (objects, fields, forms, views, navigation, roles) through the MCP server: phase 3 of docs/internal/mcp-plan.md. */
    case ModelWrite = 'model:write';
    /** Read one's messages, and write them: apart from the records, which they don't open (docs/internal/messaging-plan.md, decision 11). */
    case MessagesRead = 'messages:read';
    case MessagesWrite = 'messages:write';

    /**
     * Those an application is told of when it does not say what it needs: what an assistant asks
     * for without thinking. The messages are asked for by name only.
     *
     * @return list<string>
     */
    public static function suggested(): array
    {
        return [self::RecordsRead->value, self::RecordsWrite->value, self::ModelWrite->value];
    }

    /**
     * Any scope but the messages' reads the records.
     *
     * @param list<string> $scopes
     */
    public static function reads(array $scopes): bool
    {
        return [] !== array_intersect(self::suggested(), $scopes);
    }

    /**
     * @param list<string> $scopes
     */
    public static function readsMessages(array $scopes): bool
    {
        return \in_array(self::MessagesRead->value, $scopes, true) || self::writesMessages($scopes);
    }

    /**
     * @param list<string> $scopes
     */
    public static function writesMessages(array $scopes): bool
    {
        return \in_array(self::MessagesWrite->value, $scopes, true);
    }

    /**
     * @param list<string> $scopes
     */
    public static function writes(array $scopes): bool
    {
        return \in_array(self::RecordsWrite->value, $scopes, true);
    }

    /**
     * @param list<string> $scopes
     */
    public static function changesModel(array $scopes): bool
    {
        return \in_array(self::ModelWrite->value, $scopes, true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $scope): string => $scope->value, self::cases());
    }
}
