<?php

namespace GabeHirakawa\Fastdl\Services;

use GabeHirakawa\Fastdl\Exceptions\FastdlException;

/**
 * bzip2 compression for the panel relay. Needs PHP's bz2 extension, which the official
 * panel image ships. Nodes with an agent never use this.
 */
class Bzip2
{
    public static function available(): bool
    {
        return function_exists('bzopen');
    }

    public static function compress(string $source, string $destination): void
    {
        if (!self::available()) {
            throw FastdlException::make('bz2_missing');
        }

        $in = fopen($source, 'rb');
        $out = bzopen($destination, 'w');

        if ($in === false || $out === false) {
            throw FastdlException::make('compress_failed');
        }

        try {
            while (!feof($in)) {
                $chunk = fread($in, 1024 * 1024);
                if ($chunk === false || ($chunk !== '' && bzwrite($out, $chunk) === false)) {
                    throw FastdlException::make('compress_failed');
                }
            }
        } finally {
            fclose($in);
            bzclose($out);
        }
    }
}
