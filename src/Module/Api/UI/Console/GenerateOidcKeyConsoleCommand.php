<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Console;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A new OpenID Connect signing key (docs/api.md#openid-connect): an RSA private key in PEM,
 * written to a file only its owner reads, or printed. Rotating, it is published first
 * (OIDC_PUBLISHED_KEY), and signs (OIDC_SIGNING_KEY) once the clients have read it, the
 * previous key published in its place for as long as its ID tokens live.
 */
#[AsCommand(name: 'oidc:key:generate', description: 'Generate an RSA private key for signing OpenID Connect ID tokens')]
final class GenerateOidcKeyConsoleCommand
{
    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The file to write the key to (not overwritten); none: the key is printed')]
        ?string $file = null,
        #[Option(description: 'The key\'s size, in bits (2048 at least)')]
        int $bits = 3072,
    ): int {
        if ($bits < 2048) {
            $io->error('A key of 2048 bits at least.');

            return Command::INVALID;
        }
        if (null !== $file && file_exists($file)) {
            $io->error(\sprintf('%s exists: choose another file, the key it holds may be in use.', $file));

            return Command::FAILURE;
        }
        $key = openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
        if (false === $key || !openssl_pkey_export($key, $pem) || !\is_string($pem)) {
            $io->error(\sprintf('The key could not be generated: %s.', openssl_error_string() ?: 'unknown error'));

            return Command::FAILURE;
        }
        if (null === $file) {
            $io->writeln($pem);

            return Command::SUCCESS;
        }
        // Created readable by its owner only, before the key is written in it.
        if (false === touch($file) || !chmod($file, 0o600) || false === file_put_contents($file, $pem)) {
            $io->error(\sprintf('%s could not be written.', $file));

            return Command::FAILURE;
        }
        $io->success(\sprintf('The key is in %s. Publish it first (OIDC_PUBLISHED_KEY), then sign with it (OIDC_SIGNING_KEY).', $file));

        return Command::SUCCESS;
    }
}
