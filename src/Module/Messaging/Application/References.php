<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ReferenceTokens;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * What the messages name with "@", for who is signed in: the members of a conversation, and what
 * the other modules hand over (ReferenceProviderInterface).
 */
final readonly class References
{
    /** Of each kind, in the menu. */
    private const int OFFERED = 5;
    /** The records of an object. */
    private const int RECORDS_OFFERED = 10;

    /**
     * @param iterable<ReferenceProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator('app.message_reference')]
        private iterable $providers,
        private ConversationRepository $repository,
        private MessagingAccess $access,
    ) {
    }

    /**
     * What the texts name. One left out is not for this reader, or is no more: which of the two is
     * not told.
     *
     * @return array<string, Reference> by token
     */
    public function named(string ...$texts): array
    {
        $ids = ReferenceTokens::in(...$texts);
        $named = [];
        foreach ($this->repository->persons($ids[ReferenceKind::Member->value] ?? []) as $person) {
            $named[] = new Reference(ReferenceKind::Member, $person->userId, $person->name);
        }
        foreach ($this->providers as $provider) {
            $asked = $ids[$provider->kind()->value] ?? [];
            if ([] !== $asked && $this->access->readsRecords()) {
                array_push($named, ...array_values($provider->named($asked)));
            }
        }

        return array_combine(array_map(static fn (Reference $reference): string => $reference->token(), $named), $named);
    }

    /**
     * What the menu offers for what is typed after the "@": the others of the conversation first.
     *
     * @param Conversation $conversation one of theirs
     * @param string|null  $within       the id of an object: its records only
     *
     * @return list<Reference> by kind
     */
    public function search(Conversation $conversation, string $term, ?string $within = null): array
    {
        $term = trim($term);
        $found = null === $within ? $this->members($conversation, $term) : [];
        foreach ($this->providers as $provider) {
            if ((ReferenceKind::Record === $provider->kind()) === (null !== $within)) {
                array_push($found, ...$provider->search($term, null === $within ? self::OFFERED : self::RECORDS_OFFERED, $within));
            }
        }
        $order = array_flip(array_column(ReferenceKind::cases(), 'value'));
        usort($found, static fn (Reference $a, Reference $b): int => $order[$a->kind->value] <=> $order[$b->kind->value]);

        return $found;
    }

    /**
     * @return list<Reference>
     */
    private function members(Conversation $conversation, string $term): array
    {
        $me = $this->access->me();
        $members = [];
        foreach ($this->repository->people($conversation->id) as $person) {
            if ($me !== $person->userId && $person->active && ('' === $term || false !== mb_stripos($person->name, $term)) && $this->access->takesPart($person->email)) {
                $members[] = new Reference(ReferenceKind::Member, $person->userId, $person->name);
            }
        }

        return \array_slice($members, 0, self::OFFERED);
    }
}
