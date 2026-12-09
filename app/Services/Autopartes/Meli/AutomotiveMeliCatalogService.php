<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveMeliDraft;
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
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('autopartes.meli.enabled', false)
            && ! (bool) config('autopartes.block_external_channels', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function featureFlags(): array
    {
        return [
            'enabled' => $this->isEnabled(),
            'ai_enabled' => (bool) config('autopartes.meli.ai_enabled', false),
            'ai_provider' => (string) config('autopartes.meli.ai_provider', 'groq'),
            'ai_groq_model' => (string) config('autopartes.meli.ai_groq_model', 'openai/gpt-oss-120b'),
            'chatgpt_bridge_enabled' => (bool) config('autopartes.meli.chatgpt_bridge_enabled', false),
            'media_enabled' => (bool) config('autopartes.meli.media_enabled', false),
            'publish_enabled' => (bool) config('autopartes.meli.publish_enabled', false),
            'bulk_publish_enabled' => (bool) config('autopartes.meli.bulk_publish_enabled', false),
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
                'd.commercial_mpn as draft_commercial_mpn',
                'd.commercial_description as draft_commercial_description',
                'd.universal_code as draft_universal_code',
                'd.meli_category_id as draft_meli_category_id',
                'd.meli_category_name as draft_meli_category_name',
                'd.meli_category_path as draft_meli_category_path',
                'd.primary_image_url as draft_primary_image_url',
                'd.media_count as draft_media_count',
                'd.media_status as draft_media_status',
                'd.commercial_status as draft_commercial_status',
                'd.publish_status as draft_publish_status',
                'd.mlm_id as draft_mlm_id',
                'd.ml_permalink as draft_ml_permalink',
                'd.last_error as draft_last_error',
                'd.last_error_at as draft_last_error_at',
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
        $pilotCodes = array_map(
            static fn ($code): string => mb_strtoupper(trim((string) $code)),
            (array) config('autopartes.meli.pilot_codes', ['PH5536', 'PH5526', 'R-836'])
        );

        $paginator->getCollection()->transform(function (AutomotivePart $part) use ($branch, $stockByPart, $pilotCodes, $selectedAccountId): array {
            $partId = (int) $part->getKey();
            $stock = $stockByPart[$partId] ?? ['physical' => 0, 'reserved' => 0, 'available' => 0];

            $rawPrice = $part->getAttribute('branch_sale_price_mxn');
            $salePriceMxn = ($rawPrice !== null && (float) $rawPrice > 0)
                ? number_format((float) $rawPrice, 2, '.', '')
                : null;
            $priceStatus = $salePriceMxn === null
                ? AutomotivePartBranchSetting::PRICE_STATUS_UNPRICED
                : (string) ($part->getAttribute('branch_price_status') ?? AutomotivePartBranchSetting::PRICE_STATUS_APPROVED);

            $brand = $part->getAttribute('draft_commercial_brand') ?: $part->vendor_name;
            $mpn = $part->getAttribute('draft_commercial_mpn') ?: $part->manufacturer_part_number;
            $commercialStatus = (string) ($part->getAttribute('draft_commercial_status') ?: AutomotiveMeliDraft::COMMERCIAL_DRAFT);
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
                'brand' => $brand,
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
                'media_status' => $mediaStatus,
                'media_count' => $mediaCount,
                'primary_image_url' => $part->getAttribute('draft_primary_image_url'),
                'publish_status' => $publishStatus,
                'mlm_id' => $part->getAttribute('draft_mlm_id'),
                'ml_permalink' => $part->getAttribute('draft_ml_permalink'),
                'last_error' => $part->getAttribute('draft_last_error'),
                'is_pilot' => $isPilot,
                'edit_url' => route('autopartes.meli.edit', $editParams, false),
            ];
        });

        return [
            'products' => $paginator,
            'summary' => $summary,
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
        $sellability = $this->priceService->evaluateSellability($branch, $part, null, null, $stock);

        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->first();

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
            'draft' => [
                'id' => $draft?->id,
                'meli_account_id' => $selectedAccountId,
                'commercial_title' => $draft?->commercial_title ?? '',
                'commercial_brand' => $draft?->commercial_brand ?? ($part->vendor_name ?? ''),
                'commercial_mpn' => $draft?->commercial_mpn ?? ($part->manufacturer_part_number ?? ''),
                'commercial_description' => $draft?->commercial_description ?? '',
                'universal_code' => $draft?->universal_code ?? ($part->verified_barcode ?? ''),
                'meli_category_id' => $draft?->meli_category_id ?? '',
                'meli_category_name' => $draft?->meli_category_name ?? '',
                'meli_category_path' => $draft?->meli_category_path ?? '',
                'commercial_status' => $draft?->commercial_status ?? AutomotiveMeliDraft::COMMERCIAL_DRAFT,
                'media_status' => $draft?->media_status ?? AutomotiveMeliDraft::MEDIA_PENDING,
                'media_count' => (int) ($draft?->media_count ?? 0),
                'primary_image_url' => $draft?->primary_image_url,
                'publish_status' => $draft?->publish_status ?? AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
                'mlm_id' => $draft?->mlm_id,
                'ml_permalink' => $draft?->ml_permalink,
                'last_error' => $draft?->last_error,
                'updated_at' => $draft?->updated_at?->toIso8601String(),
            ],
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

        $selectedAccountId = $this->resolveAccountScope($actor, $meliAccountId);
        $accountScope = $selectedAccountId ?? 0;

        return AutopartesModel::transaction(function () use ($branch, $part, $selectedAccountId, $accountScope, $validated, $actor): AutomotiveMeliDraft {
            $draft = AutomotiveMeliDraft::query()->firstOrNew([
                'automotive_part_id' => $part->getKey(),
                'branch_id' => $branch->getKey(),
                'meli_account_scope' => $accountScope,
            ]);

            $draft->meli_account_id = $selectedAccountId;
            $draft->commercial_title = $this->nullableTrim($validated['commercial_title'] ?? null);
            $draft->commercial_brand = $this->nullableTrim($validated['commercial_brand'] ?? null);
            $draft->commercial_mpn = $this->nullableTrim($validated['commercial_mpn'] ?? null);
            $draft->commercial_description = $this->nullableTrim($validated['commercial_description'] ?? null);
            $draft->universal_code = $this->nullableTrim($validated['universal_code'] ?? null);
            $draft->meli_category_id = $this->nullableTrim($validated['meli_category_id'] ?? null);
            $draft->meli_category_name = $this->nullableTrim($validated['meli_category_name'] ?? null);
            $draft->meli_category_path = $this->nullableTrim($validated['meli_category_path'] ?? null);
            $draft->commercial_status = (string) ($validated['commercial_status'] ?? AutomotiveMeliDraft::COMMERCIAL_DRAFT);

            if (! $draft->exists) {
                $draft->media_status = AutomotiveMeliDraft::MEDIA_PENDING;
                $draft->media_count = 0;
                $draft->publish_status = AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED;
            }

            $draft->updated_by = (int) $actor->getKey();
            $draft->save();

            return $draft->fresh();
        });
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
                'commercial_mpn',
                'commercial_description',
                'universal_code',
                'meli_category_id',
                'meli_category_name',
                'meli_category_path',
                'primary_image_url',
                'media_count',
                'media_status',
                'commercial_status',
                'publish_status',
                'mlm_id',
                'ml_permalink',
                'last_error',
                'last_error_at',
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
                ->orWhere('d.commercial_mpn', 'like', $like)
                ->orWhere('d.meli_category_id', 'like', $like)
                ->orWhere('d.meli_category_name', 'like', $like)
                ->orWhere('d.mlm_id', 'like', $like);
        });
    }

    private function applyStatusFilter(Builder $query, string $statusFilter): void
    {
        match ($statusFilter) {
            'categorized' => $query->whereRaw("d.meli_category_id IS NOT NULL AND d.meli_category_id <> ''"),
            'pending_category' => $query->whereRaw("(d.meli_category_id IS NULL OR d.meli_category_id = '')"),
            'pending_media' => $query->whereRaw("(COALESCE(d.media_count, 0) <= 0 OR COALESCE(d.media_status, 'pending') <> 'ready')"),
            'pending_price' => $query->whereRaw("(bs.sale_price_mxn IS NULL OR bs.sale_price_mxn <= 0 OR bs.price_status <> 'approved')"),
            'published' => $query->where('d.publish_status', AutomotiveMeliDraft::PUBLISH_PUBLISHED),
            'error' => $query->whereRaw("(d.publish_status = 'error' OR (d.last_error IS NOT NULL AND d.last_error <> ''))"),
            'ready' => $query->whereRaw(
                "(d.meli_category_id IS NOT NULL AND d.meli_category_id <> '' "
                ."AND bs.sale_price_mxn IS NOT NULL AND bs.sale_price_mxn > 0 AND bs.price_status = 'approved' "
                ."AND COALESCE(d.media_count, 0) > 0 AND d.media_status = 'ready' "
                ."AND COALESCE(d.commercial_status, 'draft') = 'ready' "
                ."AND COALESCE(d.publish_status, 'not_published') <> 'published' "
                ."AND (COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0)"
            ),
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

        $scoped = $scopedQuery
            ->selectRaw(
                'COUNT(*) as scoped_total, '
                ."SUM(CASE WHEN d.meli_category_id IS NOT NULL AND d.meli_category_id <> '' THEN 1 ELSE 0 END) as categorized, "
                ."SUM(CASE WHEN d.meli_category_id IS NULL OR d.meli_category_id = '' THEN 1 ELSE 0 END) as pending_category, "
                ."SUM(CASE WHEN COALESCE(d.media_count, 0) <= 0 OR COALESCE(d.media_status, 'pending') <> 'ready' THEN 1 ELSE 0 END) as pending_media, "
                ."SUM(CASE WHEN bs.sale_price_mxn IS NULL OR bs.sale_price_mxn <= 0 OR bs.price_status <> 'approved' THEN 1 ELSE 0 END) as pending_price, "
                ."SUM(CASE WHEN d.publish_status = 'published' THEN 1 ELSE 0 END) as published, "
                ."SUM(CASE WHEN d.publish_status = 'error' OR (d.last_error IS NOT NULL AND d.last_error <> '') THEN 1 ELSE 0 END) as error_count, "
                ."SUM(CASE WHEN d.meli_category_id IS NOT NULL AND d.meli_category_id <> '' "
                ."AND bs.sale_price_mxn IS NOT NULL AND bs.sale_price_mxn > 0 AND bs.price_status = 'approved' "
                ."AND COALESCE(d.media_count, 0) > 0 AND d.media_status = 'ready' "
                ."AND COALESCE(d.commercial_status, 'draft') = 'ready' "
                ."AND COALESCE(d.publish_status, 'not_published') <> 'published' "
                ."AND (COALESCE(st.physical_stock, 0) - COALESCE(st.reserved_stock, 0)) > 0 THEN 1 ELSE 0 END) as ready"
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
