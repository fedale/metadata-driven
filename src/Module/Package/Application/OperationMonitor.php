<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Package\Domain\Exception\OperationCancelled;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Follows a trial, an install, an upgrade or an uninstall a user started from the admin while it runs: what it
 * is doing, and whether the user asked to stop it. It runs in one request, in one transaction;
 * the user's other requests read the one and ask the other through a cache every server shares
 * (SHARED_CACHE_DSN), since nothing written in the transaction is seen outside it.
 *
 * The installer and the upgrader say what they come to, an item after the other: there the
 * progress is written and the work stopped, by an exception that rolls everything back.
 *
 * It holds one operation per user: with two at once, the progress is the last one's, and a
 * request to stop is for both. Without begin() (the console, the assistant) it does nothing.
 *
 * @phpstan-type Group array{package: string, kind: string, name: string|null, names: array<string, true>, done: int, total: int|null}
 */
final class OperationMonitor
{
    /** Phases, which hold no items; the other kinds are ItemKind's, "translation" and "record". */
    public const string PREPARING = 'preparing';
    public const string COMPARING = 'comparing';
    public const string FINISHING = 'finishing';
    /** An uninstall's: the objects whose records it counts, then what it deletes. */
    public const string COUNTING = 'counting';
    public const string DELETING = 'deleting';
    public const string RECORD = 'record';

    private const int TTL = 3600;
    /** A record takes milliseconds: the cache is neither read nor written at each. */
    private const float SECONDS_BETWEEN_CHECKS = 0.3;

    private ?string $user = null;
    private float $checked = 0.0;
    private string $package = '';
    /** @var list<Group> */
    private array $groups = [];

    public function __construct(
        #[Target('package.cache')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * From here to end(), $user's operation is followed. A request to stop made before is
     * forgotten: it came too late for the work it was about.
     */
    public function begin(string $user, string $phase = self::PREPARING): void
    {
        $this->user = $user;
        $this->package = '';
        $this->groups = [];
        $this->cache->deleteItem(self::key('cancel', $user));
        $this->phase($phase);
    }

    public function end(): void
    {
        if (null !== $this->user) {
            $this->cache->deleteItems([self::key('cancel', $this->user), self::key('progress', $this->user)]);
        }
        $this->user = null;
        $this->groups = [];
    }

    /**
     * The package what follows is about: an install may bring several.
     */
    public function package(string $name): void
    {
        $this->package = $name;
    }

    /**
     * Work with no items to name.
     *
     * @throws OperationCancelled
     */
    public function phase(string $kind): void
    {
        if (null === $this->user) {
            return;
        }
        $this->group($kind, null, null);
        // It may last: said now, not at the next item.
        $this->checked = 0.0;
        $this->check();
    }

    /**
     * An item about to be created or changed; the same one again counts once.
     *
     * @param int|null $total how many of its kind there are, when known
     *
     * @throws OperationCancelled
     */
    public function item(string $kind, string $name, ?int $total = null): void
    {
        if (null === $this->user) {
            return;
        }
        $i = $this->group($kind, null, $total);
        $group = $this->groups[$i];
        $group['names'][$name] = true;
        $group['done'] = \count($group['names']);
        array_splice($this->groups, $i, 1, [$group]);
        $this->check();
    }

    /**
     * A record of an object about to be written.
     *
     * @throws OperationCancelled
     */
    public function record(string $object, int $total): void
    {
        if (null === $this->user) {
            return;
        }
        $i = $this->group(self::RECORD, $object, $total);
        $group = $this->groups[$i];
        ++$group['done'];
        array_splice($this->groups, $i, 1, [$group]);
        $this->check();
    }

    /**
     * Asks to stop what $user has running.
     */
    public function cancel(string $user): void
    {
        $this->cache->save($this->cache->getItem(self::key('cancel', $user))->set(true)->expiresAfter(self::TTL));
    }

    /**
     * What $user's operation has done so far, in order, the last group being the one it is at;
     * empty when nothing runs.
     *
     * @return list<Group>
     */
    public function progress(string $user): array
    {
        /** @var list<Group>|null $groups */
        $groups = $this->cache->getItem(self::key('progress', $user))->get();

        return $groups ?? [];
    }

    private function check(): void
    {
        if (null === $this->user || microtime(true) - $this->checked < self::SECONDS_BETWEEN_CHECKS) {
            return;
        }
        $this->checked = microtime(true);
        if ($this->cache->hasItem(self::key('cancel', $this->user))) {
            throw new OperationCancelled('Stopped by the user.');
        }
        $this->cache->save($this->cache->getItem(self::key('progress', $this->user))->set($this->groups)->expiresAfter(self::TTL));
    }

    /**
     * The group of a kind, of the package at hand: moved last, where the work is.
     */
    private function group(string $kind, ?string $name, ?int $total): int
    {
        $last = \count($this->groups) - 1;
        for ($i = $last; $i >= 0; --$i) {
            $group = $this->groups[$i];
            if ($group['kind'] === $kind && $group['name'] === $name && $group['package'] === $this->package) {
                if ($i < $last) {
                    array_splice($this->groups, $i, 1);
                    $this->groups[] = $group;
                }

                return $last;
            }
        }
        $this->groups[] = ['package' => $this->package, 'kind' => $kind, 'name' => $name, 'names' => [], 'done' => 0, 'total' => $total];

        return $last + 1;
    }

    private static function key(string $what, string $user): string
    {
        return $what.'.'.hash('xxh128', $user);
    }
}
