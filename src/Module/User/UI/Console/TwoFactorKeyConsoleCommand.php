<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Application\TwoFactor\TotpKeyBox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prints a new key for SECURITY_TOTP_KEY, which encrypts the TOTP keys of two-factor
 * authentication. Set it once: with another key, the accounts' 2FA can no longer be read.
 */
#[AsCommand(name: 'user:2fa:key', description: 'Print a new key for SECURITY_TOTP_KEY (two-factor authentication)')]
final class TwoFactorKeyConsoleCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $io->writeln(TotpKeyBox::newKey());
        $io->note('Put it in SECURITY_TOTP_KEY (.env.local or the vault), and keep it: changing it breaks every account\'s two-factor authentication.');

        return Command::SUCCESS;
    }
}
