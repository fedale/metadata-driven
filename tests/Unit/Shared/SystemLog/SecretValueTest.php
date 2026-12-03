<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\SystemLog;

use App\Shared\SystemLog\SecretValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretValueTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function secretNames(): iterable
    {
        yield 'password' => ['mail_password'];
        yield 'token' => ['api_token'];
        yield 'dsn' => ['MAILER_DSN'];
        yield 'a key' => ['totp_key'];
        yield 'a dotted key' => ['secrets.key'];
        yield 'auth' => ['basic_auth'];
    }

    #[DataProvider('secretNames')]
    public function testMasksTheValueOfASecretName(string $name): void
    {
        self::assertSame(SecretValue::MASK, SecretValue::shown($name, 'hunter2'));
    }

    public function testKeyAloneIsNoSecret(): void
    {
        self::assertFalse(SecretValue::isSecret('key'));
        self::assertSame('it', SecretValue::shown('locale', 'it'));
    }

    public function testASecretNamespaceMasksAnyOfItsKeys(): void
    {
        self::assertSame(SecretValue::MASK, SecretValue::shown(['smtp_credentials', 'user'], 'mario'));
        self::assertSame('Acme', SecretValue::shown(['branding', 'name'], 'Acme'));
    }

    public function testMasksTheCredentialsOfAUrlWhateverTheName(): void
    {
        self::assertSame('smtp://***@mail.acme.com:587', SecretValue::shown('relay', 'smtp://mario:hunter2@mail.acme.com:587'));
        self::assertSame(['https://acme.com/a@b'], SecretValue::scrubbed(['https://acme.com/a@b']));
    }

    public function testKeepsNull(): void
    {
        self::assertNull(SecretValue::shown('mail_password', null));
    }
}
