<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\PathMapper;
use PHPUnit\Framework\TestCase;

final class ProfilesTest extends TestCase
{
    public function test_every_profile_is_complete(): void
    {
        $profiles = Profiles::all();
        $this->assertSame(['gmod', 'css', 'tf2', 'csgo', 'l4d2', 'hl2dm', 'dods'], array_keys($profiles));

        foreach ($profiles as $id => $profile) {
            $this->assertNotSame('', $profile->gameDir, $id);
            $this->assertContains('maps', $profile->folders, $id);
            $this->assertTrue($profile->isNever('cfg'), "$id must never sync cfg");
            $this->assertTrue($profile->isBlockedExtension('x.cfg'), $id);
            $this->assertSame('cfg/server.cfg', $profile->configFile, $id);
        }
    }

    public function test_only_gmod_has_a_lua_list(): void
    {
        foreach (Profiles::all() as $id => $profile) {
            $this->assertSame($id === 'gmod', $profile->resourceList !== null, $id);
        }
    }

    public function test_each_egg_name_finds_its_own_profile(): void
    {
        $eggs = [
            "Garry's Mod" => 'gmod',
            'Counter-Strike: Source' => 'css',
            'Team Fortress 2' => 'tf2',
            'Counter-Strike: Global Offensive' => 'csgo',
            'Left 4 Dead 2' => 'l4d2',
            'Half-Life 2: Deathmatch' => 'hl2dm',
            'Day of Defeat: Source' => 'dods',
        ];

        foreach ($eggs as $egg => $expected) {
            $found = null;
            foreach (Profiles::all() as $id => $profile) {
                if ($profile->matchesEgg([strtolower($egg)])) {
                    $found = $id;
                    break;
                }
            }

            $this->assertSame($expected, $found, $egg);
        }
    }

    public function test_custom_folders_are_flattened_like_addons(): void
    {
        $tf2 = Profiles::all()['tf2'];
        $mapped = (new PathMapper($tf2))->map('custom/my_hud/materials/hud/logo.vtf');

        $this->assertNull($mapped->skipReason);
        $this->assertSame('materials/hud/logo.vtf', $mapped->contentPath);

        // SourceMod lives in addons/, which is never content for these games
        $this->assertNotNull((new PathMapper($tf2))->map('addons/sourcemod/plugins/admin.smx')->skipReason);
        $this->assertFalse($tf2->isBrowsable('addons'));
    }
}
