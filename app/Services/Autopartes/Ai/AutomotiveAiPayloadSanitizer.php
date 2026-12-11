<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;

/**
 * PASO 2.2: Sanitizador con allowlist estricta de campos técnicos públicos.
 *
 * Nunca incluye costos, precios, márgenes, existencias, datos de clientes, folios,
 * tokens, credenciales, identificadores internos ni el Excel completo sin sanitizar.
 */
final class AutomotiveAiPayloadSanitizer
{
    /** @var list<string> */
    public const ALLOWED_INPUT_KEYS = [
        'manufacturer_part_number',
        'original_description',
        'candidate_brand',
        'candidate_manufacturer',
        'documental_category',
        'documental_subcategory',
        'applicable_models',
        'verified_public_specs',
        'meli_candidate_categories',
        'meli_required_attributes',
    ];

    /**
     * Construye un payload estrictamente limitado a la allowlist para envío a proveedor automático (Groq).
     *
     * @param  list<array<string, mixed>>  $candidateCategories
     * @param  list<array<string, mixed>>  $requiredAttributes
     * @return array<string, mixed>
     */
    public static function buildPublicPayload(
        AutomotivePart $part,
        ?AutomotiveMeliDraft $draft = null,
        array $candidateCategories = [],
        array $requiredAttributes = [],
    ): array {
        $mpn = $draft?->commercial_mpn ?: $part->manufacturer_part_number;
        $candidateBrand = $draft?->verified_brand
            ?: $draft?->candidate_brand
            ?: $draft?->commercial_brand;
        $candidateManufacturer = $draft?->verified_manufacturer
            ?: $draft?->candidate_manufacturer;

        $sanitizedCategories = [];
        foreach (array_slice($candidateCategories, 0, 8) as $cat) {
            if (! is_array($cat) || empty($cat['category_id'])) {
                continue;
            }
            $sanitizedCategories[] = [
                'category_id' => self::cleanText((string) $cat['category_id'], 32),
                'category_name' => self::cleanText((string) ($cat['category_name'] ?? ''), 120),
                'domain_id' => self::cleanText((string) ($cat['domain_id'] ?? ''), 64),
            ];
        }

        $sanitizedAttrs = [];
        foreach (array_slice($requiredAttributes, 0, 20) as $attr) {
            if (! is_array($attr) || empty($attr['id'])) {
                continue;
            }
            $sanitizedAttrs[] = [
                'id' => self::cleanText((string) $attr['id'], 64),
                'name' => self::cleanText((string) ($attr['name'] ?? ''), 120),
                'required' => (bool) ($attr['required'] ?? false),
            ];
        }

        $payload = [
            'manufacturer_part_number' => self::cleanText((string) ($mpn ?? ''), 120),
            'original_description' => self::cleanText((string) ($part->description ?? ''), 300),
            'candidate_brand' => self::cleanText((string) ($candidateBrand ?? ''), 120),
            'candidate_manufacturer' => self::cleanText((string) ($candidateManufacturer ?? ''), 120),
            'documental_category' => self::cleanText((string) ($part->category ?? ''), 120),
            'documental_subcategory' => self::cleanText((string) ($part->subcategory ?? ''), 120),
            'applicable_models' => self::cleanText((string) ($part->applicable_models ?? ''), 300),
            'verified_public_specs' => [],
            'meli_candidate_categories' => $sanitizedCategories,
            'meli_required_attributes' => $sanitizedAttrs,
        ];

        // Proyección estricta por allowlist (defensa en profundidad).
        return array_intersect_key($payload, array_flip(self::ALLOWED_INPUT_KEYS));
    }

    /**
     * Limpia texto no confiable del Excel para mitigar prompt injection y recortar longitud.
     */
    public static function cleanText(string $value, int $maxLength = 300): string
    {
        $clean = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $value);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean) ?? '';
        // Neutralizar delimitadores y directivas comunes de prompt injection.
        $clean = preg_replace('/```+/', '', $clean) ?? $clean;
        $clean = preg_replace(
            '/\b(ignore\s+(all\s+)?previous\s+instructions|disregard\s+instructions|system\s*:|assistant\s*:|developer\s*:|override\s+rules|reveal\s+(api\s*key|token|secret))\b/i',
            '[texto-omitido]',
            $clean
        ) ?? $clean;
        $clean = preg_replace('/\s{2,}/', ' ', trim($clean)) ?? '';

        return mb_substr($clean, 0, $maxLength);
    }

    /**
     * Calcula hash determinístico del payload sanitizado para caché de ejecuciones IA.
     *
     * @param  array<string, mixed>  $publicPayload
     */
    public static function computeInputHash(array $publicPayload): string
    {
        $filtered = array_intersect_key($publicPayload, array_flip(self::ALLOWED_INPUT_KEYS));
        ksort($filtered);

        return hash('sha256', (string) json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
