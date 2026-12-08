<?php

namespace GabeHirakawa\Fastdl\Tests\Unit;

use GabeHirakawa\Fastdl\Sync\Selection;
use PHPUnit\Framework\TestCase;

final class SelectionTest extends TestCase
{
    public function test_nothing_is_selected_by_default(): void
    {
        $selection = new Selection();

        $this->assertFalse($selection->isSelected('materials/a.vtf'));
        $this->assertSame(Selection::UNCHECKED, $selection->state('materials'));
        $this->assertTrue($selection->isEmpty());
    }

    public function test_ticking_a_folder_selects_everything_below_it(): void
    {
        $selection = new Selection();
        $selection->set('materials/darkrp', true);

        $this->assertTrue($selection->isSelected('materials/darkrp/hud/wallet.vtf'));
        $this->assertFalse($selection->isSelected('materials/vgui/x.vtf'));
        $this->assertFalse($selection->isSelected('materials/darkrp_other/x.vtf'), 'a sibling with the same name prefix is not selected');
        $this->assertSame(Selection::CHECKED, $selection->state('materials/darkrp'));
        $this->assertSame(Selection::CHECKED, $selection->state('materials/darkrp/hud'));
        $this->assertSame(Selection::PARTIAL, $selection->state('materials'));
        $this->assertSame(Selection::PARTIAL, $selection->state(''));
        $this->assertSame(Selection::UNCHECKED, $selection->state('models'));
    }

    public function test_unticking_a_child_and_reticking_a_grandchild(): void
    {
        $selection = new Selection();
        $selection->set('materials', true);
        $selection->set('materials/vgui', false);
        $selection->set('materials/vgui/custom/logo.vtf', true);

        $this->assertTrue($selection->isSelected('materials/darkrp/a.vtf'));
        $this->assertFalse($selection->isSelected('materials/vgui/gradient.vtf'));
        $this->assertTrue($selection->isSelected('materials/vgui/custom/logo.vtf'));
        $this->assertFalse($selection->isSelected('materials/vgui/custom/other.vtf'));

        $this->assertSame(Selection::PARTIAL, $selection->state('materials'));
        $this->assertSame(Selection::PARTIAL, $selection->state('materials/vgui'));
        $this->assertSame(Selection::PARTIAL, $selection->state('materials/vgui/custom'));
        $this->assertSame(Selection::CHECKED, $selection->state('materials/vgui/custom/logo.vtf'));
        $this->assertSame(Selection::CHECKED, $selection->state('materials/darkrp'));

        $this->assertSame(['materials', 'materials/vgui/custom/logo.vtf'], $selection->includes());
        $this->assertSame(['materials/vgui'], $selection->excludes());
        $this->assertSame(['materials'], $selection->roots());
    }

    public function test_setting_a_folder_replaces_the_rules_below_it(): void
    {
        $selection = new Selection(['materials', 'materials/vgui/custom'], ['materials/vgui']);
        $selection->set('materials', false);

        $this->assertSame([], $selection->includes());
        $this->assertSame([], $selection->excludes());

        $selection->set('models/player', true);
        $selection->set('models', true);
        $this->assertSame(['models'], $selection->includes());
    }

    public function test_redundant_and_unsafe_rules_are_dropped_on_load(): void
    {
        $selection = new Selection(
            ['materials', 'materials/darkrp', '../etc', '/sound//radio/'],
            ['models/unused', 'materials/vgui'],
        );

        $this->assertSame(['materials', 'sound/radio'], $selection->includes());
        $this->assertSame(['materials/vgui'], $selection->excludes());
        $this->assertFalse($selection->isSelected('../etc/passwd'));
    }

    public function test_roots_cover_reincluded_paths_outside_other_roots(): void
    {
        $selection = new Selection(['materials/darkrp', 'addons/m9k/models', 'materials/darkrp/hud'], []);

        $this->assertSame(['addons/m9k/models', 'materials/darkrp'], $selection->roots());
    }

    public function test_a_file_can_be_selected_on_its_own(): void
    {
        $selection = new Selection();
        $selection->set('maps/rp_downtown_v4c.bsp', true);

        $this->assertTrue($selection->isSelected('maps/rp_downtown_v4c.bsp'));
        $this->assertFalse($selection->isSelected('maps/gm_construct.bsp'));
        $this->assertSame(Selection::PARTIAL, $selection->state('maps'));
    }
}
