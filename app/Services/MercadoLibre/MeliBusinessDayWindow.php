<?php

declare(strict_types=1);

namespace App\Services\MercadoLibre;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Resuelve límites de día comercial en zona horaria de operación (America/Hermosillo, UTC-7)
 * manteniendo los timestamps persistidos y consultas SQL/API en UTC estricto.
 *
 * Para consultas SQL se expone el intervalo semiabierto [startUtc, endExclusiveUtc):
 *   - Inicio inclusivo: YYYY-MM-DD 07:00:00 UTC
 *   - Fin exclusivo:    (YYYY-MM-DD + 1 día) 07:00:00 UTC
 *
 * Para la API /orders/search de Mercado Libre (cuyo filtro .from/.to es inclusivo a nivel ms),
 * se expone el extremo superior inclusivo equivalente a (endExclusiveUtc - 1 ms), es decir:
 *   - from: YYYY-MM-DDT07:00:00.000-00:00
 *   - to:   (YYYY-MM-DD + 1 día)T06:59:59.999-00:00
 */
final class MeliBusinessDayWindow
{
    public static function timezone(): string
    {
        $tz = trim((string) config('ams_colecta.business_timezone', 'America/Hermosillo'));

        return $tz !== '' ? $tz : 'America/Hermosillo';
    }

    public static function todayBusinessDate(?CarbonInterface $now = null): string
    {
        $reference = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now('UTC');

        return $reference->setTimezone(self::timezone())->toDateString();
    }

    /**
     * Calcula la ventana UTC para una fecha comercial YYYY-MM-DD en la zona comercial configurada.
     *
     * @return array{
     *     business_date: string,
     *     timezone: string,
     *     start_utc: CarbonImmutable,
     *     end_exclusive_utc: CarbonImmutable,
     *     api_from: string,
     *     api_to: string
     * }
     */
    public static function forBusinessDate(string $businessDate, ?string $timezone = null): array
    {
        $tz = $timezone !== null && trim($timezone) !== '' ? trim($timezone) : self::timezone();
        $localStart = CarbonImmutable::parse($businessDate, $tz)->startOfDay();
        $localEndExclusive = $localStart->addDay();

        $startUtc = $localStart->setTimezone('UTC');
        $endExclusiveUtc = $localEndExclusive->setTimezone('UTC');

        return [
            'business_date' => $localStart->toDateString(),
            'timezone' => $tz,
            'start_utc' => $startUtc,
            'end_exclusive_utc' => $endExclusiveUtc,
            'api_from' => self::formatApiUtc($startUtc),
            'api_to' => self::formatApiUtcEndExclusive($endExclusiveUtc),
        ];
    }

    /**
     * Formatea un extremo inclusivo en UTC para la API de Mercado Libre.
     */
    public static function formatApiUtc(CarbonInterface $instant): string
    {
        return CarbonImmutable::instance($instant)
            ->setTimezone('UTC')
            ->format('Y-m-d\TH:i:s.000-00:00');
    }

    /**
     * Convierte un límite exclusivo UTC [start, endExclusive) al último milisegundo
     * inclusivo aceptado por /orders/search de Mercado Libre.
     */
    public static function formatApiUtcEndExclusive(CarbonInterface $endExclusive): string
    {
        return CarbonImmutable::instance($endExclusive)
            ->setTimezone('UTC')
            ->subSecond()
            ->format('Y-m-d\TH:i:s.999-00:00');
    }
}
