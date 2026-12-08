<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\GameProfile;

final class Profiles
{
    public static function gmod(): GameProfile
    {
        $config = require __DIR__ . '/../../config/fastdl.php';

        return GameProfile::fromArray('gmod', $config['profiles']['gmod']);
    }
}
