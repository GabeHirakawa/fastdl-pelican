<?php

namespace GabeHirakawa\Fastdl\Exceptions;

use RuntimeException;

/**
 * An error whose message is safe and useful to show to the person using the panel.
 */
class FastdlException extends RuntimeException
{
    /** @param array<string, string|int> $replace */
    public static function make(string $key, array $replace = []): self
    {
        return new self(trans('fastdl::strings.errors.' . $key, $replace));
    }
}
