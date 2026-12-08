<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Builds the bucket prefix and the matching sv_downloadurl for a server.
 */
final class KeyLayout
{
    public const SHARED = 'shared';

    public const PER_SERVER = 'per_server';

    /** Source engine limit for the sv_downloadurl convar. */
    public const MAX_URL_LENGTH = 127;

    public static function prefix(string $layout, string $game, string $serverShortId): string
    {
        return $layout === self::PER_SERVER ? "$game/$serverShortId/" : "$game/";
    }

    public static function downloadUrl(string $publicBaseUrl, string $prefix): string
    {
        return rtrim($publicBaseUrl, '/') . '/' . $prefix;
    }

    public static function isUrlTooLong(string $url): bool
    {
        return strlen($url) > self::MAX_URL_LENGTH;
    }
}
