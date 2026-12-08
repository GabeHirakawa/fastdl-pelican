<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\MappedFile;
use GabeHirakawa\Fastdl\Sync\PathMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathMapperTest extends TestCase
{
    /** @return array<string, array{string, ?string, ?string}> */
    public static function paths(): array
    {
        return [
            'loose material' => ['materials/darkrp/logo.vmt', 'materials/darkrp/logo.vmt', null],
            'loose model keeps case' => ['models/Player/Custom/Medic.mdl', 'models/Player/Custom/Medic.mdl', null],
            'map file' => ['maps/rp_downtown_v4c.bsp', 'maps/rp_downtown_v4c.bsp', null],
            'addon content is flattened' => ['addons/m9k_weapons/sound/weapons/m9/fire.wav', 'sound/weapons/m9/fire.wav', null],
            'leading slash and dot segments' => ['/./materials//a.vtf', 'materials/a.vtf', null],
            'lua is never uploaded' => ['lua/autorun/config.lua', null, MappedFile::SKIP_NEVER],
            'addon lua is never uploaded' => ['addons/ulx/lua/ulx/init.lua', null, MappedFile::SKIP_NEVER],
            'cfg is never uploaded' => ['cfg/server.cfg', null, MappedFile::SKIP_NEVER],
            'data is never uploaded' => ['data/darkrp/players.txt', null, MappedFile::SKIP_NEVER],
            'unknown top folder' => ['screenshots/a.jpg', null, MappedFile::SKIP_NOT_CONTENT],
            'file directly in game dir' => ['steam.inf', null, MappedFile::SKIP_NOT_CONTENT],
            'addon metadata file' => ['addons/m9k_weapons/addon.json', null, MappedFile::SKIP_NOT_CONTENT],
            'blocked extension inside content' => ['materials/notes.txt', null, MappedFile::SKIP_BLOCKED_EXTENSION],
            'lua hidden in content folder' => ['materials/evil.lua', null, MappedFile::SKIP_BLOCKED_EXTENSION],
            'no extension' => ['models/README', null, MappedFile::SKIP_BLOCKED_EXTENSION],
            'parent traversal' => ['materials/../cfg/server.cfg', null, MappedFile::SKIP_INVALID],
            'traversal out of addon' => ['addons/x/../../cfg/a.vtf', null, MappedFile::SKIP_INVALID],
            'backslash' => ['materials\\a.vtf', null, MappedFile::SKIP_INVALID],
            'empty' => ['', null, MappedFile::SKIP_INVALID],
        ];
    }

    #[DataProvider('paths')]
    public function test_it_maps_server_paths_to_content_paths(string $source, ?string $content, ?string $reason): void
    {
        $mapped = (new PathMapper(Profiles::gmod()))->map($source);

        $this->assertSame($content, $mapped->contentPath);
        $this->assertSame($reason, $mapped->skipReason);
    }

    public function test_it_reports_the_addon_a_file_came_from(): void
    {
        $mapped = (new PathMapper(Profiles::gmod()))->map('addons/tfa_base/models/weapons/v_tfa.mdl');

        $this->assertSame('tfa_base', $mapped->addon);
        $this->assertSame('addons/tfa_base/models/weapons/v_tfa.mdl', $mapped->sourcePath);
    }

    public function test_browsable_folders(): void
    {
        $profile = Profiles::gmod();

        foreach (['', 'materials', 'materials/darkrp/hud', 'addons', 'addons/m9k', 'addons/m9k/models', 'addons/m9k/models/weapons'] as $path) {
            $this->assertTrue($profile->isBrowsable($path), $path);
        }

        foreach (['lua', 'cfg', 'data/darkrp', 'addons/ulx/lua', 'addons/ulx/lua/ulx', 'gamemodes', '../etc'] as $path) {
            $this->assertFalse($profile->isBrowsable($path), $path);
        }
    }
}
