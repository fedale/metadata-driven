<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\Exception\TransitionRefused;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use App\Module\Record\UI\Api\ApiWriteAccess;
use App\Shared\Mcp\McpCaller;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * What the writing tools of the MCP server share, as the REST API writes (RecordWriteApiController):
 * the caller's right to write at all and to do the action, the record pipeline's refusals told
 * to the assistant, and the history's path, mcp, naming the key, token or application.
 */
final readonly class McpRecordWrites
{
    public function __construct(
        private ApiWriteAccess $access,
        private RecordActivityScopeInterface $activity,
        private MessageTranslator $messages,
        private McpCallers $callers,
    ) {
    }

    /**
     * The object, if the caller may write and do $action on its records.
     *
     * @throws McpToolFailed
     */
    public function object(string $name, RecordAction $action): ObjectDefinitionDto
    {
        $this->caller();
        try {
            $object = $this->access->objectFor($name, $action);
            if (RecordAction::Delete === $action) {
                $this->access->assertDeletable($object);
            }

            return $object;
        } catch (HttpExceptionInterface $e) {
            throw new McpToolFailed(self::asCaller($e->getMessage()), 0, $e);
        }
    }

    /**
     * The values given, checked: an object of field names, and the junction's permissions for
     * the rows of a many-to-many through one.
     *
     * @return array<string, mixed>
     *
     * @throws McpToolFailed
     */
    public function values(ObjectDefinitionDto $object, mixed $given): array
    {
        $values = [];
        foreach (\is_array($given) ? $given : [] as $name => $value) {
            $values[(string) $name] = $value;
        }
        try {
            $this->access->assertRowsWritable($object, $values);
        } catch (HttpExceptionInterface $e) {
            throw new McpToolFailed(self::asCaller($e->getMessage()), 0, $e);
        }

        return $values;
    }

    /**
     * The write, for the caller: the history's path, and the pipeline's refusals as a tool's.
     *
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T
     *
     * @throws McpToolFailed
     */
    public function write(callable $write): mixed
    {
        $caller = $this->caller();
        try {
            $path = $caller->assistant ? RecordActivityPath::Assistant : RecordActivityPath::Mcp;

            return $this->activity->within(new RecordActivitySource($path, $caller->ref, $caller->label), $write);
        } catch (RecordValidationFailed $e) {
            $lines = [];
            foreach ($e->errors as $field => $messages) {
                $lines[] = ('' === $field ? 'The record' : $field).': '.implode(' ', $this->messages->transAll($messages));
            }
            throw new McpToolFailed('The record is not valid. '.implode(' ', $lines), 0, $e);
        } catch (RecordNotFound $e) {
            throw new McpToolFailed($e->getMessage().' (or not one you may see).', 0, $e);
        } catch (RecordDeleteRestricted $e) {
            throw new McpToolFailed($this->messages->trans($e->text()), 0, $e);
        } catch (TransitionRefused $e) {
            throw new McpToolFailed($e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws McpToolFailed a caller that may only read
     */
    private function caller(): McpCaller
    {
        $caller = $this->callers->current();
        if (null === $caller) {
            throw new McpToolFailed('An API key, a personal token, an application or the assistant of the application writes here.');
        }
        if (!$caller->writes) {
            throw new McpToolFailed('This connection may only read: its token or application was given reading only (records:read). Connect again allowing it to write.');
        }

        return $caller;
    }

    private static function asCaller(string $message): string
    {
        return str_replace('This key may not', 'You may not', $message);
    }
}
