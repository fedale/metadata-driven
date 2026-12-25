<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Exception;

use App\Module\Package\Contract\Exception\PackageException;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;

/**
 * An uninstall that changes nothing: every reason found, each naming what to change first.
 */
final class UninstallRefused extends PackageException
{
    /**
     * @param non-empty-list<Message> $reasons
     */
    public function __construct(
        public readonly array $reasons,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(1 === \count($reasons)
            ? new Message('package.uninstall.refused', 'The package cannot be uninstalled: %reason%', ['reason' => $reasons[0]])
            : new Message('package.uninstall.refused_many', 'The package cannot be uninstalled (%count% reasons): %reasons%', ['count' => \count($reasons), 'reasons' => new MessageList($reasons)]), 0, $previous);
    }

    public static function notInstalled(string $name): self
    {
        return new self([new Message('package.uninstall.not_installed', '%name% is not installed.', ['name' => $name])]);
    }

    public static function busy(\Throwable $previous): self
    {
        return new self([new Message('package.uninstall.busy', 'Something else is using what it would delete: nothing was changed, try again in a while.')], $previous);
    }
}
