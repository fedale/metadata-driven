<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use App\Module\Assistant\Application\AssistantEvents;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\ServerEvent;

/**
 * The loop's events as server-sent events of the response (assistant_controller.js reads them):
 * text, reply (its Markdown as HTML), tool, confirm, notice, then done.
 */
final readonly class ServerSentEvents implements AssistantEvents
{
    public function __construct(
        private EventStreamResponse $response,
        private AssistantMarkdown $markdown,
        private string $host,
    ) {
    }

    public function text(string $text): void
    {
        $this->send('text', ['text' => $text]);
    }

    public function reply(string $text): void
    {
        $this->send('reply', ['html' => $this->markdown->toHtml($text, $this->host)]);
    }

    public function tool(string $id, string $name, string $title, string $status): void
    {
        $this->send('tool', ['id' => $id, 'name' => $name, 'title' => $title, 'status' => $status]);
    }

    public function confirm(array $calls): void
    {
        $this->send('confirm', ['calls' => array_map(ConversationView::call(...), $calls)]);
    }

    public function notice(string $message): void
    {
        $this->send('notice', ['message' => $message]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function send(string $type, array $data): void
    {
        $this->response->sendEvent(new ServerEvent(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), $type));
    }
}
