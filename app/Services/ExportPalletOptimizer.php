<?php

namespace App\Services;

/**
 * Only redistributes selected commitment IDs and unfilled part/PCS slots.
 * Try several deterministic packings, retaining the current one on a tie.
 */
final class ExportPalletOptimizer
{
    public function optimize(array $rows, array $boxes, int $itemLimit = 5000): array
    {
        if (count($rows) < 2 || ! $boxes) return $rows;

        $groups = $missing = $capacity = $reserved = [];
        foreach ($rows as $i => $row) {
            $reserved[$i] = count($row['boxes']);
            $capacity[$i] = $reserved[$i] + array_sum($row['missing']);
            foreach ($row['missing'] as $key => $qty) {
                $missing[$key] = ($missing[$key] ?? 0) + $qty;
            }
            foreach ($row['boxes'] as $id) $groups[$boxes[$id]['source']][] = $id;
        }
        if (! $groups) return $rows;
        $order = fn ($a, $b) => $boxes[$a]['fifo'] <=> $boxes[$b]['fifo'];
        foreach ($groups as &$group) usort($group, $order);
        unset($group);
        uasort($groups, fn ($a, $b) => $order($a[0], $b[0]));

        $best = $rows;
        $score = $this->score($best, $boxes, $itemLimit);
        // Keep an option with exactly the old reservation counts. Also try
        // consolidating shortages to make more complete pallets available.
        $targets = [$reserved];
        $sizes = $capacity;
        asort($sizes);
        foreach ([$capacity, $sizes] as $sequence) {
            $left = array_sum($reserved);
            $counts = [];
            foreach ($sequence as $i => $size) {
                $counts[$i] = min($size, $left);
                $left -= $counts[$i];
            }
            ksort($counts);
            if (! in_array($counts, $targets, true)) $targets[] = $counts;
        }
        foreach ($targets as $counts) {
            foreach ([true, false] as $largestFirst) {
                $next = $this->pack($rows, $groups, $boxes, $counts, $capacity, $missing, $largestFirst);
                $candidate = $this->score($next, $boxes, $itemLimit);
                if ($candidate < $score) {
                    $best = $next;
                    $score = $candidate;
                }
            }
        }
        return $best;
    }

    private function pack(array $rows, array $groups, array $boxes, array $counts, array $capacity, array $missing, bool $largestFirst): array
    {
        // Index by size. Reserve every exact physical match before splitting any source.
        $whole = $other = [];
        foreach ($groups as $source => $ids) {
            $size = count($ids);
            if ($size === $boxes[$ids[0]]['physical']) $whole[$size][$source] = true;
            else $other[$size][$source] = true;
        }
        foreach ($rows as $i => &$row) {
            $row['boxes'] = $row['missing'] = [];
            $gap = $capacity[$i] - $counts[$i];
            while ($gap) {
                $key = array_key_first($missing);
                $take = min($gap, $missing[$key]);
                $row['missing'][$key] = $take;
                $gap -= $take;
                $missing[$key] -= $take;
                if (! $missing[$key]) unset($missing[$key]);
            }
            if ($capacity[$i] === $counts[$i] && ! empty($whole[$counts[$i]])) {
                $source = array_key_first($whole[$counts[$i]]);
                $row['boxes'] = $groups[$source];
                unset($whole[$counts[$i]][$source], $counts[$i]);
            }
        }
        unset($row);
        if ($largestFirst) arsort($counts);
        else asort($counts);
        foreach ($counts as $i => $left) {
            while ($left > 0) {
                // Prefer a fitting pair (e.g. 34+2), then the largest intact group that fits.
                $sizes = array_keys(array_filter($whole));
                $sizes = array_unique(array_merge($sizes, array_keys(array_filter($other))));
                rsort($sizes);
                $size = null;
                foreach ($sizes as $n) {
                    if ($n > $left) continue;
                    $size ??= $n;
                    $rest = $left - $n;
                    if (! $rest || count($whole[$rest] ?? []) + count($other[$rest] ?? []) > (int) ($rest === $n)) {
                        $size = $n;
                        break;
                    }
                }
                $size ??= end($sizes);
                $split = $size > $left;
                $useOther = ! empty($other[$size]) && ($split || empty($whole[$size]));
                $source = array_key_first($useOther ? $other[$size] : $whole[$size]);
                unset($whole[$size][$source], $other[$size][$source]);
                $ids = $groups[$source];
                if ($split) {
                    $groups[$source] = array_splice($ids, $left);
                    $other[$size - $left][$source] = true;
                }
                array_push($rows[$i]['boxes'], ...$ids);
                $left -= count($ids);
            }
        }
        return $rows;
    }

    private function score(array $rows, array $boxes, int $itemLimit): array
    {
        $complete = $exact = $intact = $handling = $visits = 0;
        foreach ($rows as $row) {
            if (! $row['missing']) $complete++;
            $counts = $physical = [];
            $parts = $row['missing'];
            foreach ($row['boxes'] as $id) {
                $source = $boxes[$id]['source'];
                $counts[$source] = ($counts[$source] ?? 0) + 1;
                $physical[$source] = $boxes[$id]['physical'];
                $parts[$boxes[$id]['part']] = true;
            }
            $itemLimit -= count($parts);
            if (count($parts) > 500 || $itemLimit < 0) return [PHP_INT_MAX, 0, 0, 0, 0];
            $base = 0;
            foreach ($counts as $source => $n) {
                if ($n === $physical[$source]) {
                    $intact++;
                    $base = max($base, $n);
                    if (! $row['missing'] && count($counts) === 1) $exact++;
                }
            }
            $handling += count($row['boxes']) - $base;
            $visits += count($counts);
        }
        return [-$complete, -$exact, -$intact, $handling, $visits];
    }
}
