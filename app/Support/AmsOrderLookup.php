<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class AmsOrderLookup
{
    /**
     * Los identificadores de Mercado Libre se tratan siempre como cadenas.
     */
    public static function normalize(string $input): ?string
    {
        if (strlen($input) > 64) {
            return null;
        }

        $value = preg_replace('/^(?:pedido\\s*)?#?\\s*(?:pack\\s*-\\s*)?/i', '', trim($input));

        return is_string($value) && preg_match('/^[0-9]{1,32}$/D', $value) === 1 && ltrim($value, '0') !== ''
            ? $value
            : null;
    }

    /**
     * Devuelve las órdenes exactas y las demás órdenes de su paquete/envío.
     * El alcance de cuenta se aplica tanto a la coincidencia como a la expansión.
     *
     * @return array<int, int>
     */
    public static function matchingIds(string $number, int $accountId): array
    {
        $forms = [$number, 'PACK-'.$number];
        // SQLite se usa en pruebas; MariaDB/MySQL en producción.
        $rawPack = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(JSON_EXTRACT(raw, '$.pack_id') AS TEXT)"
            : "JSON_UNQUOTE(JSON_EXTRACT(raw, '$.pack_id'))";
        $effectivePack = "COALESCE(NULLIF(TRIM(pack_id), ''), {$rawPack})";

        $matches = DB::table('meli_orders')
            ->where('meli_account_id', $accountId)
            ->where(function (Builder $query) use ($number, $forms, $rawPack): void {
                $query->where('order_id', $number)
                    ->orWhere('shipping_id', $number)
                    ->orWhereIn('display_id', $forms)
                    ->orWhereIn('pack_id', $forms)
                    ->orWhere(function (Builder $legacy) use ($forms, $rawPack): void {
                        self::whereLegacyPack($legacy, $forms, $rawPack);
                    });
            })
            ->select('id', 'shipping_id')
            ->selectRaw("{$effectivePack} AS effective_pack")
            ->get();

        if ($matches->isEmpty()) {
            return [];
        }

        $ids = $matches->pluck('id')->all();
        $shippingIds = $matches->pluck('shipping_id')
            ->map(fn ($id): string => trim((string) $id))
            ->filter(fn (string $id): bool => $id !== '' && $id !== '0')
            ->unique()->values()->all();
        $packIds = $matches->pluck('effective_pack')
            ->flatMap(function ($pack): array {
                $packNumber = self::normalize((string) $pack);

                return $packNumber !== null && $packNumber !== '0' ? [$packNumber, 'PACK-'.$packNumber] : [];
            })->unique()->values()->all();

        return DB::table('meli_orders')
            ->where('meli_account_id', $accountId)
            ->where(function (Builder $query) use ($ids, $shippingIds, $packIds, $rawPack): void {
                $query->whereIn('id', $ids);
                if ($shippingIds !== []) {
                    $query->orWhereIn('shipping_id', $shippingIds);
                }
                if ($packIds !== []) {
                    $query->orWhereIn('pack_id', $packIds)
                        ->orWhere(function (Builder $legacy) use ($packIds, $rawPack): void {
                            self::whereLegacyPack($legacy, $packIds, $rawPack);
                        });
                }
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private static function whereLegacyPack(Builder $query, array $packIds, string $rawPack): void
    {
        $query->where(function (Builder $missing): void {
            $missing->whereNull('pack_id')->orWhere('pack_id', '');
        })->whereIn(DB::raw($rawPack), $packIds);
    }
}
