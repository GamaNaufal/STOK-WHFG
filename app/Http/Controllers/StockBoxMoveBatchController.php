<?php

namespace App\Http\Controllers;

use App\Services\StockBoxMoveBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockBoxMoveBatchController extends Controller
{
    public function __construct(private readonly StockBoxMoveBatch $batch) {}

    public function destinations(Request $request, string $scope): JsonResponse
    {
        $this->authorizeMove($request);
        $data = $request->validate(['q' => 'nullable|string|max:100']);

        return response()->json(['pallets' => $this->batch->destinations($scope, trim($data['q'] ?? ''))]);
    }

    public function preview(Request $request, string $scope): JsonResponse
    {
        $this->authorizeMove($request);
        $data = $request->validate([
            'box_numbers' => 'required|array|list|min:1|max:'.StockBoxMoveBatch::LIMIT,
            'box_numbers.*' => 'required|string|max:255|distinct:strict',
            'pallet_id' => 'required|integer|min:1',
        ]);

        return response()->json($this->batch->review($scope, $data['box_numbers'], (int) $data['pallet_id'], $request->user()));
    }

    public function confirm(Request $request, string $scope): JsonResponse
    {
        $this->authorizeMove($request);
        $data = $request->validate(['token' => 'required|string|max:200000', 'confirmed' => 'accepted']);

        return response()->json($this->batch->confirm($scope, $data['token'], $request->user()));
    }

    private function authorizeMove(Request $request): void
    {
        abort_unless($request->user()->canAccess('stock_box_move_batch'), 403);
    }
}
