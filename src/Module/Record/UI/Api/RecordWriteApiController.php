<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\Dto\FileUpload;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\CascadeTargets;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\Exception\TransitionRefused;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\RecordTransitionsInterface;
use App\Shared\Api\ApiCaller;
use App\Shared\Api\ApiProblemException;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The records of an object, written over the REST API (phases 2 and 3 of
 * docs/internal/rest-api-plan.md; docs/api.md, "Writing records"): created, changed (the
 * values given only), deleted, a status's transition taken. Through the record pipeline, as a
 * page writes: the same validation, restricted fields, workflows and notifications; the history
 * names the key ("by the API, key Shop sync").
 *
 * A body is JSON, {"values": {...}}, or multipart/form-data with the values as a JSON part
 * "values" and each file as a part "files[<field>]" (several, "files[<field>][]", for a field
 * taking several).
 */
#[Route('/api/v1/objects/{object}/records', name: 'api_record_', requirements: ['object' => ObjectApiController::OBJECT_REQUIREMENT])]
final class RecordWriteApiController extends AbstractController
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly RecordManagerInterface $records,
        private readonly RecordFinderInterface $finder,
        private readonly RecordTransitionsInterface $transitions,
        private readonly RecordActivityScopeInterface $activity,
        private readonly CascadeTargets $cascadeTargets,
        private readonly RecordJson $recordJson,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $object, Request $request): JsonResponse
    {
        $definition = $this->objectFor($object, RecordAction::Create);
        $values = $this->values($definition, $request, null);
        $record = $this->asKey(fn () => $this->records->create(new RecordInput($definition->name, $values)));

        return $this->json(
            $this->recordJson->one($definition, $record),
            Response::HTTP_CREATED,
            ['Location' => $this->generateUrl('api_record_show', ['object' => $definition->name, 'id' => $record->id], UrlGeneratorInterface::ABSOLUTE_URL)],
        );
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['PATCH'])]
    public function update(string $object, string $id, Request $request): JsonResponse
    {
        $definition = $this->objectFor($object, RecordAction::Update);
        $values = $this->values($definition, $request, $id);
        $record = $this->asKey(fn () => $this->records->update($id, new RecordInput($definition->name, $values)));

        return $this->json($this->recordJson->one($definition, $record));
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => KeyType::ROUTE_REQUIREMENT], methods: ['DELETE'])]
    public function delete(string $object, string $id): Response
    {
        $definition = $this->objectFor($object, RecordAction::Delete);
        // A cascade deletes records of other objects: it needs their delete permission too.
        foreach ($this->cascadeTargets->of($definition->name) as $target) {
            if (!$this->access->canRecords($target->name, RecordAction::Delete)) {
                throw new AccessDeniedHttpException(\sprintf('Deleting a "%s" deletes records of "%s" too, which this key may not delete.', $definition->name, $target->name));
            }
        }
        $this->asKey(fn () => $this->records->delete($definition->name, $id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/transitions/{field}/{name}', name: 'transition', requirements: ['id' => KeyType::ROUTE_REQUIREMENT, 'field' => '[a-z][a-z0-9_]*', 'name' => '[a-z][a-z0-9_]*'], methods: ['POST'])]
    public function transition(string $object, string $id, string $field, string $name): JsonResponse
    {
        $definition = $this->objectFor($object, RecordAction::Update);
        $record = $this->asKey(fn () => $this->transitions->apply($definition->name, $id, $field, $name));

        return $this->json($this->recordJson->one($definition, $record));
    }

    /**
     * The write, for the key: its history's path, and the pipeline's refusals as problems.
     *
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T
     */
    private function asKey(callable $write): mixed
    {
        $caller = $this->getUser();
        if (!$caller instanceof ApiCaller) {
            throw new AccessDeniedHttpException('An API key, a personal token or an application writes here.');
        }
        try {
            // A key writes as no one; a personal token or an application as its member, the signed-in user's identifier.
            $path = match (true) {
                $caller->app() => RecordActivityPath::ApiApp,
                $caller->personal() => RecordActivityPath::ApiToken,
                default => RecordActivityPath::Api,
            };

            return $this->activity->within(new RecordActivitySource($path, $caller->apiKeyId(), $caller->apiKeyName()), $write);
        } catch (RecordValidationFailed $e) {
            $errors = [];
            foreach ($e->errors as $field => $messages) {
                $errors['' === $field ? '_record' : $field] = $this->messages->transAll($messages);
            }
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, 'The record is not valid.', ['errors' => $errors], $e);
        } catch (RecordNotFound $e) {
            throw new NotFoundHttpException($e->getMessage(), $e);
        } catch (RecordDeleteRestricted $e) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, $this->messages->trans($e->text()), previous: $e);
        } catch (TransitionRefused $e) {
            throw new ApiProblemException(Response::HTTP_CONFLICT, $e->getMessage(), previous: $e);
        }
    }

    /**
     * The values of the body: {"values": {...}} in JSON, or the multipart "values" part and the
     * files, each one a field's.
     *
     * @return array<string, mixed>
     */
    private function values(ObjectDefinitionDto $object, Request $request, ?string $id): array
    {
        $multipart = 'form' === $request->getContentTypeFormat();
        if ($multipart) {
            $json = $request->request->getString('values', '{}');
            $body = ['values' => json_decode('' === $json ? '{}' : $json, true)];
        } elseif ('json' === $request->getContentTypeFormat()) {
            try {
                $body = $request->toArray();
            } catch (\Throwable $e) {
                throw new BadRequestHttpException('The body is not valid JSON.', $e);
            }
        } else {
            throw new UnsupportedMediaTypeHttpException('A record is written as application/json, or multipart/form-data with files.');
        }
        $given = $body['values'] ?? null;
        if (!\is_array($given) || ([] !== $given && array_is_list($given))) {
            throw new BadRequestHttpException('The body holds the record\'s values as an object: {"values": {"<field>": <value>, ...}}.');
        }
        $values = [];
        foreach ($given as $name => $value) {
            $values[(string) $name] = $value;
        }
        if ($multipart) {
            $values = $this->withUploads($object, $values, $request, $id);
        }
        $this->assertRowsWritable($object, $values);

        return $values;
    }

    /**
     * The rows of a field going through a junction object are records of the junction: given,
     * they need its read, create, update and delete permissions, and delete on whatever deleting
     * a row cascades to (the rule of the page's form, RecordFormFactory::junctionAccess()).
     *
     * @param array<string, mixed> $values
     */
    private function assertRowsWritable(ObjectDefinitionDto $object, array $values): void
    {
        foreach (array_keys($values) as $name) {
            $through = $object->hasField($name) ? $object->field($name)->manyToMany()?->through : null;
            if (null === $through) {
                continue;
            }
            $needed = [$through => RecordAction::data()];
            foreach (array_keys($this->cascadeTargets->of($through)) as $target) {
                $needed[$target] = [RecordAction::Delete];
            }
            foreach ($needed as $junction => $actions) {
                foreach ($actions as $action) {
                    if (!$this->access->canRecords($junction, $action)) {
                        throw new AccessDeniedHttpException(\sprintf('The rows of "%s" are records of "%s": this key may not %s those of "%s".', $name, $through, $action->value, $junction));
                    }
                }
            }
        }
    }

    /**
     * The files of a multipart body, into their fields: a field taking one file gets it; a field
     * taking several gets them after the ids its value lists (or, its value not given, after the
     * files the record holds).
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function withUploads(ObjectDefinitionDto $object, array $values, Request $request, ?string $id): array
    {
        $files = $request->files->all('files');
        foreach ($files as $name => $parts) {
            $name = (string) $name;
            if (!$object->hasField($name) || 'file' !== $object->field($name)->type) {
                throw new BadRequestHttpException(\sprintf('files[%s]: "%s" is no file field of "%s".', $name, $name, $object->name));
            }
            $uploads = array_map(
                static fn (UploadedFile $file): FileUpload => new FileUpload($file->getPathname(), $file->getClientOriginalName()),
                array_values(array_filter(\is_array($parts) ? $parts : [$parts], static fn (mixed $part): bool => $part instanceof UploadedFile && $part->isValid())),
            );
            if (null === $object->field($name)->fileList()) {
                if (1 !== \count($uploads)) {
                    throw new BadRequestHttpException(\sprintf('files[%s]: the field takes one file.', $name));
                }
                $values[$name] = $uploads[0];
                continue;
            }
            $kept = \array_key_exists($name, $values) ? $values[$name] : (null === $id ? [] : ($this->finder->find($object->name, $id)?->values[$name] ?? []));
            $values[$name] = [...(\is_array($kept) ? array_values($kept) : (null === $kept ? [] : [$kept])), ...$uploads];
        }

        return $values;
    }

    /**
     * The object, if it exists (404) and the key's role may do $action on its records (403).
     */
    private function objectFor(string $name, RecordAction $action): ObjectDefinitionDto
    {
        try {
            $object = $this->metadata->getObject($name);
        } catch (ObjectDefinitionNotFound $e) {
            throw new NotFoundHttpException(\sprintf('No object "%s".', $name), $e);
        }
        if (!$this->access->canRecords($object->name, $action)) {
            throw new AccessDeniedHttpException(\sprintf('This key may not %s the records of "%s".', $action->value, $object->name));
        }

        return $object;
    }
}
