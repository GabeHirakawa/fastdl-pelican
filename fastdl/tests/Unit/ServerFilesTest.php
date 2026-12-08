<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\ConfigLine;
use GabeHirakawa\Fastdl\Sync\ResourceList;
use PHPUnit\Framework\TestCase;

final class ServerFilesTest extends TestCase
{
    public function test_resource_list_skips_maps_and_duplicates(): void
    {
        $paths = ResourceList::paths([
            'sound/radio/intro.mp3',
            'materials/darkrp/hud/wallet.vtf',
            'Materials/DarkRP/hud/wallet.vtf',
            'maps/rp_downtown.bsp',
            'materials/bad"name.vtf',
            '',
        ], ['maps']);

        $this->assertSame(['materials/darkrp/hud/wallet.vtf', 'sound/radio/intro.mp3'], array_map('strtolower', $paths));
        $this->assertCount(2, $paths);
    }

    public function test_resource_list_renders_one_line_per_file(): void
    {
        $lua = ResourceList::render(['materials/a.vtf', 'sound/b.mp3']);

        $this->assertStringContainsString('if not SERVER then return end', $lua);
        $this->assertStringContainsString("resource.AddSingleFile(\"materials/a.vtf\")\n", $lua);
        $this->assertSame(2, substr_count($lua, 'resource.AddSingleFile('));
        $this->assertStringEndsWith("\n", $lua);
    }

    public function test_config_line_is_appended_once(): void
    {
        $once = ConfigLine::set("hostname \"My server\"\nsv_lan 0\n", 'https://dl.example.com/gmod/');
        $this->assertSame("hostname \"My server\"\nsv_lan 0\n\nsv_downloadurl \"https://dl.example.com/gmod/\" " . ConfigLine::MARKER . "\n", $once);

        $this->assertSame($once, ConfigLine::set($once, 'https://dl.example.com/gmod/'), 'setting the same URL again changes nothing');
    }

    public function test_config_line_replaces_its_own_line_and_disables_others(): void
    {
        $before = "sv_downloadurl \"http://old.example.com\"\r\nhostname x\r\nsv_downloadurl \"https://a/\" " . ConfigLine::MARKER . "\r\n// sv_downloadurl \"commented\"\r\n";
        $after = ConfigLine::set($before, 'https://b/');

        $this->assertStringContainsString("// sv_downloadurl \"http://old.example.com\" (replaced by FastDL Sync)\r\n", $after);
        $this->assertStringContainsString("sv_downloadurl \"https://b/\" " . ConfigLine::MARKER . "\r\n", $after);
        $this->assertStringNotContainsString('https://a/', $after);
        $this->assertStringContainsString("// sv_downloadurl \"commented\"\r\n", $after);
        $this->assertSame(1, preg_match_all('/^sv_downloadurl/m', $after));
    }

    public function test_config_line_works_on_an_empty_file(): void
    {
        $this->assertSame('sv_downloadurl "https://b/" ' . ConfigLine::MARKER . "\n", ConfigLine::set('', 'https://b/'));
    }

    public function test_config_line_can_be_removed(): void
    {
        $with = ConfigLine::set("hostname x\n", 'https://b/');

        $this->assertSame("hostname x\n\n", ConfigLine::remove($with));
        $this->assertSame("hostname x\n", ConfigLine::remove("hostname x\n"));
    }
}
