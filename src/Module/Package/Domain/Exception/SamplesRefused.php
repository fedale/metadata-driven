<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Exception;

use App\Module\Package\Contract\Exception\PackageException;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;

/**
 * The sample records of an installed package cannot be loaded or removed: nothing was changed.
 */
final class SamplesRefused extends PackageException
{
    /**
     * @param list<string|Message> $reasons
     */
    public function __construct(
        public readonly array $reasons,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(new Message('package.samples.refused', 'Nothing was changed: %reasons%', ['reasons' => new MessageList($reasons, ' ')]), 0, $previous);
    }

    public static function notInstalled(string $name): self
    {
        return new self([new Message('package.uninstall.not_installed', '%name% is not installed.', ['name' => $name])]);
    }

    public static function none(string $name, string $version): self
    {
        return new self([new Message('package.samples.none', '%name% %version% has no sample records.', ['name' => $name, 'version' => $version])]);
    }

    public static function alreadyLoaded(string $name): self
    {
        return new self([new Message('package.samples.already_loaded', 'Sample records of %name% are here already: remove them first.', ['name' => $name])]);
    }

    public static function notLoaded(string $name): self
    {
        return new self([new Message('package.samples.not_loaded', 'No sample records of %name% are loaded here.', ['name' => $name])]);
    }

    /**
     * @param list<string> $labels
     */
    public static function objectsGone(array $labels): self
    {
        return new self([new Message('package.samples.objects_gone', 'They need objects that were archived or deleted here: %objects%.', ['objects' => implode(', ', $labels)])]);
    }

    public static function busy(\Throwable $previous): self
    {
        return new self([new Message('package.samples.busy', 'Something else is using them: try again in a while.')], $previous);
    }
}
