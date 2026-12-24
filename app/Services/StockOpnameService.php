<?php

namespace App\Services;

use App\Models\{StockOpnameAnnouncement, StockOpnameItem, StockOpnameScan, StockOpnameSession, User};
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public const SCAN_BATCH_SIZE = 50;

    public function __construct(private StockOpnameInventory $inventory) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['opname' => $message]);
    }

    public function announce(string $scope, int $minutes, string $token, User $actor): StockOpnameAnnouncement
    {
        return DB::transaction(function () use ($scope, $minutes, $token, $actor) {
            StockFreeze::lockScope($scope);
            if ($previous = StockOpnameAnnouncement::where('request_token', $token)->first()) {
                if ($previous->scope !== $scope || $previous->announced_by !== $actor->id) {
                    $this->fail('Token pengumuman sudah digunakan.');
                }

                return $previous;
            }
            if (StockOpnameSession::where('active_scope', $scope)->exists()) {
                $this->fail('Selesaikan sesi Stock Opname aktif terlebih dahulu.');
            }
            if (StockOpnameAnnouncement::where('pending_scope', $scope)->exists()) {
                $this->fail('Pengumuman Stock Opname sudah dikirim untuk lingkup ini.');
            }
            $announcement = StockOpnameAnnouncement::create([
                'scope' => $scope, 'pending_scope' => $scope, 'request_token' => $token,
                'announced_by' => $actor->id, 'locks_at' => now()->addMinutes($minutes),
            ]);
            AuditService::record($scope === 'export' ? 'export_stock_opname' : 'stock_opname', 'announced',
                'StockOpnameAnnouncement', $announcement->id, $actor->id, [],
                ['scope' => $scope, 'locks_at' => $announcement->locks_at->toIso8601String()],
                'Pengumuman Stock Opname '.$announcement->scope_label.' dikirim.');

            return $announcement;
        }, 3);
    }

    public function start(string $scope, string $token, User $actor, ?int $announcementId = null): StockOpnameSession
    {
        if ($previous = StockOpnameSession::where('start_token', $token)->first()) {
            if ($previous->scope !== $scope || $previous->started_by !== $actor->id) $this->fail('Token sesi sudah digunakan.');
            return $previous;
        }
        if ($active = StockOpnameSession::where('active_scope', $scope)->first()) return $active;
        try {
            return DB::transaction(function () use ($scope, $token, $actor, $announcementId) {
                StockFreeze::lockScope($scope);
                if ($active = StockOpnameSession::where('active_scope', $scope)->first()) return $active;
                $announcement = StockOpnameAnnouncement::where('pending_scope', $scope)->first();
                if ($announcementId !== $announcement?->id) {
                    $this->fail('Pengumuman Stock Opname telah berubah. Muat ulang halaman.');
                }
                if ($announcement && $announcement->locks_at->isFuture() && $announcement->announced_by !== $actor->id) {
                    $this->fail('Tunggu hitung mundur selesai untuk memulai Stock Opname.');
                }

                $session = StockOpnameSession::create(['scope' => $scope, 'active_scope' => $scope, 'start_token' => $token,
                    'started_by' => $actor->id, 'started_at' => now()]);
                $session->update(['source_max_id' => $this->inventory->catalogue($scope)->max('id') ?? 0]);
                $query = $this->inventory->onHand($this->inventory->catalogue($scope), $scope);
                $query->chunkById(500, function ($boxes) use ($session, $scope) {
                    $this->inventory->preparePartNumbers($boxes);
                    $rows = $boxes->map(function ($box) use ($session, $scope) {
                        $snapshot = json_encode($this->inventory->snapshot($box, $scope), JSON_THROW_ON_ERROR);
                        return ['stock_opname_session_id' => $session->id, 'box_number' => $box->box_number,
                            'initial_snapshot' => $snapshot, 'current_snapshot' => $snapshot, 'present' => true,
                            'change_kind' => 'unchanged', 'created_at' => now(), 'updated_at' => now()];
                    })->all();
                    DB::table('stock_opname_items')->insert($rows);
                });
                $session->update(['summary' => $this->summary($session)]);
                $announcement?->update(['pending_scope' => null, 'stock_opname_session_id' => $session->id]);
                AuditService::record($this->auditType($session), 'started', 'StockOpnameSession', $session->id, $actor->id,
                    [], ['scope' => $scope, 'reference' => $session->code, 'total_boxes' => $session->items()->count(),
                        'announcement_id' => $announcement?->id], 'Stock opname '.$session->code.' dimulai untuk lingkup '.$session->scope_label.'.');
                return $session;
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            // The unique active_scope also protects starts from different tabs/operators.
            $active = StockOpnameSession::where('active_scope', $scope)->first();
            if ($active) return $active;
            $previous = StockOpnameSession::where('start_token', $token)->where('scope', $scope)->where('started_by', $actor->id)->first();
            if ($previous) return $previous;
            throw $error;
        }
    }

    public function pause(StockOpnameSession $session, int $revision, User $actor): void
    {
        $this->withScopeSession($session, function (StockOpnameSession $session) use ($revision, $actor) {
            $this->assertRevision($session, $revision);
            if ($session->status === 'paused') return;
            $this->assertActive($session);

            $session->update(['status' => 'paused']);
            AuditService::record($this->auditType($session), 'paused', 'StockOpnameSession', $session->id, $actor->id,
                ['status' => 'active'], ['status' => 'paused', 'reference' => $session->code],
                'Stock Opname '.$session->code.' dijeda, stok '.$session->scope_label.' dibuka kembali.');
        });
    }

    public function scheduleResume(StockOpnameSession $session, int $revision, int $minutes, string $token, User $actor): void
    {
        $this->withScopeSession($session, function (StockOpnameSession $session) use ($revision, $minutes, $token, $actor) {
            if ($previous = StockOpnameAnnouncement::where('request_token', $token)->first()) {
                if ((int) $previous->resume_session_id !== $session->id || $previous->announced_by !== $actor->id) {
                    $this->fail('Token pengumuman sudah digunakan.');
                }
                return;
            }
            $this->assertRevision($session, $revision);
            if ($session->status !== 'paused' || $session->pendingResume()->exists()) {
                $this->fail('Jadwal lanjut hanya bisa dibuat untuk sesi yang dijeda dan belum dijadwalkan.');
            }

            $announcement = StockOpnameAnnouncement::create([
                'scope' => $session->scope, 'pending_scope' => $session->scope, 'request_token' => $token,
                'resume_session_id' => $session->id, 'announced_by' => $actor->id, 'locks_at' => now()->addMinutes($minutes),
            ]);
            AuditService::record($this->auditType($session), 'resume_scheduled', 'StockOpnameSession', $session->id, $actor->id,
                [], ['reference' => $session->code, 'announcement_id' => $announcement->id,
                    'locks_at' => $announcement->locks_at->toIso8601String()], 'Jadwal lanjut Stock Opname '.$session->code.' diumumkan.');
        });
    }

    public function resumeNow(StockOpnameSession $session, int $announcementId, User $actor): void
    {
        $this->withScopeSession($session, function (StockOpnameSession $session) use ($announcementId, $actor) {
            $announcement = StockOpnameAnnouncement::where('resume_session_id', $session->id)->find($announcementId);
            if (!$announcement) $this->fail('Jadwal lanjut Stock Opname telah berubah. Muat ulang halaman.');
            if ($announcement->pending_scope === null) return;
            if ($announcement->locks_at->isFuture() && $announcement->announced_by !== $actor->id) {
                $this->fail('Tunggu hitung mundur selesai untuk melanjutkan Stock Opname.');
            }
            $this->activateResume($session, $announcement, $announcement->locks_at->isFuture() ? $actor->id : null);
        });
    }

    public function resumeWhenDue(StockOpnameSession $session): StockOpnameSession
    {
        if ($session->status !== 'paused' || !$session->pendingResume || $session->pendingResume->locks_at->isFuture()) {
            return $session;
        }

        return $this->withScopeSession($session, function (StockOpnameSession $session) {
            $announcement = $session->pendingResume;
            if ($session->status === 'paused' && $announcement && !$announcement->locks_at->isFuture()) {
                $this->activateResume($session, $announcement, null);
            }
            return $session;
        });
    }

    private function activateResume(StockOpnameSession $session, StockOpnameAnnouncement $announcement, ?int $actorId): void
    {
        $this->reconcile($session, invalidateChangedScans: true);
        $session->update(['status' => 'active', 'scan_revision' => $session->scan_revision + 1, 'summary' => $this->summary($session)]);
        $announcement->update(['pending_scope' => null]);
        $session->unsetRelation('pendingResume');
        AuditService::record($this->auditType($session), 'resumed', 'StockOpnameSession', $session->id, $actorId,
            ['status' => 'paused'], ['status' => 'active', 'reference' => $session->code, 'announcement_id' => $announcement->id],
            'Stock Opname '.$session->code.' dilanjutkan, perbandingan stok diperbarui.');
    }

    private function withScopeSession(StockOpnameSession $session, callable $action): mixed
    {
        return DB::transaction(function () use ($session, $action) {
            StockFreeze::lockScope($session->scope);

            return $action(StockOpnameSession::lockForUpdate()->findOrFail($session->id));
        }, 3);
    }

    private function assertRevision(StockOpnameSession $session, int $revision): void
    {
        if ($session->scan_revision !== $revision) $this->fail('Sesi Stock Opname sudah dilanjutkan. Muat ulang halaman sebelum meneruskan pemeriksaan.');
    }

    private function assertActive(StockOpnameSession $session): void
    {
        if ($session->status === 'paused') $this->fail('Sesi Stock Opname sedang dijeda. Tunggu sesi dilanjutkan.');
        if ($session->status !== 'active') $this->fail('Sesi Stock Opname sudah selesai.');
    }

    private function auditType(StockOpnameSession $session): string
    {
        return $session->scope === 'export' ? 'export_stock_opname' : 'stock_opname';
    }

    private function updateItem(StockOpnameSession $session, string $number, array $snapshot): StockOpnameItem
    {
        $item = $session->items()->firstOrNew(['box_number' => $number]);
        $initial = $item->initial_snapshot;
        if ($item->exists && (int) data_get($item->current_snapshot, 'id') !== (int) $snapshot['id']) {
            $item->first_scanned_at = null;
            $item->first_scanned_by = null;
        }
        $kind = $this->changeKind($initial, $snapshot);
        $item->fill(['current_snapshot' => $snapshot, 'present' => $snapshot['present'], 'change_kind' => $kind])->save();
        return $item;
    }

    public function scan(int $sessionId, string $input, string $token, User $actor, int $revision = 0): StockOpnameScan
    {
        return $this->scanBatch($sessionId, [['box_number' => $input, 'request_token' => $token]], $actor, $revision)[0];
    }

    /**
     * @param list<array{box_number: string, request_token: string}> $entries
     * @return list<StockOpnameScan>
     */
    public function scanBatch(int $sessionId, array $entries, User $actor, int $revision = 0): array
    {
        return DB::transaction(function () use ($sessionId, $entries, $actor, $revision) {
            $session = StockOpnameSession::lockForUpdate()->findOrFail($sessionId);

            return array_map(fn (array $entry) => $this->recordScan(
                $session, $entry['box_number'], $entry['request_token'], $actor, $revision,
            ), $entries);
        }, 3);
    }

    private function recordScan(StockOpnameSession $session, string $input, string $token, User $actor, int $revision): StockOpnameScan
    {
        if ($replay = StockOpnameScan::where('request_token', $token)->first()) {
            if ($replay->stock_opname_session_id !== $session->id || $replay->scanned_by !== $actor->id || $replay->input !== $input) {
                $this->fail('Token scan sudah dipakai untuk scan yang berbeda.');
            }
            return $replay;
        }
        $this->assertActive($session);
        $this->assertRevision($session, $revision);
        $snapshot = null;
        $outcome = 'ng';
        $reason = 'ID Box harus tepat 8 angka.';
        if (preg_match('/^[0-9]{8}$/D', $input)) {
            $box = $this->inventory->catalogue($session->scope)->where('box_number', $input)->orderByDesc('identity_cycle')->first();
            if ($box) {
                $snapshot = $this->inventory->snapshot($box, $session->scope);
                if ($snapshot['present']) {
                    $item = $this->updateItem($session, $input, $snapshot);
                    $outcome = $item->first_scanned_at ? 'duplicate' : 'ok';
                    $reason = $outcome === 'duplicate' ? 'Sudah terscan. Jumlah box tidak ditambah.'
                        : ($item->initial_snapshot === null ? 'Sesuai. Box masuk selama sesi opname.' : 'Sesuai dengan stok '.$session->scope_label.'.');
                    if (!$item->first_scanned_at) $item->update(['first_scanned_at' => now(), 'first_scanned_by' => $actor->id]);
                } else {
                    $reason = $snapshot['reason'];
                    if ($session->items()->where('box_number', $input)->exists()) $this->updateItem($session, $input, $snapshot);
                }
            } else {
                $origin = DB::table('box_identities')->where('box_number', $input)->value('origin_scope');
                $reason = $origin && $origin !== $session->scope
                    ? 'ID Box terdaftar pada lingkup '.($origin === 'export' ? 'Ekspor' : 'Lokal').'.'
                    : ($origin ? 'ID Box memiliki histori tetapi sudah tidak ada dalam stok gudang.' : 'ID Box tidak ditemukan dalam sistem.');
                $item = $session->items()->where('box_number', $input)->first();
                if ($item) {
                    $snapshot = array_replace($item->current_snapshot, ['present' => false, 'reason' => $reason]);
                    $this->updateItem($session, $input, $snapshot);
                }
            }
        }
        return $session->scans()->create(['request_token' => $token, 'input' => $input, 'outcome' => $outcome,
            'reason' => $reason, 'snapshot' => $snapshot, 'scanned_by' => $actor->id, 'scanned_at' => now()]);
    }

    public function reconcile(StockOpnameSession $session, bool $invalidateChangedScans = false): void
    {
        $observed = $this->inventory->observed($session);
        $items = $session->items()->get()->keyBy('box_number');
        foreach ($items as $item) {
            $snapshot = $observed[$item->box_number] ?? array_replace($item->current_snapshot, [
                'present' => false, 'reason' => 'Box sudah tidak tercatat dalam stok gudang.',
            ]);
            $observed[$item->box_number] = $snapshot;
        }
        foreach (array_chunk($observed, 500, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $number => $snapshot) {
                $initial = $items->get($number)?->initial_snapshot;
                $item = $items->get($number);
                $sameUse = $item && (int) data_get($item->current_snapshot, 'id') === (int) $snapshot['id'];
                if ($sameUse && $invalidateChangedScans && $snapshot['present']) {
                    $sameUse = $this->samePhysicalStock($item->current_snapshot, $snapshot);
                }
                $rows[] = ['stock_opname_session_id' => $session->id, 'box_number' => (string) $number,
                    'first_scanned_at' => $sameUse ? $item->first_scanned_at : null,
                    'first_scanned_by' => $sameUse ? $item->first_scanned_by : null,
                    'initial_snapshot' => $initial === null ? null : json_encode($initial, JSON_THROW_ON_ERROR),
                    'current_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'present' => $snapshot['present'],
                    'change_kind' => $this->changeKind($initial, $snapshot), 'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('stock_opname_items')->upsert($rows, ['stock_opname_session_id', 'box_number'],
                ['current_snapshot', 'present', 'change_kind', 'first_scanned_at', 'first_scanned_by', 'updated_at']);
        }
    }

    private function samePhysicalStock(array $previous, array $current): bool
    {
        foreach (['present', 'part_number', 'pcs_quantity', 'pallet', 'location'] as $field) {
            if (($previous[$field] ?? null) !== $current[$field]) return false;
        }

        return ($previous['identity_cycle'] ?? $current['identity_cycle']) === $current['identity_cycle'];
    }

    private function changeKind(?array $initial, array $snapshot): string
    {
        if ($initial === null) return $snapshot['present'] ? 'received' : 'received_left';
        if (!$snapshot['present']) return 'left';
        if (! array_key_exists('identity_cycle', $initial)) {
            // Sessions opened before the migration must not mark unchanged stock as changed.
            unset($snapshot['identity_cycle']);
        }
        // Document aliases are display metadata, not a physical stock change.
        unset($initial['document_part_numbers'], $initial['document_part_mapping']);
        unset($snapshot['document_part_numbers'], $snapshot['document_part_mapping']);
        return $initial === $snapshot ? 'unchanged' : 'changed';
    }

    public function finish(int $sessionId, User $actor, int $revision = 0): StockOpnameSession
    {
        return DB::transaction(function () use ($sessionId, $actor, $revision) {
            $session = StockOpnameSession::lockForUpdate()->findOrFail($sessionId);
            if ($session->status === 'completed') return $session;
            $this->assertActive($session);
            $this->assertRevision($session, $revision);
            $this->reconcile($session);
            $summary = $this->summary($session);
            $session->update(['status' => 'completed', 'active_scope' => null, 'finished_by' => $actor->id,
                'finished_at' => now(), 'summary' => $summary]);
            AuditService::record($this->auditType($session), 'completed', 'StockOpnameSession', $session->id, $actor->id,
                [], ['scope' => $session->scope, 'reference' => $session->code] + $summary, 'Stock opname '.$session->code.' selesai. Hasil pemeriksaan disimpan.');
            return $session;
        }, 3);
    }

    public function refresh(int $sessionId): StockOpnameSession
    {
        return DB::transaction(function () use ($sessionId) {
            $session = StockOpnameSession::lockForUpdate()->findOrFail($sessionId);
            if ($session->status === 'active') {
                $this->reconcile($session);
                $session->update(['summary' => $this->summary($session)]);
            }
            return $session;
        }, 3);
    }

    public function summary(StockOpnameSession $session): array
    {
        if ($session->status === 'completed') return $session->summary;
        $items = $session->items()->selectRaw('COUNT(*) AS tracked,
            COALESCE(SUM(CASE WHEN initial_snapshot IS NOT NULL THEN 1 ELSE 0 END), 0) AS baseline,
            COALESCE(SUM(CASE WHEN present = 1 THEN 1 ELSE 0 END), 0) AS present,
            COALESCE(SUM(CASE WHEN present = 1 AND first_scanned_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS found,
            COALESCE(SUM(CASE WHEN present = 1 AND first_scanned_at IS NULL THEN 1 ELSE 0 END), 0) AS missing,
            COALESCE(SUM(CASE WHEN present = 0 THEN 1 ELSE 0 END), 0) AS departed,
            COALESCE(SUM(CASE WHEN initial_snapshot IS NULL THEN 1 ELSE 0 END), 0) AS arrivals')->first()->getAttributes();
        $counts = array_map('intval', $items);
        $scans = $session->scans()->selectRaw('outcome, COUNT(*) AS total')->groupBy('outcome')->pluck('total', 'outcome');
        $counts['ng'] = (int) ($scans['ng'] ?? 0);
        $counts['duplicates'] = (int) ($scans['duplicate'] ?? 0);
        $counts['scans'] = (int) $scans->sum();
        return $counts;
    }
}
