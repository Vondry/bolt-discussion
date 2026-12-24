<?php

declare(strict_types=1);

namespace Bolt\Discussion\Controller;

use Bolt\Discussion\Service\BuiltAssets;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Streams the extension's Encore-built assets straight from the package's
 * public/build directory. This lets the extension work as a symlinked Composer
 * "path" repository without copying anything into the project's web root.
 */
#[AsController]
class AssetController
{
    private const HOUR = 3600;
    private const YEAR = 31536000;

    public function __construct(
        private readonly BuiltAssets $assets,
    ) {
    }

    #[Route('/discussion/asset/{file}', name: 'bolt_discussion_asset', methods: ['GET'], requirements: ['file' => '[A-Za-z0-9_\-\.]+'])]
    public function serve(string $file, Request $request): Response
    {
        $path = $this->assets->path($file);
        $version = $this->assets->version($file);
        if ($path === null || $version === null) {
            throw new NotFoundHttpException('Asset not found.');
        }

        $response = new BinaryFileResponse($path);
        $response->setPublic();
        $response->setEtag($version);
        $response->headers->set('Content-Type', (string) $this->assets->contentType($file));
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Only the URL of this very content may be kept for good: around an update, a page can
        // ask for a version that this server does not have.
        if (($request->query->all()['v'] ?? null) === $version) {
            $response->setMaxAge(self::YEAR);
            $response->setImmutable();
        } else {
            $response->setMaxAge(self::HOUR);
        }

        $response->isNotModified($request);

        return $response;
    }
}
