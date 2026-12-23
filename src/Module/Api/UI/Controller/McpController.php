<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\Mcp\McpServer;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Portal\Contract\PortalPrincipalInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The workspace's MCP server, /mcp (docs/mcp.md): behind the api firewall, so a key, a personal
 * token or an application's token opens it, each acting as on the REST API. The JSON-RPC
 * messages are read by McpServer itself, not bound by #[MapRequestPayload]: the protocol answers
 * a body it can't read with its own errors (-32700, -32600), not problem details.
 */
final class McpController extends AbstractController
{
    public function __construct(
        private readonly McpServer $server,
        private readonly McpSwitch $switch,
    ) {
    }

    #[Route('/mcp', name: 'mcp', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->switch->enabled()) {
            throw new NotFoundHttpException('The MCP server is turned off in this workspace.');
        }
        // A portal's application calls the REST API: the MCP server's tools are the back office's
        // (the model, drafts, workflows), never a portal user's.
        if ($this->getUser() instanceof PortalPrincipalInterface) {
            throw $this->createAccessDeniedException('A portal application calls the REST API, not the MCP server.');
        }

        return $this->server->handle($request);
    }

    /** No stream to open (GET) and no session to end (DELETE): one POST, one answer. */
    #[Route('/mcp', name: 'mcp_other', methods: ['GET', 'DELETE'])]
    public function other(): Response
    {
        return new Response(null, Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
    }
}
