<?php

namespace App\Services\Autopartes\Ai;

/**
 * Contrato común intercambiable para proveedores de IA del módulo Autopartes Mercado Libre ($0 USD).
 *
 * Fase 1 define exclusivamente el contrato; los adaptadores concretos (Groq GPT-OSS-120B / 20B
 * e importación semiautomática de ChatGPT Plus) se implementan en Fase 2.
 */
interface AutomotiveAiProvider
{
    public function name(): string;

    public function model(): string;

    /**
     * Debe devolver true para cualquier proveedor habilitado bajo presupuesto de $0 USD.
     * Prohibido realizar fallback automático hacia proveedores de pago.
     */
    public function isFreeTier(): bool;

    /**
     * Enriquecimiento comercial estructurado usando exclusivamente datos técnicos públicos.
     *
     * @param  array<string, mixed>  $publicTechnicalPayload
     * @return array<string, mixed>
     */
    public function enrichPart(array $publicTechnicalPayload): array;
}
