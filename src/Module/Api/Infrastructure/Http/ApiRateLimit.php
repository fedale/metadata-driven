<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Http;

use App\Module\Api\Application\Http\ApiProblem;
use App\Module\Api\Application\Security\ApiUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The requests of one API key, app.api.rate_limit a minute (config/packages/rate_limiter.yaml):
 * counted once the firewall (priority 8) has let the key in, a 429 with Retry-After beyond. Every
 * answer tells the client where it stands (RateLimit-Limit, RateLimit-Remaining).
 */
final class ApiRateLimit
{
    private const string ATTRIBUTE = '_api_rate_limit';

    public function __construct(
        private readonly Security $security,
        #[Autowire(service: 'limiter.api')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        // The other paths' firewall is lazy: asking for its user would load it on every page.
        $path = rawurldecode($event->getRequest()->getPathInfo());
        if (!$event->isMainRequest() || (!str_starts_with($path, ApiProblems::PATH_PREFIX) && ApiProblems::MCP_PATH !== $path)) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof ApiUser) {
            return;
        }
        $limit = $this->limiter->create($user->rateLimitKey())->consume();
        $event->getRequest()->attributes->set(self::ATTRIBUTE, $limit);
        if (!$limit->isAccepted()) {
            $event->setResponse(ApiProblem::response(
                Response::HTTP_TOO_MANY_REQUESTS,
                \sprintf('This key may make %d requests a minute.', $limit->getLimit()),
                headers: ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
            ));
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $limit = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        if ($limit instanceof RateLimit) {
            $event->getResponse()->headers->add([
                'RateLimit-Limit' => (string) $limit->getLimit(),
                'RateLimit-Remaining' => (string) $limit->getRemainingTokens(),
            ]);
        }
    }
}
