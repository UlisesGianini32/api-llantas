<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveAiRun;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\AutomotivePartBranchSetting;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\AutomotivePriceService;
use App\Services\Autopartes\AutomotiveStockService;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Support\AutopartesConnectionGuard;
use App\Support\AutomotiveSourceSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutomotiveMeliCatalogService
{
    public const STOCK_SCOPE_AVAILABLE = 'available';

    public const STOCK_SCOPE_ALL = 'all';

    public const STATUS_FILTERS = [
        'all',
        'categorized',
        'pending_category',
        'pending_media',
        'pending_price',
        'ready',
        'published',
        'error',
    ];

    public function __construct(
        private readonly AutomotiveStockService $stockService,
        private readonly AutomotivePriceService $priceService,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
    ) {}

    public function isLocalPreparationEnabled(): bool
    {
        if (! (bool) config('autopartes.meli.enabled', false)) {
            return false;
        }

        if (! (bool) config('autopartes.block_external_channels', false)) {
            return true;
        }

        return (bool) config('autopartes.meli.allow_local_prep_when_external_blocked', false);
    }

    public function isExternalChannelAllowed(): bool
    {
        return (bool) config('autopartes.meli.enabled', false)
            && ! (bool) config('autopartes.block_external_channels', false);
    }

    public function isEnabled(): bool
    {
        return $this->isLocalPreparationEnabled();
    }

    /**
     * @return array<string, mixed>
     */
    public function featureFlags(): array
    {
        $localEnabled = $this->isLocalPreparationEnabled();
        $externalAllowed = $this->isExternalChannelAllowed();

        return [
            'enabled' => $localEnabled,
            'external_channel_allowed' => $externalAllowed,
            'ai_enabled' => $externalAllowed
                && (bool) config('autopartes.meli.ai_enabled', false)
                && ! (bool) config('autopartes.meli.ai_kill_switch', false),
            'ai_kill_switch' => (bool) config('autopartes.meli.ai_kill_switch', false),
            'ai_provider' => (string) config('autopartes.meli.ai_provider', 'groq'),
            'ai_groq_model' => (string) config('autopartes.meli.ai_groq_model', 'openai/gpt-oss-120b'),
            'ai_allowed_groq_models' => (array) config('autopartes.meli.ai_allowed_groq_models', ['openai/gpt-oss-120b', 'openai/gpt-oss-20b']),
            'ai_budget_policy_usd' => 0.00,
            'ai_batch_size' => (int) config('autopartes.meli.ai_batch_size', 5),
            'chatgpt_bridge_enabled' => $localEnabled && (bool) config('autopartes.meli.chatgpt_bridge_enabled', false),
            'categories_enabled' => $externalAllowed && (bool) config('autopartes.meli.categories_enabled', false),
            'media_manager_enabled' => $localEnabled && (bool) config('autopartes.meli.media_manager_enabled', false),
            'media_external_fetch_enabled' => $externalAllowed && (bool) config('autopartes.meli.media_external_fetch_enabled', false),
            'media_upload_enabled' => $externalAllowed && (bool) config('autopartes.meli.media_upload_enabled', false),
            'media_target_size' => (int) config('autopartes.meli.media_target_size', 1200),
            'media_min_dimension' => (int) config('autopartes.meli.media_min_dimension', 500),
            'media_enabled' => (bool) config('autopartes.meli.media_enabled', false),
            'publish_preview_enabled' => $localEnabled && (bool) config('autopartes.meli.publish_preview_enabled', false),
            'publish_validate_enabled' => $externalAllowed && (bool) config('autopartes.meli.publish_validate_enabled', false),
            'meli_writes_enabled' => $externalAllowed && (bool) config('autopartes.meli.meli_writes_enabled', false),
            'publish_enabled' => $externalAllowed && (bool) config('autopartes.meli.meli_writes_enabled', false) && (bool) config('autopartes.meli.publish_enabled', false),
            'bulk_publish_enabled' => $externalAllowed && (bool) config('autopartes.meli.meli_writes_enabled', false) && (bool) config('autopartes.meli.bulk_publish_enabled', false),
            'stock_sync_enabled' => $externalAllowed && (bool) config('autopartes.meli.meli_writes_enabled', false) && (bool) config('autopartes.meli.stock_sync_enabled', false),
            'active_quota_reduction_enabled' => $externalAllowed && (bool) config('autopartes.meli.meli_writes_enabled', false) && (bool) config('autopartes.meli.active_quota_reduction_enabled', false),
            'orders_processing_enabled' => $externalAllowed && (bool) config('autopartes.meli.orders_processing_enabled', false),
        ];
    }

    /**
     * List Mercado Libre accounts accessible to the current user (never exposes tokens).
     *
     * @return list<array{id: int, nickname: string, meli_user_id: string, official_store_id: ?int, is_default: bool}>
     */
    public function listAccessibleAccounts(User $actor): array
    {
        $ids = $this->accountAccess->accessibleAccountIds($actor);
        if ($ids->isEmpty()) {
            return [];
        }

        return MeliAccount::query()
            ->whereIn('id', $ids->all())
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get(['id', 'nickname', 'meli_user_id', 'official_store_id', 'is_default'])
            ->map(static fn (MeliAccount $account): array => [
                'id' => (int) $account->id,
                'nickname' => (string) ($account->nickname ?: 'Cuenta #'.$account->id),
                'meli_user_id' => (string) $account->meli_user_id,
                'official_store_id' => $account->official_store_id !== null ? (int) $account->official_store_id : null,
                'is_default' => (bool) $account->is_default,
            ])
            ->values()
            ->all();
    }

    public function resolveAccountScope(User $actor, ?int $requestedAccountId): ?int
    {
        if ($requestedAccountId === null || $requestedAccountId <= 0) {
            return null;
        }

        if (! $this->accountAccess->hasAccess($actor, $requestedAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        return $requestedAccountId;
    }

    /**
     * @param  array{q?: ?string, stock_scope?: ?string, status_filter?: ?string, meli_account_id?: ?int, per_page?: ?int}  $filters
     * @return array{
     *     products: \Illuminate\Pagination\LengthAwarePaginator,
     *     summary: array<string, int>,
     *     usage: array<string, mixed>,
     *     filters: array<string, mixed>,
     *     accounts: list<array<string, mixed>>,
     *     selected_account_id: ?int,
     *     flags: array<string, mixed>
     * }
     */
    public function paginatePanel(AutomotiveBranch $branch, User $actor, array $filters): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $stockScope = ($filters['stock_scope'] ?? self::STOCK_SCOPE_AVAILABLE) === self::STOCK_SCOPE_ALL
            ? self::STOCK_SCOPE_ALL
            : self::STOCK_SCOPE_AVAILABLE;

        $statusFilter = (string) ($filters['status_filter'] ?? 'all');
        if (! in_array($statusFilter, self::STATUS_FILTERS, true)) {
            $statusFilter = 'all';
        }

        $search = trim((string) ($filters['q'] ?? ''));
        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 25)));

        $requestedAccountId = isset($filters['meli_account_id']) && $filters['meli_account_id'] !== ''
            ? (int) $filters['meli_account_id']
            : null;
        $selectedAccountId = $this->resolveAccountScope($actor, $requestedAccountId);
        $accountScope = $selectedAccountId ?? 0;

        $baseQuery = $this->buildJoinedBaseQuery($branch, $accountScope);
        if ($search !== '') {
            $this->applySearchFilter($baseQuery, $search);
        }

        $summary = $this->computeSummaryCounts(clone $baseQuery, $stockScope);

        $listQuery = clone $baseQuery;
        if ($stockScope === self::STOCK_SCOPE_AVAILABLE) {
            $listQuery->whereRaw('(COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0');
        }
        $this->applyStatusFilter($listQuery, $statusFilter);

        $paginator = $listQuery
            ->select([
                'automotive_parts.*',
                DB::raw('COALESCE(st.physical_stock, 0) as joined_physical_stock'),
                DB::raw('COALESCE(st.reserved_stock, 0) as joined_reserved_stock'),
                'bs.sale_price_mxn as branch_sale_price_mxn',
                'bs.price_status as branch_price_status',
                'bs.is_sellable as branch_is_sellable',
                'bs.sale_blocked as branch_sale_blocked',
                'd.id as draft_id',
                'd.commercial_title as draft_commercial_title',
                'd.commercial_brand as draft_commercial_brand',
                'd.documental_vendor as draft_documental_vendor',
                'd.candidate_manufacturer as draft_candidate_manufacturer',
                'd.candidate_brand as draft_candidate_brand',
                'd.verified_brand as draft_verified_brand',
                'd.verified_manufacturer as draft_verified_manufacturer',
                'd.commercial_mpn as draft_commercial_mpn',
                'd.commercial_description as draft_commercial_description',
                'd.universal_code as draft_universal_code',
                'd.gtin_type as draft_gtin_type',
                'd.gtin_verified as draft_gtin_verified',
                'd.meli_category_id as draft_meli_category_id',
                'd.meli_category_name as draft_meli_category_name',
                'd.meli_category_path as draft_meli_category_path',
                'd.primary_image_url as draft_primary_image_url',
                'd.media_count as draft_media_count',
                'd.media_status as draft_media_status',
                'd.commercial_status as draft_commercial_status',
                'd.ai_status as draft_ai_status',
                'd.approval_status as draft_approval_status',
                'd.approved_by as draft_approved_by',
                'd.ai_needs_human_review as draft_ai_needs_human_review',
                'd.publish_status as draft_publish_status',
                'd.mlm_id as draft_mlm_id',
                'd.ml_permalink as draft_ml_permalink',
                'd.last_error as draft_last_error',
                'd.last_error_at as draft_last_error_at',
                'd.draft_version as draft_version',
            ])
            ->with(['sourceRow:id,row_number'])
            ->orderByDesc(DB::raw('(COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0))'))
            ->orderBy('automotive_parts.id')
            ->paginate($perPage)
            ->withQueryString();

        $partIds = $paginator->getCollection()
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $stockByPart = $this->stockService->stockSummaryForPartIds($branch, $partIds);
        $pendingProposalsByPart = $partIds !== []
            ? AutomotiveAiProposal::query()
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', $accountScope)
                ->whereIn('automotive_part_id', $partIds)
                ->whereIn('status', [AutomotiveAiProposal::STATUS_PENDING_REVIEW, AutomotiveAiProposal::STATUS_STALE])
                ->selectRaw('automotive_part_id, COUNT(*) as total')
                ->groupBy('automotive_part_id')
                ->pluck('total', 'automotive_part_id')
                ->all()
            : [];

        $pilotCodes = array_map(
            static fn ($code): string => mb_strtoupper(trim((string) $code)),
            (array) config('autopartes.meli.pilot_codes', ['PH5536', 'PH5526', 'R-836'])
        );

        $paginator->getCollection()->transform(function (AutomotivePart $part) use ($branch, $stockByPart, $pendingProposalsByPart, $pilotCodes, $selectedAccountId): array {
            $partId = (int) $part->getKey();
            $stock = $stockByPart[$partId] ?? ['physical' => 0, 'reserved' => 0, 'available' => 0];

            $rawPrice = $part->getAttribute('branch_sale_price_mxn');
            $salePriceMxn = ($rawPrice !== null && (float) $rawPrice > 0)
                ? number_format((float) $rawPrice, 2, '.', '')
                : null;
            $priceStatus = $salePriceMxn === null
                ? AutomotivePartBranchSetting::PRICE_STATUS_UNPRICED
                : (string) ($part->getAttribute('branch_price_status') ?? AutomotivePartBranchSetting::PRICE_STATUS_APPROVED);

            // P1-02: Nunca usar vendor_name como evidencia automática de marca verificada.
            $verifiedBrand = $part->getAttribute('draft_verified_brand');
            $commercialBrand = $part->getAttribute('draft_commercial_brand');
            $candidateBrand = $part->getAttribute('draft_candidate_brand');
            $documentalVendor = $part->getAttribute('draft_documental_vendor') ?: $part->vendor_name;

            $mpn = $part->getAttribute('draft_commercial_mpn') ?: $part->manufacturer_part_number;
            $commercialStatus = (string) ($part->getAttribute('draft_commercial_status') ?: AutomotiveMeliDraft::COMMERCIAL_DRAFT);
            $aiStatus = (string) ($part->getAttribute('draft_ai_status') ?: AutomotiveMeliDraft::AI_PENDING);
            $approvalStatus = (string) ($part->getAttribute('draft_approval_status') ?: AutomotiveMeliDraft::APPROVAL_UNPREPARED);
            $mediaStatus = (string) ($part->getAttribute('draft_media_status') ?: AutomotiveMeliDraft::MEDIA_PENDING);
            $mediaCount = (int) ($part->getAttribute('draft_media_count') ?? 0);
            $publishStatus = (string) ($part->getAttribute('draft_publish_status') ?: AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED);

            $editParams = ['branch' => $branch->code, 'part' => $partId];
            if ($selectedAccountId !== null) {
                $editParams['meli_account_id'] = $selectedAccountId;
            }

            $normalizedItem = mb_strtoupper(trim((string) ($part->item_number ?? '')));
            $normalizedCode = mb_strtoupper(trim((string) ($part->code ?? '')));
            $isPilot = in_array($normalizedItem, $pilotCodes, true) || in_array($normalizedCode, $pilotCodes, true);

            return [
                'id' => $partId,
                'source_row_id' => $part->source_row_id !== null ? (int) $part->source_row_id : null,
                'source_row_number' => $part->sourceRow?->row_number,
                'code' => (string) $part->code,
                'item_number' => $part->item_number,
                'mpn' => $mpn,
                'brand' => $verifiedBrand ?: $commercialBrand,
                'verified_brand' => $verifiedBrand,
                'candidate_brand' => $candidateBrand,
                'documental_vendor' => $documentalVendor,
                'candidate_manufacturer' => $part->getAttribute('draft_candidate_manufacturer'),
                'original_description' => $part->description,
                'commercial_title' => $part->getAttribute('draft_commercial_title'),
                'meli_category_id' => $part->getAttribute('draft_meli_category_id'),
                'meli_category_name' => $part->getAttribute('draft_meli_category_name'),
                'physical_stock' => $stock['physical'],
                'reserved_stock' => $stock['reserved'],
                'available_stock' => $stock['available'],
                'sale_price_mxn' => $salePriceMxn,
                'price_status' => $priceStatus,
                'is_sellable' => (bool) ($part->getAttribute('branch_is_sellable') ?? false),
                'sale_blocked' => (bool) ($part->getAttribute('branch_sale_blocked') ?? false),
                'commercial_status' => $commercialStatus,
                'ai_status' => $aiStatus,
                'approval_status' => $approvalStatus,
                'pending_proposals_count' => (int) ($pendingProposalsByPart[$partId] ?? 0),
                'media_status' => $mediaStatus,
                'media_count' => $mediaCount,
                'primary_image_url' => $part->getAttribute('draft_primary_image_url'),
                'publish_status' => $publishStatus,
                'mlm_id' => $part->getAttribute('draft_mlm_id'),
                'ml_permalink' => $part->getAttribute('draft_ml_permalink'),
                'last_error' => $part->getAttribute('draft_last_error'),
                'is_pilot' => $isPilot,
                'draft_version' => (int) ($part->getAttribute('draft_version') ?? 1),
                'edit_url' => route('autopartes.meli.edit', $editParams, false),
            ];
        });

        return [
            'products' => $paginator,
            'summary' => $summary,
            'usage' => $this->getAiUsageMetrics($branch),
            'filters' => [
                'q' => $search,
                'stock_scope' => $stockScope,
                'status_filter' => $statusFilter,
                'meli_account_id' => $selectedAccountId,
                'per_page' => $perPage,
            ],
            'accounts' => $this->listAccessibleAccounts($actor),
            'selected_account_id' => $selectedAccountId,
            'flags' => $this->featureFlags(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getEditPayload(AutomotiveBranch $branch, AutomotivePart $part, ?int $meliAccountId, User $actor): array
    {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $selectedAccountId = $this->resolveAccountScope($actor, $meliAccountId);
        $accountScope = $selectedAccountId ?? 0;

        $part->loadMissing(['sourceRow.sheet.file']);

        $stockMap = $this->stockService->stockSummaryForPartIds($branch, [(int) $part->getKey()]);
        $stock = $stockMap[(int) $part->getKey()] ?? ['physical' => 0, 'reserved' => 0, 'available' => 0];

        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->first();

        $evaluation = $this->commercialValidator->evaluate($branch, $part, $draft, $selectedAccountId, $actor, null, $stock);
        $sellability = $evaluation['sellability'];

        $proposals = AutomotiveAiProposal::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(static fn (AutomotiveAiProposal $p): array => [
                'id' => (int) $p->id,
                'source_type' => (string) $p->source_type,
                'batch_token' => $p->batch_token,
                'contract_version' => (string) $p->contract_version,
                'base_draft_version' => (int) $p->base_draft_version,
                'status' => (string) $p->status,
                'diff' => $p->diff_json ?? [],
                'warnings' => $p->warnings_json ?? [],
                'applied_fields' => $p->applied_fields_json ?? [],
                'created_at' => $p->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $mediaCandidates = AutomotiveMeliMediaCandidate::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(30)
            ->get()
            ->map(static fn (AutomotiveMeliMediaCandidate $c): array => [
                'id' => (int) $c->id,
                'source_type' => (string) $c->source_type,
                'source_label' => $c->source_label,
                'source_url' => $c->source_url,
                'picture_id' => $c->picture_id,
                'secure_url' => $c->secure_url,
                'sha256' => $c->sha256,
                'width' => $c->width,
                'height' => $c->height,
                'size_bytes' => $c->size_bytes,
                'mime_type' => $c->mime_type,
                'shot_type' => (string) ($c->shot_type ?? 'product'),
                'identity_note' => $c->identity_note,
                'authorization_status' => (string) ($c->authorization_status ?? 'pending'),
                'rights_evidence' => $c->rights_evidence,
                'review_status' => (string) $c->review_status,
                'approval_status' => (string) ($c->approval_status ?? 'pending_review'),
                'sort_order' => (int) ($c->sort_order ?? 0),
                'is_primary' => (bool) $c->is_primary,
                'uploaded_at' => $c->uploaded_at?->toIso8601String(),
                'last_error' => $c->last_error,
            ])
            ->values()
            ->all();

        return [
            'part' => [
                'id' => (int) $part->id,
                'code' => (string) $part->code,
                'item_number' => $part->item_number,
                'manufacturer_part_number' => $part->manufacturer_part_number,
                'vendor_name' => $part->vendor_name,
                'category' => $part->category,
                'subcategory' => $part->subcategory,
                'description' => $part->description,
                'applicable_models' => $part->applicable_models,
                'verified_barcode' => $part->verified_barcode,
                'identity_status' => (string) $part->identity_status,
                'source_row_id' => $part->source_row_id !== null ? (int) $part->source_row_id : null,
                'source_row_number' => $part->sourceRow?->row_number,
                'source_file_name' => $part->sourceRow?->sheet?->file?->original_name,
            ],
            'stock' => $stock,
            'pricing' => [
                'sale_price_mxn' => $sellability['sale_price_mxn'],
                'price_status' => $sellability['price_status'],
                'is_sellable' => $sellability['is_sellable'],
                'sale_blocked' => $sellability['sale_blocked'],
                'sale_block_reason' => $sellability['sale_block_reason'],
                'reasons' => $sellability['reasons'],
            ],
            'validation' => [
                'approval_status' => $evaluation['approval_status'],
                'is_prepared' => $evaluation['is_prepared'],
                'is_approved' => $evaluation['is_approved'],
                'is_publishable' => $evaluation['is_publishable'],
                'blocking_reasons' => $evaluation['blocking_reasons'],
                'gtin' => $evaluation['gtin'],
            ],
            'draft' => [
                'id' => $draft?->id,
                'meli_account_id' => $selectedAccountId,
                'commercial_title' => $draft?->commercial_title ?? '',
                // P1-02: nunca precargar vendor_name como marca comercial/verificada automáticamente.
                'commercial_brand' => $draft?->commercial_brand ?? '',
                'documental_vendor' => $draft?->documental_vendor ?? ($part->vendor_name ?? ''),
                'candidate_manufacturer' => $draft?->candidate_manufacturer ?? '',
                'candidate_brand' => $draft?->candidate_brand ?? '',
                'verified_brand' => $draft?->verified_brand ?? '',
                'verified_manufacturer' => $draft?->verified_manufacturer ?? '',
                'commercial_mpn' => $draft?->commercial_mpn ?? ($part->manufacturer_part_number ?? ''),
                'commercial_description' => $draft?->commercial_description ?? '',
                // P1-03: nunca copiar verified_barcode automáticamente como universal_code (GTIN).
                'universal_code' => $draft?->universal_code ?? '',
                'gtin_type' => $draft?->gtin_type ?? GtinValidator::TYPE_NONE,
                'gtin_verified' => (bool) ($draft?->gtin_verified ?? false),
                'meli_category_id' => $draft?->meli_category_id ?? '',
                'meli_category_name' => $draft?->meli_category_name ?? '',
                'meli_category_path' => $draft?->meli_category_path ?? '',
                'candidate_categories' => $draft?->candidate_categories_json ?? [],
                'attributes' => $draft?->attributes_json ?? [],
                'missing_attributes' => $draft?->missing_attributes_json ?? [],
                'compatibilities' => $draft?->compatibilities_json ?? [],
                'ai_contradictions' => $draft?->ai_contradictions_json ?? [],
                'ai_missing_info' => $draft?->ai_missing_info_json ?? [],
                'ai_sources' => $draft?->ai_sources_json ?? [],
                'ai_photo_queries' => $draft?->ai_photo_queries_json ?? [],
                'ai_needs_human_review' => (bool) ($draft?->ai_needs_human_review ?? true),
                'commercial_status' => $draft?->commercial_status ?? AutomotiveMeliDraft::COMMERCIAL_DRAFT,
                'ai_status' => $draft?->ai_status ?? AutomotiveMeliDraft::AI_PENDING,
                'approval_status' => $draft?->approval_status ?? $evaluation['approval_status'],
                'approved_at' => $draft?->approved_at?->toIso8601String(),
                'approved_fields' => $draft?->approved_fields_json ?? [],
                'media_status' => $draft?->media_status ?? AutomotiveMeliDraft::MEDIA_PENDING,
                'media_count' => (int) ($draft?->media_count ?? 0),
                'primary_image_url' => $draft?->primary_image_url,
                'publish_status' => $draft?->publish_status ?? AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
                'mlm_id' => $draft?->mlm_id,
                'ml_permalink' => $draft?->ml_permalink,
                'last_error' => $draft?->last_error,
                'draft_version' => (int) ($draft?->draft_version ?? 1),
                'updated_at' => $draft?->updated_at?->toIso8601String(),
            ],
            'proposals' => $proposals,
            'media_candidates' => $mediaCandidates,
            'usage' => $this->getAiUsageMetrics($branch),
            'source_headers' => AutomotiveSourceSchema::HEADERS,
            'source_cells' => $part->sourceRow?->cells ?? [],
            'accounts' => $this->listAccessibleAccounts($actor),
            'selected_account_id' => $selectedAccountId,
            'flags' => $this->featureFlags(),
        ];
    }

    /**
     * Save commercial draft exclusively in automotive_meli_drafts without mutating
     * automotive_catalog_rows.cells or automotive_parts.
     *
     * @param  array<string, mixed>  $validated
     */
    public function saveDraft(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?int $meliAccountId,
        array $validated,
        User $actor,
    ): AutomotiveMeliDraft {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        // P1-01: Bloquear intento de asignar commercial_status='ready' directamente desde HTTP.
        $manualStatus = $this->commercialValidator->assertManualStatusAllowed(
            (string) ($validated['commercial_status'] ?? AutomotiveMeliDraft::COMMERCIAL_DRAFT)
        );

        $selectedAccountId = $this->resolveAccountScope($actor, $meliAccountId);
        $accountScope = $selectedAccountId ?? 0;

        // P1-03: Inspección estricta de código universal (GTIN) antes de guardar.
        $universalCode = $this->nullableTrim($validated['universal_code'] ?? null);
        $mpnValue = $this->nullableTrim($validated['commercial_mpn'] ?? null) ?: $part->manufacturer_part_number;
        $gtinCheck = GtinValidator::inspect($universalCode, $part->code, $mpnValue);

        if ($universalCode !== null && ! $gtinCheck['is_valid_gtin']) {
            throw ValidationException::withMessages([
                'universal_code' => $gtinCheck['error'] ?? 'Código universal GTIN inválido.',
            ]);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $selectedAccountId, $accountScope, $validated, $actor, $manualStatus, $universalCode, $gtinCheck): AutomotiveMeliDraft {
            $draft = AutomotiveMeliDraft::query()->firstOrNew([
                'automotive_part_id' => $part->getKey(),
                'branch_id' => $branch->getKey(),
                'meli_account_scope' => $accountScope,
            ]);

            $draft->meli_account_id = $selectedAccountId;
            $draft->documental_vendor = $part->vendor_name;
            $draft->commercial_title = $this->nullableTrim($validated['commercial_title'] ?? null);
            $draft->commercial_brand = $this->nullableTrim($validated['commercial_brand'] ?? null);
            if (array_key_exists('candidate_manufacturer', $validated)) {
                $draft->candidate_manufacturer = $this->nullableTrim($validated['candidate_manufacturer']);
            }
            if (array_key_exists('candidate_brand', $validated)) {
                $draft->candidate_brand = $this->nullableTrim($validated['candidate_brand']);
            }
            if (array_key_exists('verified_brand', $validated)) {
                $draft->verified_brand = $this->nullableTrim($validated['verified_brand']);
            }
            if (array_key_exists('verified_manufacturer', $validated)) {
                $draft->verified_manufacturer = $this->nullableTrim($validated['verified_manufacturer']);
            }
            $draft->commercial_mpn = $this->nullableTrim($validated['commercial_mpn'] ?? null);
            $draft->commercial_description = $this->nullableTrim($validated['commercial_description'] ?? null);
            $draft->universal_code = $universalCode;
            $draft->gtin_type = $gtinCheck['type'];
            // P1-03: Un GTIN solo se marca como verificado si pasó dígito de control GS1 y el usuario lo confirma explícitamente.
            $draft->gtin_verified = $universalCode !== null
                && $gtinCheck['is_valid_gtin']
                && (bool) ($validated['gtin_verified'] ?? false);

            $draft->meli_category_id = $this->nullableTrim($validated['meli_category_id'] ?? null);
            $draft->meli_category_name = $this->nullableTrim($validated['meli_category_name'] ?? null);
            $draft->meli_category_path = $this->nullableTrim($validated['meli_category_path'] ?? null);
            $draft->commercial_status = $manualStatus;

            if (! $draft->exists) {
                $draft->media_status = AutomotiveMeliDraft::MEDIA_PENDING;
                $draft->media_count = 0;
                $draft->publish_status = AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED;
                $draft->ai_status = AutomotiveMeliDraft::AI_PENDING;
                $draft->draft_version = 1;
            } else {
                $draft->draft_version = ((int) $draft->draft_version) + 1;
            }

            // Cualquier edición manual invalida aprobación previa hasta nueva validación explícita.
            $draft->approved_by = null;
            $draft->approved_at = null;
            $draft->ai_needs_human_review = true;

            $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $selectedAccountId, $actor);
            $draft->approval_status = $eval['approval_status'];
            $draft->updated_by = (int) $actor->getKey();
            $draft->save();

            return $draft->fresh();
        });
    }

    /**
     * P1-01 & P1-04: Aprobación comercial explícita (requiere automotive.meli.approve).
     * Evalúa todas las reglas centralizadas y solo marca 'ready'/'publishable' si se cumplen todas.
     *
     * @return array{draft: AutomotiveMeliDraft, validation: array<string, mixed>}
     */
    public function approveDraft(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?int $meliAccountId,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $selectedAccountId = $this->resolveAccountScope($actor, $meliAccountId);
        $accountScope = $selectedAccountId ?? 0;

        return AutopartesModel::transaction(function () use ($branch, $part, $selectedAccountId, $accountScope, $actor): array {
            $draft = AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', $accountScope)
                ->first();

            if (! $draft) {
                throw ValidationException::withMessages([
                    'draft' => 'Debe guardar información comercial antes de aprobar la ficha.',
                ]);
            }

            $preEval = $this->commercialValidator->evaluate($branch, $part, $draft, $selectedAccountId, $actor);
            if (! $preEval['is_prepared']) {
                throw ValidationException::withMessages([
                    'approval' => 'La ficha aún no está preparada para aprobación: '.implode(' ', $preEval['blocking_reasons']),
                ]);
            }

            if (is_array($draft->ai_contradictions_json) && count($draft->ai_contradictions_json) > 0) {
                throw ValidationException::withMessages([
                    'approval' => 'No se puede aprobar una ficha con contradicciones técnicas sin resolver.',
                ]);
            }

            $draft->approved_by = (int) $actor->getKey();
            $draft->approved_at = now();
            $draft->ai_needs_human_review = false;
            $draft->ai_status = AutomotiveMeliDraft::AI_APPROVED;

            $postEval = $this->commercialValidator->evaluate($branch, $part, $draft, $selectedAccountId, $actor);
            $draft->approval_status = $postEval['approval_status'];
            $draft->commercial_status = $postEval['is_publishable']
                ? AutomotiveMeliDraft::COMMERCIAL_READY
                : AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW;
            $draft->draft_version = ((int) $draft->draft_version) + 1;
            $draft->updated_by = (int) $actor->getKey();
            $draft->save();

            return [
                'draft' => $draft->fresh(),
                'validation' => $postEval,
            ];
        });
    }

    /**
     * Métricas de consumo de IA del día actual para la sucursal (sin exponer datos sensibles).
     *
     * @return array<string, mixed>
     */
    public function getAiUsageMetrics(AutomotiveBranch $branch): array
    {
        $todayStart = now()->startOfDay();
        $minuteStart = now()->subMinute();
        $quotaScope = trim((string) config('autopartes.meli.ai_quota_scope_key', 'groq_default_free')) ?: 'groq_default_free';

        $counted = [
            AutomotiveAiRun::STATUS_RUNNING,
            AutomotiveAiRun::STATUS_COMPLETED,
            AutomotiveAiRun::STATUS_RATE_LIMITED,
            AutomotiveAiRun::STATUS_FAILED,
        ];

        $daily = AutomotiveAiRun::query()
            ->where('quota_scope', $quotaScope)
            ->where('created_at', '>=', $todayStart)
            ->where('cache_hit', false)
            ->whereIn('status', $counted)
            ->selectRaw('COALESCE(SUM(CASE WHEN http_attempts > 0 THEN http_attempts ELSE 1 END), 0) as requests, COALESCE(SUM(CASE WHEN total_tokens > 0 THEN total_tokens ELSE reserved_tokens END), 0) as tokens')
            ->first();

        $minute = AutomotiveAiRun::query()
            ->where('quota_scope', $quotaScope)
            ->where('created_at', '>=', $minuteStart)
            ->where('cache_hit', false)
            ->whereIn('status', $counted)
            ->selectRaw('COALESCE(SUM(CASE WHEN http_attempts > 0 THEN http_attempts ELSE 1 END), 0) as requests, COALESCE(SUM(CASE WHEN total_tokens > 0 THEN total_tokens ELSE reserved_tokens END), 0) as tokens')
            ->first();

        return [
            'quota_scope' => $quotaScope,
            'daily_requests' => (int) ($daily->requests ?? 0),
            'daily_request_limit' => (int) config('autopartes.meli.ai_daily_request_limit', 100),
            'minute_requests' => (int) ($minute->requests ?? 0),
            'minute_request_limit' => (int) config('autopartes.meli.ai_per_minute_request_limit', 10),
            'daily_tokens' => (int) ($daily->tokens ?? 0),
            'daily_token_limit' => (int) config('autopartes.meli.ai_daily_token_limit', 100000),
            'minute_tokens' => (int) ($minute->tokens ?? 0),
            'minute_token_limit' => (int) config('autopartes.meli.ai_per_minute_token_limit', 8000),
            'budget_policy_usd' => 0.00,
            'budget_policy_note' => 'Política interna configurada en $0.00 USD (no representa saldo verificado de cuenta externa).',
        ];
    }

    private function buildJoinedBaseQuery(AutomotiveBranch $branch, int $accountScope): Builder
    {
        $stockSub = AutomotiveInventoryBalance::query()
            ->selectRaw('automotive_part_id, COALESCE(SUM(physical_quantity), 0) as physical_stock, COALESCE(SUM(reserved_quantity), 0) as reserved_stock')
            ->where('branch_id', $branch->getKey())
            ->groupBy('automotive_part_id');

        $settingsSub = AutomotivePartBranchSetting::query()
            ->select(['automotive_part_id', 'sale_price_mxn', 'price_status', 'is_sellable', 'sale_blocked'])
            ->where('branch_id', $branch->getKey());

        $draftsSub = AutomotiveMeliDraft::query()
            ->select([
                'id',
                'automotive_part_id',
                'commercial_title',
                'commercial_brand',
                'documental_vendor',
                'candidate_manufacturer',
                'candidate_brand',
                'verified_brand',
                'verified_manufacturer',
                'commercial_mpn',
                'commercial_description',
                'universal_code',
                'gtin_type',
                'gtin_verified',
                'meli_category_id',
                'meli_category_name',
                'meli_category_path',
                'category_validated_at',
                'attributes_consulted_at',
                'primary_image_url',
                'media_count',
                'media_status',
                'commercial_status',
                'ai_status',
                'approval_status',
                'approved_by',
                'approved_at',
                'ai_needs_human_review',
                'publish_status',
                'mlm_id',
                'ml_permalink',
                'last_error',
                'last_error_at',
                'draft_version',
            ])
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope);

        return AutomotivePart::query()
            ->leftJoinSub($stockSub, 'st', static function ($join): void {
                $join->on('st.automotive_part_id', '=', 'automotive_parts.id');
            })
            ->leftJoinSub($settingsSub, 'bs', static function ($join): void {
                $join->on('bs.automotive_part_id', '=', 'automotive_parts.id');
            })
            ->leftJoinSub($draftsSub, 'd', static function ($join): void {
                $join->on('d.automotive_part_id', '=', 'automotive_parts.id');
            });
    }

    private function applySearchFilter(Builder $query, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $query->where(static function (Builder $sub) use ($like): void {
            $sub->where('automotive_parts.code', 'like', $like)
                ->orWhere('automotive_parts.item_number', 'like', $like)
                ->orWhere('automotive_parts.manufacturer_part_number', 'like', $like)
                ->orWhere('automotive_parts.vendor_name', 'like', $like)
                ->orWhere('automotive_parts.description', 'like', $like)
                ->orWhere('automotive_parts.category', 'like', $like)
                ->orWhere('d.commercial_title', 'like', $like)
                ->orWhere('d.commercial_brand', 'like', $like)
                ->orWhere('d.verified_brand', 'like', $like)
                ->orWhere('d.candidate_brand', 'like', $like)
                ->orWhere('d.commercial_mpn', 'like', $like)
                ->orWhere('d.meli_category_id', 'like', $like)
                ->orWhere('d.meli_category_name', 'like', $like)
                ->orWhere('d.mlm_id', 'like', $like);
        });
    }

    /**
     * P1-04: Condición SQL unificada de elegibilidad real de publicación.
     */
    private function readyConditionSql(): string
    {
        return "(d.meli_category_id IS NOT NULL AND d.meli_category_id <> '' "
            .'AND d.category_validated_at IS NOT NULL '
            .'AND d.attributes_consulted_at IS NOT NULL '
            ."AND d.verified_brand IS NOT NULL AND d.verified_brand <> '' "
            ."AND bs.sale_price_mxn IS NOT NULL AND bs.sale_price_mxn > 0 AND bs.price_status = 'approved' "
            .'AND bs.is_sellable = 1 AND COALESCE(bs.sale_blocked, 0) = 0 '
            ."AND automotive_parts.identity_status = 'verified' AND COALESCE(automotive_parts.allow_receipt, 1) = 1 "
            ."AND COALESCE(d.media_count, 0) > 0 AND d.media_status = 'ready' "
            .'AND d.approved_by IS NOT NULL AND d.approved_at IS NOT NULL '
            .'AND COALESCE(d.ai_needs_human_review, 1) = 0 '
            ."AND d.approval_status = 'publishable' "
            ."AND COALESCE(d.publish_status, 'not_published') <> 'published' "
            .'AND (COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0)';
    }

    private function applyStatusFilter(Builder $query, string $statusFilter): void
    {
        match ($statusFilter) {
            'categorized' => $query->whereRaw("d.meli_category_id IS NOT NULL AND d.meli_category_id <> ''"),
            'pending_category' => $query->whereRaw("(d.meli_category_id IS NULL OR d.meli_category_id = '')"),
            'pending_media' => $query->whereRaw("(COALESCE(d.media_count, 0) <= 0 OR COALESCE(d.media_status, 'pending') <> 'ready')"),
            'pending_price' => $query->whereRaw("(bs.sale_price_mxn IS NULL OR bs.sale_price_mxn <= 0 OR bs.price_status <> 'approved')"),
            'published' => $query->where('d.publish_status', AutomotiveMeliDraft::PUBLISH_PUBLISHED),
            'error' => $query->whereRaw("(d.publish_status = 'error' OR d.ai_status IN ('error','quota_exhausted') OR (d.last_error IS NOT NULL AND d.last_error <> ''))"),
            'ready' => $query->whereRaw($this->readyConditionSql()),
            default => null,
        };
    }

    /**
     * Single aggregate query to compute all KPI counters without N+1.
     *
     * @return array<string, int>
     */
    private function computeSummaryCounts(Builder $baseQuery, string $stockScope): array
    {
        $catalogStats = (clone $baseQuery)
            ->selectRaw(
                'COUNT(*) as total_catalog, '
                .'SUM(CASE WHEN (COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0 THEN 1 ELSE 0 END) as with_available_stock'
            )
            ->first();

        $scopedQuery = clone $baseQuery;
        if ($stockScope === self::STOCK_SCOPE_AVAILABLE) {
            $scopedQuery->whereRaw('(COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0');
        }

        $readySql = $this->readyConditionSql();

        $scoped = $scopedQuery
            ->selectRaw(
                'COUNT(*) as scoped_total, '
                ."SUM(CASE WHEN d.meli_category_id IS NOT NULL AND d.meli_category_id <> '' THEN 1 ELSE 0 END) as categorized, "
                ."SUM(CASE WHEN d.meli_category_id IS NULL OR d.meli_category_id = '' THEN 1 ELSE 0 END) as pending_category, "
                ."SUM(CASE WHEN COALESCE(d.media_count, 0) <= 0 OR COALESCE(d.media_status, 'pending') <> 'ready' THEN 1 ELSE 0 END) as pending_media, "
                ."SUM(CASE WHEN bs.sale_price_mxn IS NULL OR bs.sale_price_mxn <= 0 OR bs.price_status <> 'approved' THEN 1 ELSE 0 END) as pending_price, "
                ."SUM(CASE WHEN d.publish_status = 'published' THEN 1 ELSE 0 END) as published, "
                ."SUM(CASE WHEN d.publish_status = 'error' OR d.ai_status IN ('error','quota_exhausted') OR (d.last_error IS NOT NULL AND d.last_error <> '') THEN 1 ELSE 0 END) as error_count, "
                ."SUM(CASE WHEN {$readySql} THEN 1 ELSE 0 END) as ready"
            )
            ->first();

        return [
            'total_catalog' => (int) ($catalogStats->total_catalog ?? 0),
            'with_available_stock' => (int) ($catalogStats->with_available_stock ?? 0),
            'scoped_total' => (int) ($scoped->scoped_total ?? 0),
            'categorized' => (int) ($scoped->categorized ?? 0),
            'pending_category' => (int) ($scoped->pending_category ?? 0),
            'pending_media' => (int) ($scoped->pending_media ?? 0),
            'pending_price' => (int) ($scoped->pending_price ?? 0),
            'ready' => (int) ($scoped->ready ?? 0),
            'published' => (int) ($scoped->published ?? 0),
            'error' => (int) ($scoped->error_count ?? 0),
        ];
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
