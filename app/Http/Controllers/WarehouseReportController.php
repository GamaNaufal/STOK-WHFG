<?php

namespace App\Http\Controllers;

use App\Exports\WarehouseRecordsExport;
use App\Exports\ReportSnapshot;
use App\Exports\StreamingWorkbook;
use App\Models\{AuditLog, User};
use App\Services\WarehouseReportService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class WarehouseReportController extends Controller
{
    private function domesticRoute(array $filters, bool $export=false): ?string
    {
        if($filters['scope']!=='domestic')return null;
        return match($filters['kind']){'receipts'=>'reports.stock-input'.($export?'.export':''),
            'shipments'=>'reports.withdrawal'.($export?'.export':''),default=>null};
    }

    public function index(Request $request, WarehouseReportService $service)
    {
        $filters=$service->filters($request);
        if ($filters['kind'] === 'shipments') return app(ShipmentReportController::class)->index($request, app(\App\Services\ShipmentReportService::class));
        if($route=$this->domesticRoute($filters))return redirect()->route($route, array_filter($filters,fn($v)=>$v!==''));
        [$totals, $rows, $statusOptions] = ReportSnapshot::read(function () use ($service, $filters) {
            // One grouped read supplies all status choices and the selected totals.
            // Let the database apply the same collation as the paginated status filter.
            $base = $service->query(array_replace($filters, ['status' => '']));
            $groups = (clone $base)->reorder()->select('status')->groupBy('status')
                ->selectRaw('COUNT(*) AS records, SUM(box_quantity) AS boxes, SUM(pcs_quantity) AS pcs')
                ->selectRaw("CASE WHEN ? = '' OR status = ? THEN 1 ELSE 0 END AS included", [$filters['status'], $filters['status']])
                ->get();
            $options = $groups->mapWithKeys(fn ($group) => [$group->status => $service::statusLabel($group->status)])->all();
            $selected = $groups->where('included', 1);
            $totals = (object) ['records' => $selected->sum('records'), 'boxes' => $selected->sum('boxes'), 'pcs' => $selected->sum('pcs')];
            if ($filters['status'] !== '') $base->where('status', $filters['status']);

            return [$totals, $base->paginate(25, total: (int) $totals->records)->withQueryString(), $options];
        });
        $columns=$service->columns($filters);
        $withSupport = $request->boolean('with_support');
        $users = match (true) {
            $withSupport => $this->operatorOptions($filters, $service),
            $filters['user_id'] !== '' => User::query()->whereKey($filters['user_id'])->get(['id', 'name']),
            default => new Collection,
        };
        if($filters['status']!=='')$statusOptions[$filters['status']]=$service::statusLabel($filters['status']);
        $hasDetail=$filters['kind']==='fulfillment'||($filters['kind']==='returns'&&$filters['scope']==='export');
        $periodNote=match($filters['kind']){
            'receipts'=>'Tanggal mengikuti pertama kali box diterima. Satu baris mewakili satu box, pemindahan tidak menambah penerimaan.',
            'shipments'=>'Tanggal mengikuti Selesaikan permintaan. Pallet siap yang belum dikirim tidak dihitung sebagai barang keluar.',
            'stock'=>'Tanggal mengikuti pertama kali diterima. Hanya stok aktif yang ditampilkan, penempatan fisik terpisah dari tujuan reservasi.',
            'fulfillment'=>'Tanggal mengikuti tenggat pengiriman. Terpenuhi berbeda dari sudah selesai dikirim.',
            'returns'=>$filters['scope']==='export'?'Tanggal mengikuti konfirmasi revisi/pengembalian. Pengembalian tidak dihitung sebagai penerimaan baru.':'Catatan pengambilan berstatus dikembalikan/redo, tanggal perubahan terakhir dan operator pada catatan asal.'};
        return \App\Support\ReportPageResponse::make($request, 'operator.reports.records', compact('filters','rows','columns','totals','users','service','statusOptions','hasDetail','periodNote','withSupport')+['kinds'=>$service::KINDS]);
    }

    public function operators(Request $request, WarehouseReportService $service)
    {
        $filters = $service->filters($request);
        abort_if($filters['kind'] === 'shipments' || $this->domesticRoute($filters) !== null, 404);

        return response()->json(['html' => view('shared.partials.report-operators', [
            'id' => 'record-user', 'placeholder' => 'Semua operator', 'filters' => $filters,
            'users' => $this->operatorOptions($filters, $service),
        ])->render()])->header('Cache-Control', 'private, no-store');
    }

    private function operatorOptions(array $filters, WarehouseReportService $service): Collection
    {
        $actors = $service->query(array_replace($filters, ['user_id' => '']))->reorder()->select('actor_id')->distinct();

        return User::where(fn ($query) => $query->whereIn('id', $actors)
            ->when($filters['user_id'] !== '', fn ($query) => $query->orWhere('id', $filters['user_id'])))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function export(Request $request, WarehouseReportService $service)
    {
        $filters=$service->filters($request);
        if ($filters['kind'] === 'shipments') return app(ShipmentReportController::class)->export($request, app(\App\Services\ShipmentReportService::class));
        if($route=$this->domesticRoute($filters,true))return redirect()->route($route,array_filter($filters,fn($v)=>$v!==''));
        $sheet = (new WarehouseRecordsExport($service->query($filters), $filters))->stream();
        $name = 'laporan_'.$filters['scope'].'_'.$filters['kind'].'_'.now()->format('Ymd_His').'.xlsx';

        return ReportSnapshot::read(fn () => (new StreamingWorkbook)->download([$sheet], $name));
    }

    public function detail(Request $request, int $record, WarehouseReportService $service)
    {
        $filters=$service->filters($request);
        abort_unless(in_array($filters['kind'],['returns','fulfillment']),404);
        $row=$service->query($filters)->where('record_id',$record)->first();abort_unless($row,404);
        $export=$filters['scope']==='export';
        if($filters['kind']==='returns'&&$export){
            $snapshot=json_decode(AuditLog::findOrFail($record)->new_values,true,512,JSON_THROW_ON_ERROR);
            $all=collect($snapshot['boxes']??[])->map(fn($r)=>(object)($r+['pallet_number'=>$snapshot['pallet_number']??null]));$page=max(1,(int)$request->input('page',1));
            $lines=new LengthAwarePaginator($all->forPage($page,50)->values(),$all->count(),50,$page,['path'=>$request->url(),'query'=>$request->query()]);
            $columns=['box_number'=>'ID Box','part_number'=>'Nomor part','pcs_quantity'=>'PCS','pallet_number'=>'Pallet asal',
                'from_location'=>'Lokasi asal','warehouse_location'=>'Lokasi pengembalian','first_received_at'=>'Pertama diterima'];
        }elseif($filters['kind']==='fulfillment'&&$export){
            $lines=DB::table('export_fulfillment_boxes as box')->join('export_planned_pallet_items as item','item.id','=','box.export_planned_pallet_item_id')
                ->join('export_planned_pallets as pallet','pallet.id','=','item.export_planned_pallet_id')->where('pallet.export_pallet_plan_id',$record)
                ->select('box.box_number','item.part_number','box.pcs_quantity','box.first_received_at','box.placed_at','pallet.position as pallet_number','pallet.location_code as warehouse_location')
                ->orderBy('pallet.position')->orderBy('box.first_received_at')->orderBy('box.id')->paginate(50)->withQueryString();
            $columns=['box_number'=>'ID Box','part_number'=>'Nomor part','pcs_quantity'=>'PCS','pallet_number'=>'Pallet',
                'warehouse_location'=>'Lokasi tujuan','first_received_at'=>'Pertama diterima','placed_at'=>'Ditempatkan'];
        }elseif($filters['kind']==='fulfillment'){
            $lines=DB::table('delivery_order_items')->where('delivery_order_id',$record)->orderBy('id')->paginate(50)->withQueryString();
            $columns=['part_number'=>'Nomor part','quantity'=>'Kebutuhan PCS','fulfilled_quantity'=>'Terpenuhi PCS'];
        }else abort(404);
        return \App\Support\ReportPageResponse::make($request, 'operator.reports.record-detail',compact('row','filters','lines','columns','service'));
    }
}
