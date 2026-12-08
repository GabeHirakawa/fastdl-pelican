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

    /** @return array<string, GameProfile> */
    public static function all(): array
    {
        $config = require __DIR__ . '/../../config/fastdl.php';

        $profiles = [];
        foreach ($config['profiles'] as $id => $data) {
            $profiles[$id] = GameProfile::fromArray($id, $data);
        }

        return $profiles;
    }
}
