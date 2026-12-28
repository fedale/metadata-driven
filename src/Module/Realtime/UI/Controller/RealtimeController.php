<?php

declare(strict_types=1);

namespace App\Module\Realtime\UI\Controller;

use App\Module\Realtime\Application\RealtimeHub;
use App\Module\User\Contract\UserManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Lets the page of who is signed in listen to the hub, for an hour: its address, and the cookie the
 * hub asks for. Asked by assets/realtime.js, again when the hour is over.
 */
#[IsGranted('IS_AUTHENTICATED')]
final class RealtimeController extends AbstractController
{
    #[Route('/realtime', name: 'realtime_subscribe', methods: ['GET'])]
    public function __invoke(Request $request, RealtimeHub $hub, UserManagerInterface $users): JsonResponse
    {
        $email = $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
        $userId = $hub->isSet() ? $users->profile($email)->userId : null;
        if (null === $userId) {
            throw $this->createNotFoundException('Nothing to listen to.');
        }
        $response = new JsonResponse([
            'url' => RealtimeHub::PATH.'?'.http_build_query(['match' => $hub->topic($userId)]),
            'seconds' => RealtimeHub::LIFETIME,
        ]);
        // Of this host alone, a workspace's own domain included, and sent to the hub only.
        $response->headers->setCookie(new Cookie(RealtimeHub::COOKIE, $hub->subscriberToken($userId), time() + RealtimeHub::LIFETIME, RealtimeHub::PATH, secure: $request->isSecure(), httpOnly: true, sameSite: Cookie::SAMESITE_STRICT));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
