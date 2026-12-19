<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Contract\WelcomeMailInterface;
use App\Shared\Mail\MailNotSent;
use App\Shared\SystemLog\SystemCommand;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates an account, a member of the workspace of --workspace when one is given. Three ways to
 * give it a password: typed here, its own from now on (the first administrator's, see
 * docs/access.md); typed here and changed at its first sign-in (--must-change); or none, a
 * welcome link by email instead (--send-link), printed too for an address that receives no mail.
 */
#[AsCommand(name: 'user:create', description: 'Create a user who can sign in')]
#[SystemCommand]
final class CreateUserConsoleCommand
{
    public function __construct(
        private readonly UserManagerInterface $users,
        private readonly WelcomeMailInterface $welcomeMail,
        private readonly CurrentWorkspace $workspace,
        private readonly Workspaces $workspaces,
        #[Autowire('%kernel.default_locale%')]
        private readonly string $defaultLocale,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Email, used to sign in')] string $email,
        #[Option('First name')] ?string $firstName = null,
        #[Option('Last name')] ?string $lastName = null,
        #[Option('Password (asked, hidden, when omitted; avoid it in shared shells)')] ?string $password = null,
        #[Option('No password: email a link to choose one, working a week')] bool $sendLink = false,
        #[Option('The password given must be changed at the first sign-in')] bool $mustChange = false,
    ): int {
        if ($sendLink && (null !== $password || $mustChange)) {
            $io->error('--send-link gives no password: leave --password and --must-change out.');

            return Command::INVALID;
        }
        if (!$sendLink) {
            $password ??= $io->askHidden('Password');
            if (!\is_string($password)) {
                $io->error('A password is required.');

                return Command::INVALID;
            }
        }

        try {
            if ($sendLink || $mustChange) {
                $account = $this->users->createAccount(new NewAccount(
                    $email,
                    $firstName,
                    $lastName,
                    $sendLink ? null : $password,
                    $this->workspace->isSelected() ? [$this->workspace->id()] : [],
                ));
                $id = $account->id;
            } else {
                $id = $this->users->createUser($email, (string) $password, $firstName, $lastName);
                $account = null;
            }
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $email = mb_strtolower(trim($email));
        if (null !== $account?->welcomeLink) {
            $workspace = $this->workspace->isSelected() ? $this->workspaces->byId($this->workspace->id()) : null;
            try {
                $this->welcomeMail->send($account->welcomeLink, $workspace, $this->defaultLocale);
                $io->text(\sprintf('The link to choose a password is on its way to %s.', $email));
            } catch (MailNotSent $e) {
                $io->warning(\sprintf('The email could not be sent (%s): give them the link yourself.', $e->getMessage()));
            }
            $io->text('The link, shown once, working until '.$account->welcomeLink->expiresAt->format('Y-m-d H:i').':');
            $io->writeln($this->welcomeMail->link($account->welcomeLink, $workspace));
        }
        $io->success(\sprintf('User "%s" created (%s). Give them a role: rbac:assign %s <role>', $email, $id, $email));

        return Command::SUCCESS;
    }
}
