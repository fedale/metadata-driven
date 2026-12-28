<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Http;

use App\Module\Api\Application\Http\ApiProblem;
use App\Shared\Api\ApiProblemException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Every error of an /api/ request as problem details (RFC 9457), never an HTML page: an HTTP
 * exception with its status, its message and its headers (a 404, a 405, the firewall's 403); any
 * other a 500, its message shown in debug only.
 *
 * Priority -64: after the security's own listener (1) has turned an access refusal into its
 * HTTP exception, before the framework's error page (-128).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)]
final readonly class ApiProblems
{
    /** Compared with the decoded path, as the router and the firewall read it: "/%61pi/" is "/api/" too. */
    public const string PATH_PREFIX = '/api/';

    /** The MCP server's address: the API's callers, its own errors (JSON-RPC). */
    public const string MCP_PATH = '/mcp';

    public function __construct(
        #[Autowire('%kernel.debug%')]
        private bool $debug,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $path = rawurldecode($event->getRequest()->getPathInfo());
        // The MCP server's refusals outside JSON-RPC (turned off, a method not taken) too.
        if (!str_starts_with($path, self::PATH_PREFIX) && self::MCP_PATH !== $path) {
            return;
        }
        $exception = $event->getThrowable();
        if ($exception instanceof ApiProblemException) {
            $event->setResponse(ApiProblem::response($exception->status, $exception->getMessage(), $exception->extra));

            return;
        }
        if ($exception instanceof HttpExceptionInterface) {
            /** @var array<string, string> $headers */
            $headers = $exception->getHeaders();
            $previous = $exception->getPrevious();
            // A query or a body refused by its validation (#[MapQueryString], #[MapRequestPayload]):
            // each error by its parameter.
            $errors = [];
            if ($previous instanceof ValidationFailedException) {
                foreach ($previous->getViolations() as $violation) {
                    $errors[$violation->getPropertyPath()][] = (string) $violation->getMessage();
                }
            }
            $event->setResponse(ApiProblem::response(
                $exception->getStatusCode(),
                [] !== $errors ? 'The request is not valid.' : $exception->getMessage(),
                [] === $errors ? [] : ['errors' => $errors],
                $headers,
            ));

            return;
        }
        $event->setResponse(ApiProblem::response(500, $this->debug ? $exception->getMessage() : null));
    }
}
