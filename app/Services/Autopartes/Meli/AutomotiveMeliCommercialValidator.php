<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\User;
use App\Services\Autopartes\AutomotivePriceService;
use App\Services\MercadoLibre\MeliAccountAccessService;
use Illuminate\Validation\ValidationException;

/**
 * P1-01 & P1-04: Servicio centralizado de validación comercial y elegibilidad de publicación.
 *
 * Impide que un formulario HTTP o una respuesta de IA marque directamente una ficha como
 * lista para publicar ('ready' / 'publishable') sin superar todas las validaciones reales.
 */
class AutomotiveMeliCommercialValidator
{
    public function __construct(
        private readonly AutomotivePriceService $priceService,
        private readonly MeliAccountAccessService $accountAccess,
    ) {}

    /**
     * P1-01: Valida que un guardado manual HTTP no intente forzar el estado 'ready'.
     */
    public function assertManualStatusAllowed(string $status): string
    {
        if ($status === AutomotiveMeliDraft::COMMERCIAL_READY) {
            throw ValidationException::withMessages([
                'commercial_status' => 'No está permitido marcar manualmente una ficha como lista para publicar. Utilice el flujo de aprobación comercial validado.',
            ]);
        }

        if (! in_array($status, AutomotiveMeliDraft::MANUAL_COMMERCIAL_STATUSES, true)) {
            throw ValidationException::withMessages([
                'commercial_status' => 'Estado comercial manual inválido.',
            ]);
        }

        return $status;
    }

    /**
     * P1-04: Evalúa de forma centralizada los 3 niveles diferenciados:
     * - prepared: ficha comercial preparada (título, categoría ML, marca/MPN).
     * - approved: ficha aprobada explícitamente por un usuario autorizado sin contradicciones ni revisión pendiente.
     * - publishable: ficha aprobada + elegibilidad comercial (AutomotivePriceService + stock) + atributos + fotos + cuenta ML autorizada.
     *
     * @param  array{physical: int, reserved: int, available: int}|null  $precomputedStock
     * @return array{
     *     approval_status: string,
     *     is_prepared: bool,
     *     is_approved: bool,
     *     is_publishable: bool,
     *     blocking_reasons: list<string>,
     *     sellability: array<string, mixed>,
     *     gtin: array<string, mixed>
     * }
     */
    public function evaluate(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?AutomotiveMeliDraft $draft,
        ?int $meliAccountId = null,
        ?User $actor = null,
        ?AutomotivePartBranchSetting $setting = null,
        ?array $precomputedStock = null,
    ): array {
        $sellability = $this->priceService->evaluateSellability(
            $branch,
            $part,
            null,
            $setting,
            $precomputedStock
        );

        $gtin = GtinValidator::inspect(
            $draft?->universal_code,
            $part->code,
            $draft?->commercial_mpn ?: $part->manufacturer_part_number
        );

        $reasons = [];

        $hasTitle = filled($draft?->commercial_title);
        $hasCategory = filled($draft?->meli_category_id);
        $hasBrandOrCandidate = filled($draft?->verified_brand) || filled($draft?->commercial_brand) || filled($draft?->candidate_brand);
        $hasMpn = filled($draft?->commercial_mpn ?: $part->manufacturer_part_number);

        $isPrepared = $hasTitle && $hasCategory && $hasBrandOrCandidate && $hasMpn;
        if (! $hasTitle) {
            $reasons[] = 'Falta título comercial.';
        }
        if (! $hasCategory) {
            $reasons[] = 'Falta categoría de Mercado Libre.';
        }
        if (! $hasBrandOrCandidate) {
            $reasons[] = 'Falta marca comercial o marca verificada.';
        }
        if (! $hasMpn) {
            $reasons[] = 'Falta número de parte (MFG Part #).';
        }

        $contradictions = is_array($draft?->ai_contradictions_json) ? $draft->ai_contradictions_json : [];
        $hasContradictions = count($contradictions) > 0;
        if ($hasContradictions) {
            $reasons[] = 'Existen contradicciones técnicas pendientes de resolver.';
        }

        if ($draft?->universal_code !== null && trim((string) $draft->universal_code) !== '' && ! $gtin['is_valid_gtin']) {
            $reasons[] = 'El código universal capturado no es un GTIN válido: '.($gtin['error'] ?? 'formato inválido');
        }

        $hasHumanApproval = $draft !== null
            && $draft->approved_by !== null
            && $draft->approved_at !== null
            && ! (bool) $draft->ai_needs_human_review
            && ! $hasContradictions
            && $draft->commercial_status !== AutomotiveMeliDraft::COMMERCIAL_BLOCKED;

        $isApproved = $isPrepared && $hasHumanApproval;
        if ($isPrepared && ! $hasHumanApproval) {
            $reasons[] = 'La ficha requiere revisión y aprobación comercial explícita.';
        }

        // Atributos obligatorios
        $missingAttributes = is_array($draft?->missing_attributes_json) ? $draft->missing_attributes_json : [];
        if (count($missingAttributes) > 0) {
            $reasons[] = 'Faltan atributos obligatorios de la categoría ML ('.count($missingAttributes).').';
        }

        // Fotografías aprobadas
        $hasApprovedMedia = $draft !== null
            && (int) $draft->media_count > 0
            && $draft->media_status === AutomotiveMeliDraft::MEDIA_READY;
        if (! $hasApprovedMedia) {
            $reasons[] = 'Faltan fotografías aprobadas.';
        }

        // Elegibilidad comercial de AutomotivePriceService (is_sellable, !sale_blocked, identidad, precio aprobado, stock disponible)
        foreach ($sellability['reasons'] as $sellReason) {
            $reasons[] = $sellReason;
        }

        // Cuenta ML autorizada
        $effectiveAccountId = $meliAccountId ?? $draft?->meli_account_id;
        $hasAuthorizedAccount = $effectiveAccountId !== null && $effectiveAccountId > 0;
        if ($hasAuthorizedAccount && $actor !== null) {
            $hasAuthorizedAccount = $this->accountAccess->hasAccess($actor, $effectiveAccountId);
        }
        if (! $hasAuthorizedAccount) {
            $reasons[] = 'Requiere una cuenta de Mercado Libre autorizada seleccionada.';
        }

        $isPublishable = $isApproved
            && (bool) $sellability['eligible']
            && count($missingAttributes) === 0
            && $hasApprovedMedia
            && $hasAuthorizedAccount
            && ($draft?->universal_code === null || trim((string) $draft->universal_code) === '' || ($gtin['is_valid_gtin'] && (bool) $draft->gtin_verified));

        $approvalStatus = match (true) {
            $isPublishable => AutomotiveMeliDraft::APPROVAL_PUBLISHABLE,
            $isApproved => AutomotiveMeliDraft::APPROVAL_APPROVED,
            $isPrepared => AutomotiveMeliDraft::APPROVAL_PREPARED,
            default => AutomotiveMeliDraft::APPROVAL_UNPREPARED,
        };

        return [
            'approval_status' => $approvalStatus,
            'is_prepared' => $isPrepared,
            'is_approved' => $isApproved,
            'is_publishable' => $isPublishable,
            'blocking_reasons' => array_values(array_unique($reasons)),
            'sellability' => $sellability,
            'gtin' => $gtin,
        ];
    }
}
