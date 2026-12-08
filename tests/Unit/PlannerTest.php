<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\ManifestRecord;
use GabeHirakawa\Fastdl\Sync\PathMapper;
use GabeHirakawa\Fastdl\Sync\PlanEntry;
use GabeHirakawa\Fastdl\Sync\Planner;
use GabeHirakawa\Fastdl\Sync\ScannedFile;
use GabeHirakawa\Fastdl\Sync\Selection;
use PHPUnit\Framework\TestCase;

final class PlannerTest extends TestCase
{
    /**
     * @param  string[]  $includes
     * @param  string[]  $excludes
     */
    private function planner(array $includes, array $excludes = [], int $maxSize = 0, string $prefix = 'gmod/'): Planner
    {
        return new Planner(new PathMapper(Profiles::gmod()), new Selection($includes, $excludes), $prefix, $maxSize);
    }

    /**
     * @param  PlanEntry[]  $entries
     * @return array<string, string[]>
     */
    private function byAction(array $entries): array
    {
        $grouped = [];
        foreach ($entries as $entry) {
            $grouped[$entry->action][] = $entry->objectKey;
        }

        return $grouped;
    }

    public function test_only_selected_content_is_planned(): void
    {
        $entries = $this->planner(['materials/darkrp', 'maps/rp_downtown_v4c.bsp'])->plan([
            new ScannedFile('materials/darkrp/logo.vmt', 100, 10),
            new ScannedFile('materials/vgui/stock.vtf', 100, 10),
            new ScannedFile('maps/rp_downtown_v4c.bsp', 5000, 10),
            new ScannedFile('maps/gm_construct.bsp', 5000, 10),
            new ScannedFile('materials/darkrp/readme.txt', 5, 10),
        ], []);

        $this->assertSame([
            PlanEntry::UPLOAD_NEW => ['gmod/maps/rp_downtown_v4c.bsp.bz2', 'gmod/materials/darkrp/logo.vmt.bz2'],
        ], $this->byAction($entries));
    }

    public function test_incremental_diff_against_the_manifest(): void
    {
        $manifest = [
            'gmod/materials/a.vtf.bz2' => new ManifestRecord('gmod/materials/a.vtf.bz2', 'materials/a.vtf', 100, 10),
            'gmod/materials/b.vtf.bz2' => new ManifestRecord('gmod/materials/b.vtf.bz2', 'materials/b.vtf', 100, 10),
            'gmod/materials/c.vtf.bz2' => new ManifestRecord('gmod/materials/c.vtf.bz2', 'materials/c.vtf', 100, 10),
            'gmod/materials/gone.vtf.bz2' => new ManifestRecord('gmod/materials/gone.vtf.bz2', 'materials/gone.vtf', 100, 10),
        ];

        $entries = $this->planner(['materials'])->plan([
            new ScannedFile('materials/a.vtf', 100, 10),  // same
            new ScannedFile('materials/b.vtf', 100, 11),  // newer mtime
            new ScannedFile('materials/c.vtf', 101, 10),  // other size
            new ScannedFile('materials/d.vtf', 100, 10),  // new
        ], $manifest);

        $this->assertSame([
            PlanEntry::UNCHANGED => ['gmod/materials/a.vtf.bz2'],
            PlanEntry::UPLOAD_CHANGED => ['gmod/materials/b.vtf.bz2', 'gmod/materials/c.vtf.bz2'],
            PlanEntry::UPLOAD_NEW => ['gmod/materials/d.vtf.bz2'],
            PlanEntry::DELETE => ['gmod/materials/gone.vtf.bz2'],
        ], $this->byAction($entries));
    }

    public function test_unticking_a_folder_plans_its_objects_for_removal(): void
    {
        $manifest = [
            'gmod/materials/keep/a.vtf.bz2' => new ManifestRecord('gmod/materials/keep/a.vtf.bz2', 'materials/keep/a.vtf', 1, 1),
            'gmod/materials/drop/b.vtf.bz2' => new ManifestRecord('gmod/materials/drop/b.vtf.bz2', 'materials/drop/b.vtf', 1, 1),
        ];

        $entries = $this->planner(['materials'], ['materials/drop'])->plan([
            new ScannedFile('materials/keep/a.vtf', 1, 1),
            new ScannedFile('materials/drop/b.vtf', 1, 1),
        ], $manifest);

        $this->assertSame([
            PlanEntry::UNCHANGED => ['gmod/materials/keep/a.vtf.bz2'],
            PlanEntry::DELETE => ['gmod/materials/drop/b.vtf.bz2'],
        ], $this->byAction($entries));
    }

