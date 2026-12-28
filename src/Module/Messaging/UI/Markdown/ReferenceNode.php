<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Markdown;

use App\Module\Messaging\Contract\Dto\Reference;
use League\CommonMark\Node\Inline\AbstractInline;

/**
 * A reference in a message's text: its token when read, then what it names for this reader.
 */
final class ReferenceNode extends AbstractInline
{
    /** Null: not for them, or no more. */
    public ?Reference $reference = null;
    /** What is shown then. */
    public string $unavailable = '';

    public function __construct(
        public readonly string $token,
    ) {
        parent::__construct();
    }
}
