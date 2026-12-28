<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract;

use App\Module\Messaging\Contract\Dto\Reference;

/**
 * Port implemented by a module whose things a message may name with "@" (docs/messages.md), one
 * implementation for each kind.
 *
 * It answers for who is signed in, and leaves out what they may not see exactly as what is not
 * there: the two must not be told apart.
 *
 * Implementations are tagged "app.message_reference" automatically (config/services.yaml).
 */
interface ReferenceProviderInterface
{
    public function kind(): ReferenceKind;

    /**
     * Those whose name contains the term, whatever its case; the first ones when it is empty.
     *
     * @param string|null $within the id of the object whose records are looked for: without one a
     *                            record is not, and nothing else is with one
     *
     * @return list<Reference>
     */
    public function search(string $term, int $limit, ?string $within = null): array;

    /**
     * Asked once for a page of messages, whatever they name.
     *
     * @param list<string> $ids written by a member: they may be of anything, or of nothing
     *
     * @return array<string, Reference> by id
     */
    public function named(array $ids): array;
}