    public function test_addons_are_flattened_and_loose_files_win_collisions(): void
    {
        $entries = $this->planner(['addons', 'models'])->plan([
            new ScannedFile('addons/zeta/models/weapons/v_m9.mdl', 300, 1),
            new ScannedFile('addons/alpha/models/weapons/v_m9.mdl', 200, 1),
            new ScannedFile('models/weapons/v_m9.mdl', 100, 1),
            new ScannedFile('addons/zeta/sound/fire.wav', 50, 1),
            new ScannedFile('addons/zeta/lua/autorun/x.lua', 50, 1),
        ], []);

        $uploads = array_values(array_filter($entries, fn (PlanEntry $entry) => $entry->isUpload()));
        $this->assertCount(2, $uploads);
        $this->assertSame('gmod/models/weapons/v_m9.mdl.bz2', $uploads[0]->objectKey);
        $this->assertSame('models/weapons/v_m9.mdl', $uploads[0]->sourcePath);
        $this->assertSame('gmod/sound/fire.wav.bz2', $uploads[1]->objectKey);

        $skipped = array_values(array_filter($entries, fn (PlanEntry $entry) => $entry->action === PlanEntry::SKIP));
        $this->assertCount(2, $skipped);
        foreach ($skipped as $entry) {
            $this->assertSame(PlanEntry::REASON_COLLISION, $entry->reason);
        }
    }

    public function test_collision_between_addons_does_not_depend_on_listing_order(): void
    {
        $files = [
            new ScannedFile('addons/zeta/materials/a.vtf', 1, 1),
            new ScannedFile('addons/alpha/materials/a.vtf', 2, 1),
        ];

        foreach ([$files, array_reverse($files)] as $order) {
            $entries = $this->planner(['addons'])->plan($order, []);
            $upload = array_values(array_filter($entries, fn (PlanEntry $entry) => $entry->isUpload()))[0];
            $this->assertSame('addons/alpha/materials/a.vtf', $upload->sourcePath);
        }
    }

    public function test_a_file_that_moved_into_an_addon_is_uploaded_again(): void
    {
        $manifest = ['gmod/materials/a.vtf.bz2' => new ManifestRecord('gmod/materials/a.vtf.bz2', 'materials/a.vtf', 1, 1)];

        $entries = $this->planner(['addons'])->plan([new ScannedFile('addons/pack/materials/a.vtf', 1, 1)], $manifest);

        $this->assertSame([PlanEntry::UPLOAD_CHANGED => ['gmod/materials/a.vtf.bz2']], $this->byAction($entries));
    }

    public function test_oversized_and_empty_files_are_skipped_and_not_kept(): void
    {
        $manifest = ['gmod/maps/huge.bsp.bz2' => new ManifestRecord('gmod/maps/huge.bsp.bz2', 'maps/huge.bsp', 10, 1)];

        $entries = $this->planner(['maps'], [], 1000)->plan([
            new ScannedFile('maps/huge.bsp', 1001, 2),
            new ScannedFile('maps/ok.bsp', 1000, 2),
            new ScannedFile('maps/empty.bsp', 0, 2),
        ], $manifest);

        $grouped = $this->byAction($entries);
        $this->assertSame(['gmod/maps/ok.bsp.bz2'], $grouped[PlanEntry::UPLOAD_NEW]);
        $this->assertSame(['gmod/maps/empty.bsp.bz2', 'gmod/maps/huge.bsp.bz2'], $grouped[PlanEntry::SKIP]);
        $this->assertSame(['gmod/maps/huge.bsp.bz2'], $grouped[PlanEntry::DELETE]);
    }

    public function test_per_server_prefix_and_plain_suffix(): void
    {
        $planner = new Planner(new PathMapper(Profiles::gmod()), new Selection(['sound']), 'gmod/1a2b3c4d/', 0, '');

        $entries = $planner->plan([new ScannedFile('sound/radio/intro.mp3', 1, 1)], []);

        $this->assertSame('gmod/1a2b3c4d/sound/radio/intro.mp3', $entries[0]->objectKey);
    }

    public function test_empty_selection_removes_everything_this_server_uploaded(): void
    {
        $manifest = ['gmod/materials/a.vtf.bz2' => new ManifestRecord('gmod/materials/a.vtf.bz2', 'materials/a.vtf', 1, 1)];

        $entries = $this->planner([])->plan([new ScannedFile('materials/a.vtf', 1, 1)], $manifest);

        $this->assertSame([PlanEntry::DELETE => ['gmod/materials/a.vtf.bz2']], $this->byAction($entries));
    }
}
