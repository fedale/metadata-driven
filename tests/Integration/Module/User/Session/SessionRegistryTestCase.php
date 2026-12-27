<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\User\Session;

use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What every storage of the sessions' registry does (SessionRegistry): each storage's test
 * extends this one with its registry.
 */
abstract class SessionRegistryTestCase extends KernelTestCase
{
    private string $anna;
    private string $bob;
    private string $workspace;
    private \DateTimeImmutable $now;

    abstract protected function registry(): SessionRegistry;

    protected function setUp(): void
    {
        self::bootKernel();
        $users = self::getContainer()->get(UserManagerInterface::class);
        $this->anna = $users->createUser('anna@example.com', 'correct horse battery staple');
        $this->bob = $users->createUser('bob@example.com', 'correct horse battery staple');
        $this->workspace = self::getContainer()->get(CurrentWorkspace::class)->id();
        // The real time, in whole seconds as the storages keep it: Redis drops an ended session by its
        // own clock, so with a fixed date these tests would fail some weeks after it.
        $this->now = new \DateTimeImmutable()->setTimestamp(time());
    }

    public function testFindsWhatItStarted(): void
    {
        $this->registry()->start($this->session('a1', $this->anna, ip: '203.0.113.0', userAgent: 'Firefox'));

        $found = $this->registry()->find('a1');
        self::assertNotNull($found);
        self::assertSame([$this->anna, $this->workspace, '203.0.113.0', 'Firefox'], [$found->userId, $found->workspaceId, $found->ip, $found->userAgent]);
        self::assertEquals($this->now->modify('+1 hour'), $found->activeUntil);
        self::assertFalse($found->isRevoked());
        self::assertNull($this->registry()->find('nowhere'));
    }

    public function testTouchingPushesTheDatesBackOnly(): void
    {
        $this->registry()->start($this->session('a1', $this->anna, activeFor: '+1 day'));

        $this->registry()->touch('a1', $this->now->modify('+5 minutes'), $this->now->modify('+1 hour'));
        $found = $this->registry()->find('a1');
        self::assertEquals($this->now->modify('+5 minutes'), $found?->lastSeenAt);
        self::assertEquals($this->now->modify('+1 day'), $found?->activeUntil, 'A day was more already.');

        $this->registry()->touch('a1', $this->now->modify('+6 minutes'), $this->now->modify('+2 days'));
        self::assertEquals($this->now->modify('+2 days'), $this->registry()->find('a1')?->activeUntil);
    }

    public function testListsTheAccountsSessionsInUseTheLatestSeenFirst(): void
    {
        $this->registry()->start($this->session('a1', $this->anna, seenAgo: '-10 minutes'));
        $this->registry()->start($this->session('a2', $this->anna, seenAgo: '-1 minute'));
        $this->registry()->start($this->session('a3', $this->anna, activeFor: '-1 minute'));
        $this->registry()->start($this->session('a4', $this->anna));
        $this->registry()->start($this->session('b1', $this->bob));
        $this->registry()->revoke('a4', $this->now);

        self::assertSame(['a2', 'a1'], array_map(static fn (SessionRecord $session): string => $session->id, $this->registry()->activeFor($this->anna, $this->now)));
    }

    public function testRevokingGivesTheRememberMeSeriesOnce(): void
    {
        $this->registry()->start($this->session('a1', $this->anna));
        $this->registry()->attachRememberMe('a1', 'series-1');

        self::assertSame(['series-1'], $this->registry()->revoke('a1', $this->now));
        self::assertSame([], $this->registry()->revoke('a1', $this->now), 'Revoked already.');
        self::assertTrue($this->registry()->find('a1')?->isRevoked());
        // A revoked session is touched no more.
        $this->registry()->touch('a1', $this->now->modify('+1 minute'), $this->now->modify('+1 day'));
        self::assertEquals($this->now->modify('+1 hour'), $this->registry()->find('a1')?->activeUntil);
    }

    public function testRevokesAllOrAllButOne(): void
    {
        foreach (['a1', 'a2', 'a3'] as $i => $id) {
            $this->registry()->start($this->session($id, $this->anna));
            $this->registry()->attachRememberMe($id, 'series-'.$i);
        }
        $this->registry()->start($this->session('b1', $this->bob));

        $series = $this->registry()->revokeAllExcept($this->anna, 'a2', $this->now);
        sort($series);
        self::assertSame(['series-0', 'series-2'], $series);
        self::assertSame(['a2'], $this->activeIds($this->anna));

        $this->registry()->revokeAllExcept($this->anna, null, $this->now);
        self::assertSame([], $this->activeIds($this->anna));
        self::assertSame(['b1'], $this->activeIds($this->bob));
    }

    public function testRevokesTheSessionsOfOneWorkspace(): void
    {
        $this->registry()->start($this->session('a1', $this->anna));
        $this->registry()->start($this->session('a2', $this->anna, workspace: false));

        $this->registry()->revokeInWorkspace($this->anna, $this->workspace, $this->now);

        self::assertSame(['a2'], $this->activeIds($this->anna), 'The console\'s session goes on.');
    }

    public function testASeriesBelongsToOneSession(): void
    {
        $this->registry()->start($this->session('a1', $this->anna));
        $this->registry()->start($this->session('a2', $this->anna));
        $this->registry()->attachRememberMe('a1', 'series-1');
        self::assertSame('a1', $this->registry()->findByRememberMeSeries('series-1')?->id);

        $this->registry()->attachRememberMe('a2', 'series-1');
        self::assertSame('a2', $this->registry()->findByRememberMeSeries('series-1')?->id);
        self::assertNull($this->registry()->find('a1')?->rememberMeSeries);
        self::assertNull($this->registry()->findByRememberMeSeries('series-2'));
    }

    public function testPurgesWhatEndedBefore(): void
    {
        $this->registry()->start($this->session('old', $this->anna, activeFor: '-40 days'));
        $this->registry()->start($this->session('revoked', $this->anna));
        $this->registry()->revoke('revoked', $this->now->modify('-40 days'));
        $this->registry()->start($this->session('recent', $this->anna, activeFor: '-1 day'));
        $this->registry()->start($this->session('current', $this->anna));

        self::assertSame(2, $this->registry()->purge($this->now->modify('-30 days')));
        self::assertNull($this->registry()->find('old'));
        self::assertNull($this->registry()->find('revoked'));
        self::assertNotNull($this->registry()->find('recent'));
        self::assertNotNull($this->registry()->find('current'));
    }

    private function session(string $id, string $userId, string $activeFor = '+1 hour', string $seenAgo = 'now', bool $workspace = true, ?string $ip = null, ?string $userAgent = null): SessionRecord
    {
        return new SessionRecord($id, $userId, $workspace ? $this->workspace : null, $this->now, $this->now->modify($seenAgo), $this->now->modify($activeFor), ip: $ip, userAgent: $userAgent);
    }

    /**
     * @return list<string>
     */
    private function activeIds(string $userId): array
    {
        $ids = array_map(static fn (SessionRecord $session): string => $session->id, $this->registry()->activeFor($userId, $this->now));
        sort($ids);

        return $ids;
    }
}
