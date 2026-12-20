<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\UI\Api\ReadableApiObject;
use App\Shared\Api\ApiCaller;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * What the record tools of the MCP server share: an object, a record, as their caller may read
 * them, a refusal told to the assistant.
 */
final readonly class McpObjects
{
    public function __construct(
        private ReadableApiObject $objects,
        private RecordFinderInterface $finder,
        private Security $security,
    ) {
    }

    /**
     * @throws McpToolFailed no such object, or one whose records the caller may not read
     */
    public function object(string $name): ObjectDefinitionDto
    {
        try {
            return $this->objects->get($name);
        } catch (HttpExceptionInterface $e) {
            throw new McpToolFailed(str_replace('This key may not', 'You may not', $e->getMessage()).' Call list_objects for those you may read.', 0, $e);
        }
    }

    /**
     * @throws McpToolFailed
     */
    public function record(ObjectDefinitionDto $object, string $id): RecordOutput
    {
        return $this->finder->find($object->name, $id) ?? throw new McpToolFailed(\sprintf('No record "%s" of "%s" (or none you may read).', $id, $object->name));
    }

    /**
     * A text argument: the server checked its type against the tool's schema before the call.
     */
    public static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /** Whether the caller may write at all: a read-only token or application may not. */
    public function writes(): bool
    {
        $caller = $this->security->getUser();

        return !$caller instanceof ApiCaller || $caller->writes();
    }
}
