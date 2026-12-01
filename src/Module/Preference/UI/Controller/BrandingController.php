<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Controller;

use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Preference\Contract\BrandingFile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The files of the workspace's branding, to anyone (security.yaml): the sign-in page shows them.
 * Only the workspace's current ones, on its own host; their name changes with their bytes, so a
 * browser keeps them for good. An SVG, sanitized when it was stored, is served with a policy that
 * loads and runs nothing, should it be opened on its own.
 */
final class BrandingController extends AbstractController
{
    private const array TYPES = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp', 'ico' => 'image/vnd.microsoft.icon'];

    public function __construct(private readonly WorkspaceBranding $branding)
    {
    }

    #[Route('/branding/{kind}/{name}', name: 'app_branding_file', requirements: ['kind' => 'logo|foreground|background|favicon', 'name' => '[0-9a-f]{16}\.(svg|png|webp|ico)'], methods: ['GET'])]
    public function serve(string $kind, string $name): Response
    {
        $bytes = $this->branding->read(BrandingFile::from($kind), $name) ?? throw $this->createNotFoundException('No such file of the branding.');
        $response = new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => self::TYPES[pathinfo($name, \PATHINFO_EXTENSION)],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->setImmutable();

        return $response;
    }
}
