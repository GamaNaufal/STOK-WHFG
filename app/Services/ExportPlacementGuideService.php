<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Collection;

class ExportPlacementGuideService
{
    public function prepare(array $data, ?string $destination, array $assignments = []): array
    {
        $warnings = [];
        $assigned = collect($assignments)->keyBy('id');
        $destinationFor = function (array $group, $box) use ($assigned, $destination, &$warnings): ?string {
            $value = $assigned->has($box->id) ? $assigned->get($box->id)['destination'] : $destination;
            $rule = $group['spare_recommendation'] ?? null;
            if ($rule['required'] ?? false) {
                if ($value && $value !== $rule['destination']) {
                    $warnings[] = 'Part '.$box->part_number.' wajib ditempatkan pada '.$rule['number'].' di '.$rule['location']
                        .', seluruh tambahan masih muat. Perbaiki tujuan sebelum menempatkan box.';

                    return null;
                }
                $value = $rule['destination'];
            }

            return $value;
        };
        $limits = $assigned->filter(fn ($row) => str_starts_with($row['destination'] ?? '', 'location:'))
            ->groupBy('destination')->map(fn ($rows) => $rows->map(fn ($row) => (int) ($row['box_limit'] ?? 0))->unique());
        $resolve = function (?string $value) use ($data, $limits): ?array {
            if (! $value) {
                return null;
            }
            [$type, $id] = explode(':', $value, 2);
            $choice = $data[$type === 'pallet' ? 'pallets' : 'locations']->firstWhere('id', (int) $id);
            if (! $choice) {
                return null;
            }

            return ['pallet' => $type === 'pallet' ? $choice->display_name : 'Pallet cadangan',
                'location' => $type === 'pallet' ? $choice->location_code : $choice->code,
                'current' => $type === 'pallet' ? (int) $choice->boxes_count : 0,
                'limit' => $type === 'pallet' ? $choice->spareBoxLimit() : ($limits->get($value)?->first() ?: null)];
        };
        $incoming = [];
        foreach ($data['groups'] as $group) {
            if ($group['planned']) {
                if ($id = $group['physical_pallet_id'] ?? null) {
                    $incoming['pallet:'.$id] = ($incoming['pallet:'.$id] ?? 0) + $group['load']['incoming'];
                }

                continue;
            }
            foreach ($group['pending'] as $box) {
                $value = $destinationFor($group, $box);
                if ($value) {
                    $incoming[$value] = ($incoming[$value] ?? 0) + 1;
                }
            }
        }
        $segments = [];
        if (($data['receipt']['redirected'] ?? 0) > 0) {
            $warnings[] = $data['receipt']['redirected'].' box mempunyai panduan tersendiri pada transaksi rekomendasi FIFO. Buka transaksi rekomendasi dari halaman penerimaan.';
        }
        if ($data['receipt']['qa'] > 0) {
            $warnings[] = $data['receipt']['qa'].' box terkait penanganan QA. Lihat rincian box pada transaksi.';
        }
        $deliveries = new Collection($data['groups']->pluck('delivery')->filter()->unique('id')->all());
        $itemsByDelivery = $deliveries->loadMissing('items')
            ->mapWithKeys(fn ($delivery) => [$delivery->id => $delivery->items->keyBy('part_setting_id')]);
        foreach ($data['groups'] as $group) {
            $deliveryItems = $itemsByDelivery->get($group['delivery']?->id);
            foreach ($group['boxes'] as $box) {
                if ($group['qa']->has($box->id) || ($group['redirected'] ?? collect())->contains('id', $box->id)) {
                    continue;
                }
                $pending = $group['pending']->contains('id', $box->id);
                if ($group['planned']) {
                    $key = $group['key'];
                    $targetId = $group['physical_pallet_id'] ?? null;
                    $load = $targetId ? $group['load']['current'] + ($incoming['pallet:'.$targetId] ?? 0) : $group['load']['total'];
                    $place = ['pallet' => 'Pallet '.$group['planned']->position, 'location' => $group['planned']->location_code, 'load' => $load];
                } elseif ($pending) {
                    $value = $destinationFor($group, $box);
                    $target = $resolve($value);
                    $key = 'pending-'.$group['key'].'-'.($value ?: 'unassigned');
                    $load = $target ? $target['current'] + ($incoming[$value] ?? 0) : null;
                    $exceedsLimit = $target && (($limits->get($value)?->count() ?? 0) > 1
                        || ($target['limit'] !== null && $load > $target['limit']));
                    if ($exceedsLimit) {
                        $warnings[] = 'Pembagian ke '.$target['location'].' melampaui kapasitas atau memuat batas berbeda. Atur kembali tujuan di transaksi sebelum menempatkan box.';
                    } elseif (! $target) {
                        $warnings[] = $value
                            ? 'Tujuan cadangan tidak lagi tersedia. Buka halaman transaksi dan pilih kembali.'
                            : 'Tujuan stok cadangan belum dipilih. Tentukan lokasi di halaman transaksi agar panduan menunjukkan tujuan yang lengkap.';
                    }
                    $place = $target && ! $exceedsLimit ? $target + ['load' => $load] : ['pallet' => 'Pallet cadangan', 'location' => null];
                } else {
                    $key = 'stored-'.($box->current_pallet_id ?? 'unknown');
                    $place = ['pallet' => $box->currentPallet?->display_name ?? 'Pallet cadangan', 'location' => $box->currentPallet?->location_code];
                }
                $segments[$key] ??= $place + ['load' => null, 'delivery' => $group['delivery'], 'rows' => []];
                $part = $deliveryItems?->get($box->part_setting_id);
                $segments[$key]['rows'][] = ['box' => $box,
                    'part_number' => $part?->printPartNumber($box->part_number) ?? $box->part_number, 'pending' => $pending,
                    'waiting_for_review' => $box->fulfillment?->awaitsQueueAcknowledgment() ?? false];
            }
        }

        return ['printGroups' => array_values($segments), 'guideWarning' => $warnings ? implode(' ', array_unique($warnings)) : null, 'printedAt' => now()];
    }
}
