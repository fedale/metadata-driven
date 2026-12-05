<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Module\File\Contract\Exception\FileNotFound;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Record\Application\ReadableFiles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A file of the records, downloaded with the key (a file's "url" in a record's JSON): one a
 * record the key may read holds, through a field it may read; any other a 404, the same as an
 * unknown one.
 */
final class FileApiController extends AbstractController
{
    public function __construct(
        private readonly ReadableFiles $readableFiles,
        private readonly FileStorageInterface $files,
    ) {
    }

    #[Route('/api/v1/files/{id}', name: 'api_file', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $file = $this->readableFiles->find($id) ?? throw new NotFoundHttpException('No such file.');
        try {
            $stream = $this->files->readStream($id);
        } catch (FileNotFound $e) {
            throw new NotFoundHttpException('No such file.', $e);
        }
        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', $file->mimeType);
        $response->headers->set('Content-Length', (string) $file->size);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->originalName, 'file'));

        return $response;
    }
}
