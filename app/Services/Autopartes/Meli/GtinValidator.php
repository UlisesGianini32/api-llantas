<?php

namespace App\Services\Autopartes\Meli;

/**
 * P1-03: Clasificador y validador estricto de códigos universales (GTIN/UPC/EAN).
 *
 * Nunca asume que verified_barcode, el código interno o el MPN sea un GTIN válido.
 * Exige formato GS1 y dígito verificador módulo 10 antes de permitir su aprobación.
 */
final class GtinValidator
{
    public const TYPE_NONE = 'none';

    public const TYPE_INTERNAL_CODE = 'internal_code';

    public const TYPE_MPN = 'mpn';

    public const TYPE_EAN_8 = 'ean_8';

    public const TYPE_UPC_12 = 'upc_12';

    public const TYPE_EAN_13 = 'ean_13';

    public const TYPE_GTIN_14 = 'gtin_14';

    public const TYPE_INVALID = 'invalid';

    /**
     * @return array{
     *     raw: ?string,
     *     normalized: ?string,
     *     type: string,
     *     is_valid_gtin: bool,
     *     error: ?string
     * }
     */
    public static function inspect(?string $value, ?string $internalCode = null, ?string $mpn = null): array
    {
        $trimmed = $value !== null ? trim($value) : '';
        if ($trimmed === '') {
            return [
                'raw' => null,
                'normalized' => null,
                'type' => self::TYPE_NONE,
                'is_valid_gtin' => false,
                'error' => null,
            ];
        }

        $upper = mb_strtoupper($trimmed);
        if ($internalCode !== null && $internalCode !== '' && mb_strtoupper(trim($internalCode)) === $upper) {
            return [
                'raw' => $trimmed,
                'normalized' => $trimmed,
                'type' => self::TYPE_INTERNAL_CODE,
                'is_valid_gtin' => false,
                'error' => 'El valor coincide con el código interno de la autoparte; no es un GTIN/UPC/EAN.',
            ];
        }

        if ($mpn !== null && $mpn !== '' && mb_strtoupper(trim($mpn)) === $upper && ! ctype_digit($trimmed)) {
            return [
                'raw' => $trimmed,
                'normalized' => $trimmed,
                'type' => self::TYPE_MPN,
                'is_valid_gtin' => false,
                'error' => 'El valor corresponde al número de parte del fabricante (MPN), no a un GTIN.',
            ];
        }

        if (! ctype_digit($trimmed)) {
            return [
                'raw' => $trimmed,
                'normalized' => $trimmed,
                'type' => self::TYPE_INVALID,
                'is_valid_gtin' => false,
                'error' => 'Un GTIN/UPC/EAN válido solo puede contener dígitos numéricos (8, 12, 13 o 14 dígitos).',
            ];
        }

        $type = match (strlen($trimmed)) {
            8 => self::TYPE_EAN_8,
            12 => self::TYPE_UPC_12,
            13 => self::TYPE_EAN_13,
            14 => self::TYPE_GTIN_14,
            default => self::TYPE_INVALID,
        };

        if ($type === self::TYPE_INVALID) {
            return [
                'raw' => $trimmed,
                'normalized' => $trimmed,
                'type' => self::TYPE_INVALID,
                'is_valid_gtin' => false,
                'error' => 'Longitud inválida para GTIN (se requieren 8, 12, 13 o 14 dígitos).',
            ];
        }

        if (! self::hasValidGs1CheckDigit($trimmed)) {
            return [
                'raw' => $trimmed,
                'normalized' => $trimmed,
                'type' => $type,
                'is_valid_gtin' => false,
                'error' => 'El dígito de control GS1 módulo 10 no es válido.',
            ];
        }

        return [
            'raw' => $trimmed,
            'normalized' => $trimmed,
            'type' => $type,
            'is_valid_gtin' => true,
            'error' => null,
        ];
    }

    public static function hasValidGs1CheckDigit(string $digits): bool
    {
        if (! ctype_digit($digits) || ! in_array(strlen($digits), [8, 12, 13, 14], true)) {
            return false;
        }

        $len = strlen($digits);
        $checkDigit = (int) $digits[$len - 1];
        $sum = 0;

        // GS1 estándar: contando desde la derecha sin el dígito verificador, posiciones impares x3, pares x1.
        for ($i = $len - 2, $posFromRight = 1; $i >= 0; $i--, $posFromRight++) {
            $digit = (int) $digits[$i];
            $sum += ($posFromRight % 2 === 1) ? $digit * 3 : $digit;
        }

        $expected = (10 - ($sum % 10)) % 10;

        return $checkDigit === $expected;
    }
}
