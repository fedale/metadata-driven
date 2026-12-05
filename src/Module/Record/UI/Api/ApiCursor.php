<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A page's cursor (meta.next), opaque to the client: the last record's id, and the sort it was
 * read in, so that it is not used with another one. Records written between two pages neither
 * shift nor repeat the others (RecordFinderInterface::search(), $after).
 */
final class ApiCursor
{
    public static function encode(string $id, ?string $sort): string
    {
        return rtrim(strtr(base64_encode(json_encode(['id' => $id, 'sort' => $sort], \JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * The record id the cursor starts after.
     *
     * @throws BadRequestHttpException not a cursor of this API, or one of another sort
     */
    public static function decode(string $cursor, ?string $sort): string
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = false === $json ? null : json_decode($json, true);
        if (!\is_array($data) || !\is_string($data['id'] ?? null) || !\array_key_exists('sort', $data)) {
            throw new BadRequestHttpException('The cursor "after" is not one this API gave.');
        }
        if ($data['sort'] !== $sort) {
            throw new BadRequestHttpException('The cursor "after" was given for another sort: keep the sort of the first page.');
        }

        return $data['id'];
    }
}
