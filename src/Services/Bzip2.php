<?php

namespace GabeHirakawa\Fastdl\Services;

use GabeHirakawa\Fastdl\Exceptions\FastdlException;

/**
 * bzip2 compression for the panel relay. The official panel image ships ext-bz2;
 * the bzip2 binary is used when the extension is missing.
 */
class Bzip2
{
    public static function compress(string $source, string $destination): void
    {
        if (function_exists('bzopen')) {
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

            return;
        }

        $command = sprintf('bzip2 -9 -c %s > %s', escapeshellarg($source), escapeshellarg($destination));
        exec($command, $output, $status);

        if ($status !== 0) {
            throw FastdlException::make('compress_failed');
        }
    }
}
