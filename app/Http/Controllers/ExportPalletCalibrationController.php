<?php

namespace App\Http\Controllers;

use App\Services\ExportPalletCalibrationService;
use Illuminate\Http\Request;

class ExportPalletCalibrationController extends Controller
{
    public function edit(int $delivery, Request $request, ExportPalletCalibrationService $service)
    {
        return view('export.fulfillment.calibration', $service->editor($delivery, $request->user()));
    }

    public function preview(int $delivery, Request $request, ExportPalletCalibrationService $service)
    {
        return response()->json(['rows' => $service->submit($delivery, $this->payload($request), $request->user(), true)]);
    }

    public function save(int $delivery, Request $request, ExportPalletCalibrationService $service)
    {
        $service->submit($delivery, $this->payload($request), $request->user(), false);
        $request->session()->flash('success', 'Kalibrasi pallet disimpan. Gunakan hasil cetak terbaru untuk pallet yang berubah.');
        return response()->json(['url' => route('export.fulfillment.placement-queue', ['delivery' => $delivery])]);
    }

    private function payload(Request $request): array
    {
        return $request->validate([
            'token' => 'required|string|size:64',
            'rows' => 'required|array|list|max:500',
            'rows.*' => 'array:id,location,boxes,missing,position',
            'rows.*.id' => 'present|nullable|integer|min:1',
            'rows.*.location' => 'required|integer|min:1',
            'rows.*.boxes' => 'present|array|list',
            'rows.*.missing' => 'present|array|max:500',
        ]);
    }
}
