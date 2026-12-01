<?php

declare(strict_types=1);

namespace App\Module\Preference\Application\Branding;

use App\Module\Preference\Contract\BrandingFile;
use App\Shared\Message\Message;

/**
 * A file of the branding refused, or the branding changed with no workspace. Its message is the
 * English text; $text is the same as a Message, shown in the user's language (keys under
 * "branding." in translations/errors.<locale>.yaml).
 */
final class InvalidBranding extends \DomainException
{
    public function __construct(public readonly Message $text)
    {
        parent::__construct((string) $text);
    }

    public static function tooBig(BrandingFile $kind): self
    {
        return new self(new Message('branding.too_big', 'This file is too big: %max% KB at most.', ['max' => intdiv($kind->maxBytes(), 1024)]));
    }

    public static function wrongType(BrandingFile $kind): self
    {
        return new self(new Message('branding.wrong_type', 'This file is not one of these: %types%.', ['types' => implode(', ', array_map(strtoupper(...), match ($kind) {
            BrandingFile::Foreground, BrandingFile::Background => ['jpeg', 'png', 'webp'],
            default => $kind->extensions(),
        }))]));
    }

    public static function unreadable(): self
    {
        return new self(new Message('branding.unreadable', 'This picture cannot be read.'));
    }

    public static function noWorkspace(): self
    {
        return new self(new Message('branding.no_workspace', 'Only a workspace has a branding.'));
    }
}
