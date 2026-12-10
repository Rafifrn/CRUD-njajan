<?php

namespace App\Services;

use App\Models\Makanan;
use App\Models\Minuman;
use Illuminate\Validation\ValidationException;

/**
 * Turns a client's selected option ids into a validated, DB-priced selection for one product.
 * The client only ever sends ids: group membership, required/single rules and price deltas come from the DB.
 */
class OptionPricing
{
    /**
     * Canonical form of the client's ids: unique ints, ascending. Same product + same ids = same cart line.
     *
     * @return array<int, int>
     */
    public static function normalize(mixed $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
        sort($ids);

        return $ids;
    }

    /**
     * @param  array<int, int>  $ids  output of normalize()
     * @return array{delta:int, snapshot:array<int, array{group:string,option:string,price_delta:int}>}
     *
     * @throws ValidationException (key "cart") with an Indonesian message naming the product
     */
    public static function resolve(Makanan|Minuman $product, array $ids): array
    {
        $groups = $product->optionGroups()->with('options')->get();

        $known = [];
        foreach ($groups as $g) {
            foreach ($g->options as $o) {
                $known[$o->id] = [$g, $o];
            }
        }
        foreach ($ids as $id) {
            if (! isset($known[$id])) {
                self::fail("Pilihan opsi {$product->name} tidak valid. Muat ulang halaman.");
            }
        }

        $snapshot = [];
        $delta = 0;
        foreach ($groups as $g) {
            $picked = $g->options->filter(fn ($o) => in_array($o->id, $ids, true));
            if ($g->selection === 'single' && $picked->count() > 1) {
                self::fail("Pilih maksimal 1 {$g->name} untuk {$product->name}.");
            }
            if ($g->is_required && $picked->isEmpty()) {
                self::fail("{$g->name} wajib dipilih untuk {$product->name}.");
            }
            foreach ($picked as $o) {
                $snapshot[] = ['group' => $g->name, 'option' => $o->name, 'price_delta' => (int) $o->price_delta];
                $delta += (int) $o->price_delta;
            }
        }

        return ['delta' => $delta, 'snapshot' => $snapshot];
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['cart' => $message]);
    }
}
