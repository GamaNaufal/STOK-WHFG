<?php

namespace App\Services;

use App\Models\ExportPlannedPallet;
use App\Models\ExportReceivingBatch;
use App\Models\ExportStockAllocationNotice;
use App\Models\ExportStockBox;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ExportReceivingTransactionService
{
    public static function code(string $kind, int $id, ?int $palletId = null): string
    {
        $number = str_pad((string) $id, 6, '0', STR_PAD_LEFT);

        return match ($kind) {
            'batch' => 'TRX-'.$number,
            'recommendation' => 'FIFO-'.$number.'-'.str_pad((string) $palletId, 6, '0', STR_PAD_LEFT),
            default => 'BOX-'.$number,
        };
    }

    public function queue(string $sort = 'newest'): Builder
    {
        $receiptPending = "(box.state = 'received' AND fulfillment.id IS NULL)";
        $batches = DB::table('export_receiving_batches as batch')
            ->join('export_receiving_batch_items as item', 'item.export_receiving_batch_id', '=', 'batch.id')
            ->join('export_stock_boxes as box', 'box.id', '=', 'item.export_stock_box_id')
            ->leftJoin('export_fulfillment_boxes as fulfillment', 'fulfillment.export_stock_box_id', '=', 'box.id')
            ->where('batch.status', 'processed')->whereNull('box.deleted_at')
            ->selectRaw("'batch' as kind, batch.id as transaction_id, batch.processed_at as received_at, batch.created_by as actor_id")
            ->selectRaw('batch.created_at as created_at')
            ->selectRaw("COUNT(*) as total_boxes, SUM(CASE WHEN $receiptPending THEN 1 ELSE 0 END) as pending_boxes")
            ->selectRaw("SUM(CASE WHEN box.state = 'received' AND fulfillment.id IS NOT NULL THEN 1 ELSE 0 END) as delivery_boxes")
            ->selectRaw("MIN(CASE WHEN $receiptPending THEN box.first_received_at END) as fifo_at, MIN(CASE WHEN $receiptPending THEN box.id END) as fifo_id")
            ->groupBy('batch.id', 'batch.processed_at', 'batch.created_by', 'batch.created_at')
            ->havingRaw('SUM(CASE WHEN '.$receiptPending.' THEN 1 ELSE 0 END) > 0');
        $legacy = DB::table('export_stock_boxes as box')
            ->leftJoin('export_fulfillment_boxes as fulfillment', 'fulfillment.export_stock_box_id', '=', 'box.id')
            ->whereNull('box.deleted_at')->whereRaw($receiptPending)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('export_receiving_batch_items as item')->whereColumn('item.export_stock_box_id', 'box.id'))
            ->selectRaw("'legacy' as kind, box.id as transaction_id, box.first_received_at as received_at, box.received_by as actor_id")
            ->selectRaw('box.created_at as created_at')
            ->selectRaw('1 as total_boxes, 1 as pending_boxes, 0 as delivery_boxes, box.first_received_at as fifo_at, box.id as fifo_id');

        return DB::query()->fromSub($batches->unionAll($legacy), 'receipt')
            ->leftJoin('users as actor', 'actor.id', '=', 'receipt.actor_id')->select('receipt.*', 'actor.name as operator_name')
            ->orderBy('receipt.created_at', $sort === 'oldest' ? 'asc' : 'desc')
            ->orderBy('receipt.transaction_id', $sort === 'oldest' ? 'asc' : 'desc')
            ->orderBy('receipt.kind');
    }

    public function batchBoxes(ExportReceivingBatch $batch)
    {
        return ExportStockBox::whereIn('id', $batch->items()->select('export_stock_box_id'))
            ->with(ExportStockViewService::RELATIONS)->orderBy('first_received_at')->orderBy('id')->get();
    }

    public function recommendationQuery(ExportStockAllocationNotice $notice, ExportPlannedPallet $pallet): EloquentBuilder
    {
        abort_unless((int) $notice->export_pallet_plan_id === (int) $pallet->export_pallet_plan_id, 404);

        return ExportStockBox::whereHas('fulfillment', fn ($q) => $q->where('allocation_notice_id', $notice->id)
            ->whereHas('plannedItem', fn ($item) => $item->where('export_planned_pallet_id', $pallet->id)));
    }

    public function recommendationBoxes(ExportStockAllocationNotice $notice, ExportPlannedPallet $pallet)
    {
        return $this->recommendationQuery($notice, $pallet)
            ->with(ExportStockViewService::RELATIONS)->orderBy('first_received_at')->orderBy('id')->get();
    }

    public function previousDeliveryBoxes(ExportPlannedPallet $pallet): EloquentBuilder
    {
        return ExportStockBox::whereHas('fulfillment', fn ($query) => $query->whereNull('allocation_notice_id')
            ->whereHas('plannedItem', fn ($item) => $item->where('export_planned_pallet_id', $pallet->id)));
    }
}
