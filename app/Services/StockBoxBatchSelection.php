<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StockBoxBatchSelection
{
    public const QUERY_CHUNK = 500;

    public static function numbers(Request $request): array
    {
        $numbers = $request->validate(['box_numbers' => 'required|array|list|min:1'])['box_numbers'];
        $seen = [];
        foreach ($numbers as $index => $number) {
            if (! is_string($number) || trim($number) === '' || mb_strlen($number) > 255) {
                throw ValidationException::withMessages(["box_numbers.$index" => 'Masukkan ID Box yang valid.']);
            }
            $key = 'box:'.$number;
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["box_numbers.$index" => 'ID Box '.$number.' dipilih lebih dari sekali.']);
            }
            $seen[$key] = true;
        }

        return $numbers;
    }

    public static function fingerprint(array $numbers): string
    {
        return hash('sha256', json_encode($numbers, JSON_THROW_ON_ERROR));
    }

    public static function confirmedNumbers(Request $request, array $review): array
    {
        // Existing reviews can still be confirmed during deployment.
        if (isset($review['numbers'])) {
            return $review['numbers'];
        }

        $numbers = self::numbers($request);
        if (! hash_equals($review['numbers_hash'] ?? '', self::fingerprint($numbers))) {
            throw ValidationException::withMessages(['stock' => 'Pilihan box berubah. Tinjau ulang sebelum mengonfirmasi.']);
        }

        return $numbers;
    }

    /** Read small groups of query parameters while keeping the entire business action in one batch. */
    public static function read(array $values, callable $query): Collection
    {
        sort($values);
        $result = collect();
        foreach (array_chunk($values, self::QUERY_CHUNK) as $chunk) {
            foreach ($query($chunk) as $row) {
                $result->push($row);
            }
        }

        return $result;
    }
}
