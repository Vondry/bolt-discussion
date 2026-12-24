<?php

declare(strict_types=1);

namespace Bolt\Discussion\Service;

/**
 * The built files in the package's public/build directory.
 */
class BuiltAssets
{
    private const CONTENT_TYPES = [
        'discussion.js' => 'application/javascript',
        'discussion.css' => 'text/css',
    ];

    /**
     * The absolute path of a file that may be served, or null.
     */
    public function path(string $file): ?string
    {
        if (! isset(self::CONTENT_TYPES[$file])) {
            return null;
        }

        $directory = realpath(\dirname(__DIR__, 2) . '/public/build');
        if ($directory === false) {
            return null;
        }

        // Require the resolved file to be a direct child of the build directory. This rejects
        // symlinks pointing outside that directory.
        $path = realpath($directory . DIRECTORY_SEPARATOR . $file);

        return $path !== false && \dirname($path) === $directory && is_file($path) ? $path : null;
    }

    public function contentType(string $file): ?string
    {
        return self::CONTENT_TYPES[$file] ?? null;
    }

    /**
     * Changes with the content of the file, for its URL and ETag.
     */
    public function version(string $file): ?string
    {
        $path = $this->path($file);
        $hash = $path === null ? false : hash_file('xxh128', $path);

        return $hash === false ? null : mb_substr($hash, 0, 12);
    }
}
