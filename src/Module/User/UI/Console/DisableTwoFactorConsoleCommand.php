<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Contract\Exception\UserException;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Turns an account's two-factor authentication off without its password: for an account that lost
 * its phone and its backup codes, once its owner is known to be who they say. Its password alone
 * then signs it in, and it can turn 2FA on again.
 */
#[AsCommand(name: 'user:2fa:disable', description: 'Turn an account\'s two-factor authentication off (a lost phone and backup codes)')]
#[SystemCommand]
final class DisableTwoFactorConsoleCommand
{
    public function __construct(
        private readonly TwoFactorManager $twoFactor,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The account\'s email')] string $email): int
    {
        try {
            $disabled = $this->twoFactor->disableWithoutPassword($email);
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $disabled
            ? $io->success(\sprintf('Two-factor authentication is off for %s: the password alone signs in.', $email))
            : $io->note(\sprintf('%s has no two-factor authentication.', $email));

        return Command::SUCCESS;
    }
}
