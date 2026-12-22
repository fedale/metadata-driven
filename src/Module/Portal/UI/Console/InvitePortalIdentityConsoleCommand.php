<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Shared\Mail\MailNotSent;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'portal:identity:invite', description: 'Give a record of a portal object access to its portal (an invitation, or --password), or send its invitation again')]
#[SystemCommand]
final class InvitePortalIdentityConsoleCommand
{
    public function __construct(
        private readonly PortalAccess $access,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The portal object, by machine name')] string $object,
        #[Argument('The record\'s id')] string $record,
        #[Option('Give it a password instead of an invitation, asked hidden and changed at the first sign-in')] bool $password = false,
    ): int {
        try {
            $identity = $this->access->ofRecord($object, $record);
            if (null === $identity && $password) {
                // Asked, never an argument: it would stay in the shell's history.
                $typed = $io->askHidden('The password (12 characters at least)');
                $identity = $this->access->give($object, $record, \is_string($typed) ? $typed : '');
                $io->success(\sprintf('%s may sign in to the portal with this password, to change at the first sign-in.', $identity->email()));

                return Command::SUCCESS;
            }
            if (null === $identity) {
                $identity = $this->access->give($object, $record);
            } elseif (PortalIdentityStatus::Invited === $identity->status()) {
                $this->access->resendInvitation($identity);
            } else {
                $io->error(\sprintf('The record already signs in to the portal, as %s (%s).', $identity->email(), $identity->status()->value));

                return Command::FAILURE;
            }
        } catch (PortalRefused $refused) {
            $io->error((string) $refused->text);

            return Command::INVALID;
        } catch (MailNotSent $e) {
            $io->error(\sprintf('The access is given, but the invitation could not be sent: %s Run the command again to resend it.', $e->getMessage()));

            return Command::FAILURE;
        }
        $io->success(\sprintf('An invitation to choose a password is on its way to %s.', $identity->email()));

        return Command::SUCCESS;
    }
}
