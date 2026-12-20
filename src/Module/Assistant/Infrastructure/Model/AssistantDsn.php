<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\Model;

/**
 * ASSISTANT_DSN read (docs/assistant.md): <provider>://<key>@<host>[:port][/path]?model=<model>.
 * The host `default` is the provider's own; another one is spoken to over https, or http with
 * tls=0 (a server of one's own). The key may be empty (a local server needs none).
 */
final readonly class AssistantDsn
{
    public const string ANTHROPIC = 'anthropic';
    public const string OPENAI = 'openai';

    private function __construct(
        public string $provider,
        #[\SensitiveParameter]
        public string $key,
        public ?string $baseUrl,
        public string $model,
    ) {
    }

    /**
     * @throws \InvalidArgumentException why it is not understood, never quoting the key
     */
    public static function parse(#[\SensitiveParameter] string $dsn): self
    {
        $parts = parse_url(trim($dsn));
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('ASSISTANT_DSN is not a DSN such as anthropic://KEY@default?model=claude-opus-5-5.');
        }
        $provider = strtolower($parts['scheme']);
        if (!\in_array($provider, [self::ANTHROPIC, self::OPENAI], true)) {
            throw new \InvalidArgumentException(\sprintf('ASSISTANT_DSN names the provider "%s": anthropic or openai (any server speaking its protocol) are known.', $provider));
        }
        parse_str($parts['query'] ?? '', $query);
        $model = \is_string($query['model'] ?? null) ? trim($query['model']) : '';
        if ('' === $model) {
            if (self::OPENAI === $provider) {
                throw new \InvalidArgumentException('ASSISTANT_DSN names no model (?model=...).');
            }
            $model = 'claude-opus-5-5';
        }
        $baseUrl = null;
        if ('default' !== strtolower($parts['host'])) {
            $tls = !\in_array($query['tls'] ?? null, ['0', 'false', 'no', 'off'], true);
            $baseUrl = ($tls ? 'https://' : 'http://').$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').rtrim($parts['path'] ?? '', '/');
        }

        return new self($provider, rawurldecode($parts['user'] ?? ''), $baseUrl, $model);
    }

    /**
     * What answers, as the admin page shows it: "claude-opus-5-5 (anthropic)", the host too when
     * it is not the provider's own.
     */
    public function describe(): string
    {
        $host = null === $this->baseUrl ? '' : ', '.(parse_url($this->baseUrl, \PHP_URL_HOST) ?: $this->baseUrl);

        return \sprintf('%s (%s%s)', $this->model, $this->provider, $host);
    }
}
