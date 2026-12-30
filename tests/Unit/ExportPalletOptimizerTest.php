<?php

namespace Tests\Unit;

use App\Services\ExportPalletOptimizer;
use PHPUnit\Framework\TestCase;

class ExportPalletOptimizerTest extends TestCase
{
    private function scenario(array $sources, array $capacities, int $extraPhysical = 0): array
    {
        $boxes = [];
        $id = 0;
        foreach ($sources as $source => $size) {
            for ($i = 0; $i < $size; $i++) {
                $id++;
                $boxes[$id] = ['fifo' => [$id, $id], 'part' => ($id % 3).':100', 'source' => $source,
                    'physical' => $size + ($source === array_key_last($sources) ? $extraPhysical : 0)];
            }
        }
        $pool = array_keys($boxes);
        $rows = [];
        foreach ($capacities as $i => $size) {
            $ids = array_splice($pool, 0, $size);
            $rows[] = ['id' => $i + 1, 'location' => 11 + $i, 'boxes' => $ids,
                'missing' => $size === count($ids) ? [] : [$i.':100' => $size - count($ids)]];
        }
        $result = (new ExportPalletOptimizer)->optimize($rows, $boxes);
        $this->assertSame($capacities, array_map(fn ($r) => count($r['boxes']) + array_sum($r['missing']), $result));
        $this->assertSame(array_column($rows, 'location'), array_column($result, 'location'));
        $this->assertEqualsCanonicalizing(array_keys($boxes), array_merge(...array_column($result, 'boxes')));
        $this->assertSame(array_merge(...array_column($rows, 'missing')), array_merge(...array_column($result, 'missing')));
        return array_map(fn ($r) => array_count_values(array_map(fn ($id) => $boxes[$id]['source'], $r['boxes'])), $result);
    }

    public function test_the_oldest_two_boxes_are_used_even_when_another_two_exist_in_storage(): void
    {
        $this->assertSame([[1 => 36], [2 => 34, 0 => 2]], $this->scenario([2, 36, 34], [36, 36], 2));
    }

    public function test_preserves_different_destination_sizes_and_combines_small_sources(): void
    {
        $result = $this->scenario([2, 36, 36, 34], [36, 36, 36]);
        $this->assertSame([[1 => 36], [2 => 36], [3 => 34, 0 => 2]], $result);
        $this->scenario([32, 32, 32], [36, 36, 24]);
        $this->scenario([17, 9, 12, 4, 26, 20, 1, 5], [15, 12, 20, 21, 36, 14]);
    }

    public function test_fifteen_available_pallets_are_calibrated_without_waiting_for_twenty(): void
    {
        $result = $this->scenario([2, ...array_fill(0, 14, 36), 34], array_fill(0, 20, 36));
        for ($i = 0; $i < 14; $i++) $this->assertSame([$i + 1 => 36], $result[$i]);
        $this->assertSame([15 => 34, 0 => 2], $result[14]);
        $this->assertSame(array_fill(0, 5, []), array_slice($result, 15));
    }
}
