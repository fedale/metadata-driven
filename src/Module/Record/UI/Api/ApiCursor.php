<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * A page's cursor (meta.next), opaque to the client: the last record's id, for the object and
 * the sort it was read in, signed. Only a cursor this API gave is taken: a record id of the
 * client's choosing (a deleted record's) would tell where its sort value falls. Records written
 * between two pages neither shift nor repeat the others (RecordFinderInterface::search(), $after).
 */
final readonly class ApiCursor
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private string $secret,
    ) {
    }

    public function encode(string $object, string $id, ?string $sort): string
    {
        $payload = self::base64(json_encode([$object, $id, $sort], \JSON_THROW_ON_ERROR));

        return $payload.'.'.$this->signature($payload);
    }

    /**
     * The record id the cursor starts after.
     *
     * @throws BadRequestHttpException not a cursor of this API, or one of another object or sort
     */
    public function decode(string $cursor, string $object, ?string $sort): string
    {
        [$payload, $signature] = explode('.', $cursor, 2) + ['', ''];
        $json = hash_equals($this->signature($payload), $signature) ? base64_decode(strtr($payload, '-_', '+/'), true) : false;
        $data = false === $json ? null : json_decode($json, true);
        if (!\is_array($data) || !\is_string($data[1] ?? null) || $object !== ($data[0] ?? null)) {
            throw new BadRequestHttpException('The cursor "after" is not one this API gave for these records.');
        }
        if (($data[2] ?? null) !== $sort) {
            throw new BadRequestHttpException('The cursor "after" was given for another sort: keep the sort of the first page.');
        }

        return $data[1];
    }

    private function signature(string $payload): string
    {
        return self::base64(hash_hmac('sha256', 'api-cursor|'.$payload, $this->secret, true));
    }

    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
