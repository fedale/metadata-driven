<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Domain\Model\Emoji;
use App\Shared\Api\ApiCaller;
use App\Shared\Api\OpenApiPathsInterface;

/**
 * The endpoints of the messages in the API's OpenAPI document, for who may call them.
 */
final readonly class MessagingOpenApi implements OpenApiPathsInterface
{
    private const array PROBLEM = ['$ref' => '#/components/responses/Problem'];
    private const array UUID = ['type' => 'string', 'format' => 'uuid'];
    private const array TIME = ['type' => 'string', 'format' => 'date-time'];

    public function __construct(
        private MessagingAccess $access,
    ) {
    }

    public function paths(ApiCaller $caller): array
    {
        if (!$this->access->available()) {
            return [];
        }
        $id = self::parameter('id');
        $conversation = self::ref('Conversation');
        $message = self::ref('Message');
        $paths = [
            '/conversations' => [
                'get' => self::operation('conversations', 'One\'s conversations, the latest first', '200', self::page($conversation, ['unread' => ['type' => 'integer']])),
                'post' => self::operation('conversations.create', 'Write to a member, or make a group', '201', $conversation, ['to' => ['type' => 'array', 'items' => self::UUID], 'body' => self::text(), 'name' => ['type' => ['string', 'null'], 'maxLength' => Conversations::MAX_NAME]], ['to', 'body']),
            ],
            '/conversations/members' => [
                'get' => self::operation('conversations.members', 'Whom one may write to', '200', self::page(self::ref('MessagingMember'))),
            ],
            '/conversations/{id}' => [
                'parameters' => [$id],
                'get' => self::operation('conversations.show', 'A conversation', '200', $conversation),
                'patch' => self::operation('conversations.update', 'Rename a group', '200', $conversation, ['name' => ['type' => 'string', 'maxLength' => Conversations::MAX_NAME]], ['name']),
            ],
            '/conversations/{id}/participants' => [
                'parameters' => [$id],
                'post' => self::operation('conversations.add', 'Add members to a group', '200', $conversation, ['members' => ['type' => 'array', 'items' => self::UUID]], ['members']),
            ],
            '/conversations/{id}/participants/{user}' => [
                'parameters' => [$id, self::parameter('user')],
                'delete' => self::operation('conversations.remove', 'Take a member out of a group, or oneself', '204'),
            ],
            '/conversations/{id}/messages' => [
                'parameters' => [$id],
                'get' => self::operation('messages', 'A page of messages, or what changed since a revision', '200', self::page($message, ['revision' => ['type' => 'integer'], 'next' => ['type' => ['integer', 'null']]])) + ['parameters' => [
                    ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => MessageListQuery::MAX_LIMIT, 'default' => 50]],
                    ['name' => 'before', 'in' => 'query', 'description' => 'The page before\'s meta.next.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                    ['name' => 'since', 'in' => 'query', 'description' => 'A revision: what was sent or changed after it.', 'schema' => ['type' => 'integer', 'minimum' => 0]],
                ]],
                'post' => self::operation('messages.send', 'Send a message', '201', $message, ['body' => self::text(), 'replyTo' => ['type' => ['string', 'null'], 'format' => 'uuid']], ['body']),
            ],
            '/conversations/{id}/read' => [
                'parameters' => [$id],
                'post' => self::operation('conversations.read', 'Mark read up to a position', '204', null, ['position' => ['type' => 'integer', 'minimum' => 0]], ['position']),
            ],
            '/messages/{id}' => [
                'parameters' => [$id],
                'patch' => self::operation('messages.update', 'Edit a message of one\'s own', '200', $message, ['body' => self::text()], ['body']),
                'delete' => self::operation('messages.delete', 'Delete a message of one\'s own', '204'),
            ],
            '/messages/{id}/reactions/{emoji}' => [
                'parameters' => [$id, ['name' => 'emoji', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'enum' => array_values(array_unique(array_merge(...array_values(Emoji::groups()))))]]],
                'put' => self::operation('messages.react', 'React to a message', '204'),
                'delete' => self::operation('messages.unreact', 'Take one\'s reaction back', '204'),
            ],
        ];
        if ($caller->writesMessages()) {
            return $paths;
        }

        return array_filter(
            array_map(static fn (array $path): array => array_intersect_key($path, ['parameters' => true, 'get' => true]), $paths),
            static fn (array $path): bool => isset($path['get']),
        );
    }

    public function schemas(ApiCaller $caller): array
    {
        if (!$this->access->available()) {
            return [];
        }
        $integer = ['type' => 'integer'];
        $boolean = ['type' => 'boolean'];
        $member = self::ref('MessagingMember');

        return [
            'MessagingMember' => self::object(['id' => self::UUID, 'name' => ['type' => ['string', 'null']]]),
            'Conversation' => self::object([
                'id' => self::UUID,
                'kind' => ['type' => 'string', 'enum' => ['direct', 'group']],
                'title' => ['type' => 'string', 'description' => 'A group\'s name, or the other member\'s.'],
                'participants' => ['type' => 'array', 'items' => self::object(['id' => self::UUID, 'name' => ['type' => 'string'], 'me' => $boolean, 'active' => $boolean])],
                'lastPosition' => $integer,
                'lastReadPosition' => $integer,
                'unread' => $integer,
                'revision' => $integer,
                'lastMessageAt' => self::TIME,
                'lastMessage' => ['description' => 'In the list only.', 'anyOf' => [self::ref('Message'), ['type' => 'null']]],
                'manager' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'Not in the list. Who renames a group and takes others out of it.'],
            ]),
            'Message' => self::object([
                'id' => self::UUID,
                'conversation' => self::UUID,
                'position' => $integer,
                'revision' => $integer,
                'author' => ['anyOf' => [$member, ['type' => 'null']]],
                'mine' => $boolean,
                'workflow' => ['type' => ['string', 'null'], 'description' => 'The workflow that sent it in its author\'s name; null: they wrote it.'],
                'body' => ['type' => 'string', 'description' => 'Markdown; what it names as tokens, @[<kind>:<id>].'],
                'references' => ['type' => 'array', 'items' => self::object([
                    'token' => ['type' => 'string'],
                    'kind' => ['type' => 'string'],
                    'id' => ['type' => 'string'],
                    'name' => ['type' => ['string', 'null'], 'description' => 'Null when not available to the caller.'],
                    'url' => ['type' => ['string', 'null'], 'format' => 'uri'],
                ])],
                'replyTo' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'reactions' => ['type' => 'array', 'items' => self::object(['emoji' => ['type' => 'string'], 'mine' => $boolean, 'members' => ['type' => 'array', 'items' => $member]])],
                'createdAt' => self::TIME,
                'editedAt' => ['type' => ['string', 'null'], 'format' => 'date-time'],
                'deleted' => $boolean,
            ]),
        ];
    }

    /**
     * @param array<string, mixed>|null $answer null: none
     * @param array<string, mixed>|null $body   its properties; null: none
     * @param list<string>              $needed those required
     *
     * @return array<string, mixed>
     */
    private static function operation(string $id, string $summary, string $status, ?array $answer = null, ?array $body = null, array $needed = []): array
    {
        $operation = ['tags' => ['messages'], 'operationId' => $id, 'summary' => $summary];
        if (null !== $body) {
            $operation['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => $needed, 'properties' => $body]]]];
        }
        $operation['responses'] = [
            $status => ['description' => 'Done'] + (null === $answer ? [] : ['content' => ['application/json' => ['schema' => $answer]]]),
            'default' => self::PROBLEM,
        ];

        return $operation;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private static function page(array $item, array $meta = []): array
    {
        return self::object(['data' => ['type' => 'array', 'items' => $item]] + ([] === $meta ? [] : ['meta' => self::object($meta)]));
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>
     */
    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(): array
    {
        return ['type' => 'string', 'maxLength' => Conversations::MAX_TEXT];
    }

    /**
     * @return array<string, mixed>
     */
    private static function parameter(string $name): array
    {
        return ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => self::UUID];
    }

    /**
     * @return array<string, string>
     */
    private static function ref(string $schema): array
    {
        return ['$ref' => '#/components/schemas/'.$schema];
    }
}
