<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockBoxDeletionBatch
{
    public const LIMIT = 100;

    public function numbers(Request $request): array
    {
        return $request->validate([
            'box_numbers' => 'required|array|list|min:1|max:'.self::LIMIT,
            'box_numbers.*' => 'required|string|max:255|distinct:strict',
        ])['box_numbers'];
    }

    public function review(Request $request, string $scope, array $selection): array
    {
        $eligible = $this->eligible($selection);
        $token = $eligible ? Crypt::encryptString(json_encode([
            'actor' => $request->user()->id,
            'scope' => $scope,
            'expires' => now()->addMinutes(15)->timestamp,
            'numbers' => array_column($eligible, 'number'),
            'fingerprint' => $this->fingerprint($selection),
            'reference' => Str::uuid()->toString(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) : null;

        return [
            'rows' => array_map(fn ($row) => array_diff_key($row, array_flip(['id', 'version'])), $selection['rows']),
            'locations' => array_values(array_filter(array_column($selection['empty_pallets'], 'location'))),
            'count' => count($eligible),
            'pcs' => array_sum(array_column($eligible, 'pcs')),
            'token' => $token,
        ];
    }

    public function confirmation(Request $request, string $scope): array
    {
        $data = $request->validate([
            'token' => 'required|string|max:200000',
            'reason' => 'required|string|min:3|max:500',
            'confirmed' => 'accepted',
        ]);

        try {
            $review = json_decode(Crypt::decryptString($data['token']), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException | \JsonException) {
            $review = null;
        }

        if (($review['actor'] ?? null) !== $request->user()->id || ($review['scope'] ?? null) !== $scope
            || ($review['expires'] ?? 0) <= now()->timestamp) {
            throw ValidationException::withMessages(['stock' => 'Tinjauan penghapusan tidak berlaku. Tinjau ulang pilihan box.']);
        }

        return $review + ['reason' => $data['reason']];
    }

    public function assertCurrent(array $review, array $selection): void
    {
        $blocked = array_values(array_filter($selection['rows'], fn ($row) => $row['reason'] !== null));
        if ($blocked) {
            throw ValidationException::withMessages([
                'stock' => array_map(fn ($row) => 'ID '.$row['number'].' — '.$row['reason'], $blocked),
            ]);
        }

        if (! hash_equals($review['fingerprint'], $this->fingerprint($selection))) {
            throw ValidationException::withMessages(['stock' => 'Data box, pallet, atau lokasi berubah. Tinjau ulang pilihan box.']);
        }
    }

    private function eligible(array $selection): array
    {
        return array_values(array_filter($selection['rows'], fn ($row) => $row['reason'] === null));
    }

    private function fingerprint(array $selection): string
    {
        return hash('sha256', json_encode([$this->eligible($selection), $selection['empty_pallets']], JSON_THROW_ON_ERROR));
    }
}
