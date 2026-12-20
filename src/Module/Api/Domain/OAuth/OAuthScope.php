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
