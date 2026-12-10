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
 * P1-01, P1-03 & P1-04: Servicio centralizado y estricto de validación comercial y elegibilidad.
 *
 * No permite publicación con:
 * - Marca solamente candidata (exige verified_brand o commercial_brand aprobada con evidencia).
 * - Identidad comercial insuficiente.
 * - Categoría no validada o metadatos vencidos.
 * - Atributos obligatorios no consultados o incompletos.
 * - Contradicciones sin resolver.
 * - GTIN requerido sin verificar.
 * - Fotografías sin aprobación.
 * - Cuenta ML no autorizada.
 */
class AutomotiveMeliCommercialValidator
{
    public function __construct(
        private readonly AutomotivePriceService $priceService,
        private readonly MeliAccountAccessService $accountAccess,
    ) {}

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
        $hasVerifiedBrand = filled($draft?->verified_brand);
        $hasAnyBrand = $hasVerifiedBrand || filled($draft?->commercial_brand) || filled($draft?->candidate_brand);
        $hasMpn = filled($draft?->commercial_mpn ?: $part->manufacturer_part_number);

        $isPrepared = $hasTitle && $hasCategory && $hasAnyBrand && $hasMpn;
        if (! $hasTitle) {
            $reasons[] = 'Falta título comercial.';
        }
        if (! $hasCategory) {
            $reasons[] = 'Falta categoría de Mercado Libre.';
        }
        if (! $hasVerifiedBrand) {
            $reasons[] = $hasAnyBrand
                ? 'La marca solo es candidata o sin verificación; se requiere marca verificada para publicar.'
                : 'Falta marca verificada.';
        }
        if (! $hasMpn) {
            $reasons[] = 'Falta número de parte (MFG Part #).';
        }

        // P1-03: Identidad comercial verificada en el catálogo de autopartes
        if ($part->identity_status !== AutomotivePart::STATUS_VERIFIED) {
            $reasons[] = 'Identidad comercial insuficiente: la autoparte debe estar en estado verified.';
        }

        // P1-03: Categoría validada y metadatos vigentes
        $ttlDays = max(1, (int) config('autopartes.meli.ai_category_metadata_ttl_days', 30));
        $categoryValidated = $hasCategory
            && $draft?->category_validated_at !== null
            && $draft->category_validated_at->greaterThanOrEqualTo(now()->subDays($ttlDays));
        if ($hasCategory && ! $categoryValidated) {
            $reasons[] = $draft?->category_validated_at === null
                ? 'La categoría de Mercado Libre aún no ha sido validada contra el catálogo oficial.'
                : 'Los metadatos de la categoría están desactualizados; vuelva a consultar Mercado Libre.';
        }

        // P1-03: Diferenciar atributos no consultados vs consultados y completos
        $attributesConsulted = $draft?->attributes_consulted_at !== null;
        $missingAttributes = is_array($draft?->missing_attributes_json) ? $draft->missing_attributes_json : [];
        if (! $attributesConsulted) {
            $reasons[] = 'Los atributos obligatorios de la categoría todavía no han sido consultados.';
        } elseif (count($missingAttributes) > 0) {
            $reasons[] = 'Faltan atributos obligatorios de la categoría ML ('.count($missingAttributes).').';
        }

        // Contradicciones activas (incluyendo compatibilidades contradictorias)
        $contradictions = is_array($draft?->ai_contradictions_json) ? $draft->ai_contradictions_json : [];
        $hasContradictions = count($contradictions) > 0;
        if ($hasContradictions) {
            $reasons[] = 'Existen contradicciones técnicas o de compatibilidad pendientes de resolver.';
        }

        // P1-03: GTIN requerido o capturado debe estar validado y verificado
        $gtinRequired = (bool) ($draft?->gtin_required ?? false);
        $hasUniversalCode = $draft?->universal_code !== null && trim((string) $draft->universal_code) !== '';
        $gtinOk = true;
        if ($gtinRequired && (! $hasUniversalCode || ! $gtin['is_valid_gtin'] || ! (bool) $draft?->gtin_verified)) {
            $gtinOk = false;
            $reasons[] = 'La categoría exige un código universal (GTIN/UPC/EAN) válido y verificado.';
        } elseif ($hasUniversalCode && (! $gtin['is_valid_gtin'] || ! (bool) $draft?->gtin_verified)) {
            $gtinOk = false;
            $reasons[] = 'El código universal capturado requiere formato GS1 válido y verificación explícita.';
        }

        // Aprobación humana explícita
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

        // P1-02: Disponibilidad efectiva de fotografías (aprobadas + derechos autorizados + referencia ML utilizable)
        $usableMediaCount = (int) ($draft?->media_usable_count ?? $draft?->media_count ?? 0);
        $hasApprovedMedia = $draft !== null
            && $usableMediaCount > 0
            && (int) $draft->media_count > 0
            && $draft->media_status === AutomotiveMeliDraft::MEDIA_READY;
        if (! $hasApprovedMedia) {
            $reasons[] = 'Faltan fotografías aprobadas y cargadas con referencia utilizable en Mercado Libre.';
        }

        // Elegibilidad comercial de AutomotivePriceService (is_sellable, !sale_blocked, precio aprobado, stock disponible)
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
            && $hasVerifiedBrand
            && $part->identity_status === AutomotivePart::STATUS_VERIFIED
            && $categoryValidated
            && $attributesConsulted
            && count($missingAttributes) === 0
            && $gtinOk
            && $hasApprovedMedia
            && (bool) $sellability['eligible']
            && $hasAuthorizedAccount;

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
