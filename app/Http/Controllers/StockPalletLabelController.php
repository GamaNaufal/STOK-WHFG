<?php

namespace App\Http\Controllers;

use App\Models\{MasterLocation, Pallet};
use Illuminate\Http\Request;

class StockPalletLabelController extends Controller
{
    public function __invoke(Request $request, Pallet $pallet)
    {
        $locationCode = $pallet->labelLocationCode();
        abort_if($locationCode === null, 409, 'Simpan lokasi pallet sebelum mencetak label.');

        $user = $request->user();
        $fromInput = $request->query('from') === 'input' && $user->canAccess('stock_input_print');
        $returnUrl = !$fromInput && $user->canAccess('stock_view')
            ? route('stock-view.index', ['view_mode' => 'pallet']) : route('stock-input.index');

        return $this->render($pallet, $locationCode, $returnUrl);
    }

    public function destination(Request $request)
    {
        $data = $request->validate(['pallet_id' => 'required|integer|min:1', 'location_id' => 'required|integer|min:1']);
        abort_unless((int) $request->session()->get('current_pallet_id') === (int) $data['pallet_id']
            && $request->session()->get('current_pallet_source', 'new') === 'new',
            409, 'Pilih kembali tujuan pada pallet input yang masih aktif.');

        $pallet = Pallet::findOrFail($data['pallet_id']);
        abort_if($pallet->stockLocation()->exists(), 409, 'Pallet sudah memiliki lokasi tersimpan. Cetak label dari detail pallet.');
        $location = MasterLocation::findOrFail($data['location_id']);
        abort_if($location->is_occupied, 409, 'Lokasi tujuan sudah terisi. Pilih lokasi lain.');

        return $this->render($pallet, $location->code, route('stock-input.index'), 'LOKASI TUJUAN');
    }

    private function render(Pallet $pallet, string $locationCode, string $returnUrl, string $locationTitle = 'LOKASI PALLET')
    {
        return response()->view('shared.print.local-pallet-label', compact('pallet', 'locationCode', 'returnUrl', 'locationTitle')
            + ['printedAt' => now()])->header('Cache-Control', 'private, no-store');
    }
}
