<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Realtime;

use App\Module\Realtime\Application\Realtime;
use App\Module\Realtime\Application\RealtimeHub;
use App\Module\Realtime\Contract\RealtimeSignal;
use App\Shared\Workspace\CurrentWorkspace;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What is sent to the Mercure hub, and what its tokens open.
 */
final class RealtimeTest extends TestCase
{
    private const string APP_SECRET = 'an application secret';

    /** @var list<array{url: string, body: string}> */
    private array $requests = [];
    /** @var list<string> */
    private array $logged = [];
    private int $status = 200;

    public function testSignalsAreSentTogetherAtTheEnd(): void
    {
        $realtime = $this->realtime('http://hub/.well-known/mercure');
        self::assertTrue($realtime->isAvailable());
        $realtime->signal(['ada', 'bob'], RealtimeSignal::Conversation, ['id' => 'c1', 'revision' => 7]);
        $realtime->signal(['ada'], RealtimeSignal::Notification);
        $realtime->signal(['ada', 'carl'], RealtimeSignal::Notification);
        self::assertSame([], $this->requests);

        $realtime->send();
        self::assertCount(2, $this->requests);
        self::assertSame('http://hub/.well-known/mercure', $this->request(0)['url']);
        self::assertSame('topic=%2Fworkspaces%2Fw1%2Fmembers%2Fada&topic=%2Fworkspaces%2Fw1%2Fmembers%2Fbob&data=%7B%22kind%22%3A%22conversation%22%2C%22id%22%3A%22c1%22%2C%22revision%22%3A7%7D&private=on', $this->request(0)['body']);
        self::assertStringContainsString('members%2Fada&topic=%2Fworkspaces%2Fw1%2Fmembers%2Fcarl&data=%7B%22kind%22%3A%22notification%22%7D', $this->request(1)['body']);

        $realtime->send();
        self::assertCount(2, $this->requests, 'Once each.');
        $realtime->signal(['ada'], RealtimeSignal::Notification);
        $realtime->reset();
        $realtime->send();
        self::assertCount(2, $this->requests, 'Nothing of one request goes with the next.');
    }

    public function testAHubThatIsDownIsLoggedAndNotInsistedOn(): void
    {
        $this->status = 502;
        $realtime = $this->realtime('http://hub/.well-known/mercure');
        $realtime->signal(['ada'], RealtimeSignal::Conversation, ['id' => 'c1', 'revision' => 1]);
        $realtime->signal(['ada'], RealtimeSignal::Notification);
        $realtime->send();
        self::assertCount(1, $this->requests);
        self::assertCount(1, $this->logged);
    }

    public function testWithoutAHubNothingIsSent(): void
    {
        $realtime = $this->realtime('');
        self::assertFalse($realtime->isAvailable());
        $realtime->signal(['ada'], RealtimeSignal::Notification);
        $realtime->send();
        self::assertSame([], $this->requests);
        self::assertSame([], $this->logged);
    }

    public function testATokenOpensItsMembersTopicOnly(): void
    {
        $token = $this->hub('http://hub')->subscriberToken('ada');
        [$header, $claims] = self::decode($token, hash_hmac('sha256', 'mercure', self::APP_SECRET));
        self::assertSame('at+jwt', $header['typ']);
        self::assertSame(['metadata-driven', 'https://metadata-driven.invalid/hub', 'ada'], [$claims['iss'], $claims['aud'], $claims['sub']]);
        self::assertSame([['type' => 'https://mercure.rocks/authorization-detail', 'actions' => ['subscribe'], 'topics' => [['match' => '/workspaces/w1/members/ada']]]], $claims['authorization_details']);
        self::assertIsNumeric($claims['exp']);
        self::assertEqualsWithDelta(time() + RealtimeHub::LIFETIME, (float) $claims['exp'], 5);

        // Its own key, when one is given.
        self::decode($this->hub('http://hub', $key = str_repeat('k', 32))->subscriberToken('ada'), $key);
    }

    /**
     * @return array{array<mixed>, array<mixed>} the header and the claims, the signature checked
     */
    private static function decode(string $token, string $key): array
    {
        [$header, $claims, $signature] = explode('.', $token);
        self::assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$claims", $key, true)), '+/', '-_'), '='), $signature);
        $decoded = array_map(static fn (string $part): mixed => json_decode((string) base64_decode(strtr($part, '-_', '+/'), true), true), [$header, $claims]);
        self::assertIsArray($decoded[0]);
        self::assertIsArray($decoded[1]);

        return [$decoded[0], $decoded[1]];
    }

    /**
     * @return array{url: string, body: string}
     */
    private function request(int $number): array
    {
        return $this->requests[$number] ?? self::fail("No request $number.");
    }

    private function realtime(string $url): Realtime
    {
        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<string> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = (string) $message;
            }
        };

        return new Realtime($this->hub($url), $logger);
    }

    private function hub(string $url, string $secret = ''): RealtimeHub
    {
        $workspace = self::createStub(CurrentWorkspace::class);
        $workspace->method('id')->willReturn('w1');
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertIsString($options['body']);
            $this->requests[] = ['url' => $url, 'body' => $options['body']];

            return new MockResponse('id', ['http_code' => $this->status]);
        });

        return new RealtimeHub($url, $secret, self::APP_SECRET, $http, $workspace);
    }
}
