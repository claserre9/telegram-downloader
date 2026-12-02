<?php

declare(strict_types=1);

namespace claserre9;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the React interface built by Vite into public/build: its hashed assets under /build/,
 * and index.html for every other page so the browser-side router can handle it.
 */
final class FrontendAssets
{
    private const TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'html' => 'text/html; charset=UTF-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
        'webp' => 'image/webp',
        'woff2' => 'font/woff2',
    ];

    public function __construct(private readonly string $buildDirectory)
    {
    }

    /** @param array<string, string> $args */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $path = ltrim($args['path'] ?? '', '/');

        if (str_starts_with($path, 'build/')) {
            $file = $this->fileInBuild(substr($path, strlen('build/')));
            if ($file === null) {
                return $response->withStatus(404);
            }
            // Vite puts a content hash in every asset name, so assets never change once published.
            $cache = str_starts_with($path, 'build/assets/') ? 'public, max-age=31536000, immutable' : 'no-cache';

            return $this->send($request, $response, $file, $cache);
        }

        // A missing file (favicon.ico, an old /style.css link…) is not a page of the app.
        if (str_contains(basename($path), '.')) {
            return $response->withStatus(404);
        }

        $index = $this->fileInBuild('index.html');
        if ($index === null) {
            $response->getBody()->write(
                "The web interface has not been built yet.\n"
                . "Run: npm --prefix frontend ci && npm --prefix frontend run build\n"
            );

            return $response->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
        }

        return $this->send($request, $response, $index, 'no-cache');
    }

    private function fileInBuild(string $relativePath): ?string
    {
        $root = realpath($this->buildDirectory);
        $file = realpath($this->buildDirectory . '/' . $relativePath);
        if ($root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $file;
    }

    private function send(Request $request, Response $response, string $file, string $cache): Response
    {
        $contents = file_get_contents($file);
        if ($contents === false) {
            return $response->withStatus(404);
        }
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        $response = $response
            ->withHeader('Content-Type', self::TYPES[$extension] ?? 'application/octet-stream')
            ->withHeader('Content-Length', (string) strlen($contents))
            ->withHeader('Cache-Control', $cache)
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if ($request->getMethod() !== 'HEAD') {
            $response->getBody()->write($contents);
        }

        return $response;
    }
}
