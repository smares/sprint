<?php

namespace Tests\Feature;

use App\Sortable;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * On phones a tap must open a task and a swipe must scroll: dragging starts only after holding a finger still for a
 * moment (SortableJS delay on touch, with a few pixels of leeway, since a still finger still trembles).
 */
final class SortOnTouchTest extends TestCase
{
    private const string TOUCH_CONFIG = 'wire:sort:config="{{ \\App\\Sortable::CONFIG }}"';

    private const string MOVE_ONLY_CONFIG = '\\App\\Sortable::CONFIG_MOVE_ONLY';

    private const string UNLESS_SELECTING_CONFIG = 'unlessSelecting(\\App\\Sortable::CONFIG)';

    public function test_every_sortable_list_waits_for_a_long_press_on_touch_screens(): void
    {
        $missing = [];

        foreach (File::allFiles(resource_path('views')) as $file) {
            $contents = $file->getContents();
            $sortables = preg_match_all('/(?<![\w-]):?wire:sort=/', $contents);

            if ($sortables > substr_count($contents, self::TOUCH_CONFIG) + substr_count($contents, self::MOVE_ONLY_CONFIG) + substr_count($contents, self::UNLESS_SELECTING_CONFIG)) {
                $missing[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $missing, 'Lists with wire:sort but without the touch delay start dragging on every tap');
        $this->assertSame('{ delay: 250, delayOnTouchOnly: true, touchStartThreshold: 12, fallbackOnBody: true }', Sortable::CONFIG);
        $this->assertSame('{ sort: false, delay: 250, delayOnTouchOnly: true, touchStartThreshold: 12, fallbackOnBody: true }', Sortable::CONFIG_MOVE_ONLY);
    }
}
