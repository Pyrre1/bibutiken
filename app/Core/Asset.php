<?php

/**
 * CSS/JS URLs with the file's change time as version (152): after an update the browser fetches
 * the new file instead of running its cached copy against new PHP.
 */
final class Asset
{
    private const PUBLIC_DIR = __DIR__ . '/../../public';

    /** @param string $path site path, e.g. /assets/js/admin-orders.js */
    public static function url(string $path): string
    {
        $file = self::PUBLIC_DIR . $path;
        if (!is_file($file)) {
            // A missing file is a deploy bug; the page still renders, the log says which file
            error_log('Asset not found: ' . $path);
            return $path;
        }
        return $path . '?v=' . filemtime($file);
    }
}
