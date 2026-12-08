<?php

namespace GabeHirakawa\Fastdl\Sync;

/**
 * Keeps one managed sv_downloadurl line in a server config file.
 */
final class ConfigLine
{
    public const MARKER = '// managed by FastDL Sync';

    /**
     * Returns the file content with exactly one managed line for the URL. Other
     * active sv_downloadurl lines are commented out so they cannot override it.
     */
    public static function set(string $content, string $url): string
    {
        $managed = 'sv_downloadurl "' . str_replace('"', '', $url) . '" ' . self::MARKER;
        $newline = str_contains($content, "\r\n") ? "\r\n" : "\n";

        $out = [];
        $placed = false;

        foreach (self::lines($content) as $line) {
            if (self::isManaged($line)) {
                if (!$placed) {
                    $out[] = $managed;
                    $placed = true;
                }

                continue;
            }

            if (self::isActiveSetting($line)) {
                $out[] = '// ' . ltrim($line) . ' (replaced by FastDL Sync)';

                continue;
            }

            $out[] = $line;
        }

        if (!$placed) {
            while ($out !== [] && trim((string) end($out)) === '') {
                array_pop($out);
            }

            if ($out !== []) {
                $out[] = '';
            }

            $out[] = $managed;
        }

        return implode($newline, $out) . $newline;
    }

    /** Returns the file content without the managed line. */
    public static function remove(string $content): string
    {
        if (!str_contains($content, self::MARKER)) {
            return $content;
        }

        $newline = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $out = array_values(array_filter(self::lines($content), fn (string $line) => !self::isManaged($line)));

        return $out === [] ? '' : implode($newline, $out) . $newline;
    }

    /** @return string[] */
    private static function lines(string $content): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    private static function isManaged(string $line): bool
    {
        return str_contains($line, self::MARKER);
    }

    private static function isActiveSetting(string $line): bool
    {
        return preg_match('/^\s*"?sv_downloadurl"?(\s|$)/i', $line) === 1;
    }
}
