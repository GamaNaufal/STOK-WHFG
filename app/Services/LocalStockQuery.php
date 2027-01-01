<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only projection shared by the local stock list, details and workbooks. */
final class LocalStockQuery
{
    public const PAGE_SIZE = 50;

    private string $lower = 'LOWER';

    public function __construct()
    {
        // SQLite's built-in LOWER only folds ASCII. Match the previous mb_strtolower search.
        if (DB::getDriverName() === 'sqlite') {
            $this->lower = 'whfg_lower';
            DB::connection()->getReadPdo()->sqliteCreateFunction($this->lower,
                static fn ($value) => mb_strtolower((string) $value), 1);
        }
    }

    private function contains(string $column): string
    {
        // The caller supplies a fixed column and binds a literal, including % and _.
        $folded = "{$this->lower}($column)";
        if (DB::getDriverName() !== 'sqlite') $folded = "CAST($folded AS BINARY)";

        return "INSTR($folded, ?) > 0";
    }

    private function owners(): Builder
    {
        // Prefer the lowest live pallet ID with a real location, otherwise the lowest
        // live ID. Resolve the owner before applying any search or page restriction.
        return DB::table('pallet_boxes as pb')
            ->join('pallets as p', 'p.id', '=', 'pb.pallet_id')
            ->leftJoin('stock_locations as l', 'l.pallet_id', '=', 'p.id')
            ->whereNull('p.deleted_at')->groupBy('pb.box_id')
            ->selectRaw("COALESCE(MIN(CASE WHEN l.warehouse_location <> 'Unknown'
                THEN pb.pallet_id END), MIN(pb.pallet_id)) AS pallet_id");
    }

    private function visibleBoxes(bool $notFull): Builder
    {
        return DB::table('boxes as b')
            ->whereNull('b.deleted_at')->where('b.is_withdrawn', false)
            ->where(fn ($q) => $q->whereNull('b.expired_status')->orWhere('b.expired_status', '<>', 'handled'))
            ->when($notFull, fn ($q) => $q->where('b.is_not_full', true));
    }

    private function legacy(): Builder
    {
        // Any historical link (even to a withdrawn/deleted box) rules out the legacy summary.
        return DB::table('pallet_items as i')
            ->join('pallets as p', 'p.id', '=', 'i.pallet_id')
            ->join('stock_locations as l', 'l.pallet_id', '=', 'p.id')
            ->whereNull('p.deleted_at')->where('l.warehouse_location', '<>', 'Unknown')
            ->where(fn ($q) => $q->where('i.pcs_quantity', '>', 0)->orWhere('i.box_quantity', '>', 0))
            ->whereNotExists(fn ($q) => $q->from('pallet_boxes as link')->selectRaw('1')->whereColumn('link.pallet_id', 'p.id'));
    }

    public function items(?string $search = null, ?string $part = null, bool $notFull = false): Builder
    {
        $owners = $this->owners()->addSelect('pb.box_id');
        if ($part !== null || $notFull) {
            $candidates = $this->visibleBoxes($notFull)->select('b.id');
            if ($part !== null) $candidates->where('b.part_number', $part);
            $owners->whereIn('pb.box_id', $candidates);
        }
        $boxes = $this->visibleBoxes($notFull)
            ->leftJoinSub($owners, 'owner', 'owner.box_id', '=', 'b.id')
            ->leftJoin('pallets as p', 'p.id', '=', 'owner.pallet_id')
            ->leftJoin('stock_locations as l', 'l.pallet_id', '=', 'p.id')
            ->selectRaw("b.id AS row_id, b.id AS box_id, p.id AS pallet_id,
                CASE WHEN p.id IS NULL THEN 'Tanpa Pallet' ELSE p.pallet_number END AS pallet_number,
                CASE WHEN p.id IS NULL THEN 'Belum Dialokasikan' ELSE COALESCE(l.warehouse_location, 'Unknown') END AS location,
                b.part_number, b.box_number, 1 AS box_quantity, b.pcs_quantity, b.created_at, b.updated_at,
                CASE WHEN b.expired_status = 'expired' OR b.reactivated_until <= ? THEN 1 ELSE 0 END AS is_expired,
                b.expired_status, b.is_not_full, b.not_full_reason", [now()]);

        if ($part !== null) {
            $boxes->where('b.part_number', $part)->whereRaw('HEX(b.part_number) = HEX(?)', [$part]);
        }

        if (! $notFull) {
            $legacy = $this->legacy()
                ->selectRaw('i.id AS row_id, NULL AS box_id, p.id AS pallet_id, p.pallet_number, l.warehouse_location AS location,
                    i.part_number, NULL AS box_number, i.box_quantity, i.pcs_quantity, i.created_at, i.updated_at,
                    0 AS is_expired, NULL AS expired_status, 0 AS is_not_full, NULL AS not_full_reason');
            if ($part !== null) {
                $legacy->where('i.part_number', $part)->whereRaw('HEX(i.part_number) = HEX(?)', [$part]);
            }
            $boxes->unionAll($legacy);
        }

        $query = DB::query()->fromSub($boxes, 'stock');
        $needle = mb_strtolower(trim((string) $search));
        if ($needle !== '') {
            $query->where(function ($q) use ($needle) {
                $q->whereRaw($this->contains('part_number'), [$needle])
                    ->orWhereRaw($this->contains('box_number'), [$needle])
                    ->orWhere(function ($linked) use ($needle) {
                        $linked->whereNotNull('pallet_id')->where(fn ($fields) => $fields
                            ->whereRaw($this->contains('location'), [$needle])
                            ->orWhereRaw($this->contains('pallet_number'), [$needle])
                            ->orWhereRaw('INSTR(CAST(box_id AS CHAR), ?) > 0', [$needle]));
                    });
                if (ctype_digit($needle)) $q->orWhere('box_id', $needle);
            });
        }

        return $query;
    }

    public function summary(Builder $items, ?string $search): object
    {
        $query = (clone $items)->selectRaw('COUNT(*) AS records,
            COUNT(DISTINCT HEX(part_number)) AS parts,
            COUNT(DISTINCT pallet_id) + COALESCE(MAX(CASE WHEN pallet_id IS NULL THEN 1 ELSE 0 END),0) AS pallets,
            SUM(box_quantity) AS boxes, SUM(pcs_quantity) AS pcs,
            SUM(is_expired * box_quantity) AS expired_boxes, SUM(is_expired * pcs_quantity) AS expired_pcs');
        if (filled($search)) {
            $query->selectRaw('MAX(CASE WHEN '.$this->contains('part_number').' THEN 1 ELSE 0 END) AS has_part',
                [mb_strtolower(trim($search))]);
        }

        return $query->first();
    }

    public function directBox(Builder $items, string $search): ?array
    {
        $needle = mb_strtolower(trim($search));
        $exact = "CASE WHEN HEX({$this->lower}(box_number)) = HEX(?) OR CAST(box_id AS CHAR) = ? THEN 1 ELSE 0 END";
        $matches = (clone $items)->whereNotNull('box_id')
            ->where(fn ($q) => $q->whereRaw($this->contains('box_number'), [$needle])
                ->orWhereRaw('INSTR(CAST(box_id AS CHAR), ?) > 0', [$needle]))
            ->select(['box_id', 'box_number', 'pallet_id', 'pallet_number', 'is_expired', 'expired_status'])
            ->selectRaw("$exact AS exact_match", [$needle, $needle])->orderByDesc('exact_match')->limit(2)->get();
        if ($matches->isEmpty() || ($matches->count() === 2 && $matches[0]->exact_match === $matches[1]->exact_match)) {
            return null;
        }
        $row = $matches->first();
        return ['box_id' => (int) $row->box_id, 'box_number' => (string) $row->box_number,
            'pallet_id' => $row->pallet_id, 'pallet_number' => $row->pallet_number, 'status_label' => $this->status($row)];
    }

    public function ordered(Builder $items, string $mode, string $sort): Builder
    {
        $rows = clone $items;
        $grouped = in_array($mode, ['part', 'pallet'], true);
        if ($grouped) {
            if ($mode === 'part') {
                $rows->select('part_number')->groupBy('part_number')->groupByRaw('HEX(part_number)');
            } else {
                $rows->select('pallet_id', 'pallet_number', 'location')->groupBy('pallet_id', 'pallet_number', 'location');
            }
            $rows->selectRaw('COUNT(*) AS item_count, SUM(box_quantity) AS total_box, SUM(pcs_quantity) AS total_pcs,
                SUM(is_expired * box_quantity) AS expired_box, SUM(is_expired * pcs_quantity) AS expired_pcs,
                MIN(created_at) AS sort_created_at, COALESCE(MAX(updated_at), MIN(created_at)) AS sort_updated_at');
            $rows = DB::query()->fromSub($rows, 'groups_stock');
        }

        $field = match (preg_replace('/_(asc|desc|oldest|newest)$/', '', $sort)) {
            'box_id' => 'box_id', 'box_number' => 'box_number', 'location' => 'location',
            'part' => 'part_number', 'pallet' => 'pallet_number', 'pcs' => 'pcs_quantity',
            'total_box' => 'total_box', 'total_pcs' => 'total_pcs',
            'created' => $grouped ? 'sort_created_at' : 'created_at',
            'updated' => $grouped ? 'sort_updated_at' : ($mode === 'not_full' ? 'COALESCE(updated_at, created_at)' : 'updated_at'),
        };
        $direction = str_ends_with($sort, '_desc') || str_ends_with($sort, '_newest') ? 'DESC' : 'ASC';
        $text = in_array($field, ['box_number', 'part_number', 'pallet_number', 'location'], true);
        $value = $text ? "NULLIF(TRIM($field), '')" : $field;
        $order = $text ? "HEX({$this->lower}($value))" : $value;
        $rows->orderByRaw("CASE WHEN $value IS NULL THEN 1 ELSE 0 END $direction, $order $direction");
        // A unique tie-breaker keeps adjacent pages disjoint even for a single receipt timestamp.
        if ($grouped) {
            return $rows->orderBy('sort_created_at')->orderByRaw($mode === 'part' ? 'HEX(part_number)' : 'pallet_id');
        }

        return $rows->orderBy('created_at')->orderByRaw('CASE WHEN pallet_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('pallet_id')->orderBy('row_id');
    }

    private function status(object $row): string
    {
        return $row->is_expired ? 'Expired' : ($row->expired_status === 'warning' ? 'Warning' : 'Aktif');
    }

    public function row(object $row): array
    {
        if (isset($row->item_count)) {
            foreach (['total_box', 'total_pcs', 'expired_box', 'expired_pcs'] as $column) $row->$column = (int) $row->$column;
            return (array) $row;
        }

        $row->is_expired = (bool) $row->is_expired;
        $row->is_not_full = (bool) $row->is_not_full;
        $row->status_label = $this->status($row);
        if ($row->pallet_id === null) $row->not_full_reason ??= 'Orphan Box';
        foreach (['created_at', 'updated_at'] as $column) {
            if ($row->$column !== null) $row->$column = Carbon::parse($row->$column);
        }

        return (array) $row;
    }

    public function suggestions(string $term, bool $notFull): Collection
    {
        // Box and part labels need no pallet join. For pallet labels stop at the first
        // visible box actually owned by that pallet, even if historical links remain.
        $owner = $this->owners()->whereColumn('pb.box_id', 'b.id');
        $owned = $this->visibleBoxes($notFull)->join('pallet_boxes as link', 'link.box_id', '=', 'b.id')
            ->whereColumn('link.pallet_id', 'candidate.id')->selectRaw('1')
            ->where('link.pallet_id', '=', $owner);
        $pallets = DB::table('pallets as candidate')
            ->leftJoin('stock_locations as loc', 'loc.pallet_id', '=', 'candidate.id')
            ->whereNull('candidate.deleted_at')->whereExists($owned);

        $labels = function (Builder $query, string $column, int $kind) use ($term) {
            $query->selectRaw("$kind AS kind, $column AS label");
            if ($term !== '') $query->whereRaw($this->contains($column), [mb_strtolower($term)]);
            return $query;
        };
        $terms = $labels($this->visibleBoxes($notFull), 'b.box_number', 3)
            ->unionAll($labels($this->visibleBoxes($notFull), 'b.part_number', 1))
            ->unionAll($labels(clone $pallets, 'candidate.pallet_number', 2))
            ->unionAll($labels($pallets, "COALESCE(loc.warehouse_location, 'Unknown')", 4));
        if (! $notFull) {
            $terms->unionAll($labels($this->legacy(), 'i.part_number', 1))
                ->unionAll($labels($this->legacy(), 'p.pallet_number', 2))
                ->unionAll($labels($this->legacy(), 'l.warehouse_location', 4));
        }
        $matches = DB::query()->fromSub($terms, 'terms')->whereNotNull('label')->where('label', '<>', '');

        return $matches->selectRaw('MIN(label) AS value, MAX(kind=1) AS part, MAX(kind=2) AS pallet,
                MAX(kind=3) AS box, MAX(kind=4) AS location')
            ->groupByRaw("HEX({$this->lower}(label))")->orderByRaw("HEX({$this->lower}(MIN(label)))")->limit(8)
            ->get()->map(fn ($row) => ['value' => $row->value, 'types' => array_keys(array_filter([
                'No Part' => $row->part, 'Pallet' => $row->pallet, 'ID Box' => $row->box, 'Lokasi' => $row->location,
            ]))]);
    }
}
