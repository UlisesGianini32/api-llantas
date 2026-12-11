<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * PASO 2.3: Gateway exclusivo de Autopartes para consultas de solo lectura a Mercado Libre México (MLM).
 *
 * Reutiliza MeliAccountApiClient y MeliAccountAccessService.
 * Prohibido realizar escrituras (POST/PUT/DELETE) hacia Mercado Libre en esta fase.
 */
class AutomotiveMeliCategoryGateway
{
    private const SITE_ID = 'MLM';

    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
    ) {}

    /**
     * Predice categorías candidatas reales en MLM y consulta detalle + atributos obligatorios + catálogo oficial.
     *
     * @return array{
     *     part_id: int,
     *     code: string,
     *     candidates: list<array<string, mixed>>,
     *     selected_category: ?array<string, mixed>,
     *     missing_attributes: list<array<string, mixed>>,
     *     catalog_products: list<array<string, mixed>>,
     *     title_warnings: list<string>
     * }
     */
    public function categorizePart(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        MeliAccount $account,
        User $actor,
        ?string $manualCategoryId = null,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ((bool) config('autopartes.block_external_channels', false)) {
            abort(403, 'Las consultas externas a Mercado Libre están bloqueadas por AUTOPARTES_BLOCK_EXTERNAL_CHANNELS.');
        }
        $this->assertAuthorizedAccount($actor, $account);

        $accountScope = (int) $account->getKey();
        $draft = AutomotiveMeliDraft::query()->firstOrCreate(
            [
                'automotive_part_id' => $part->getKey(),
                'branch_id' => $branch->getKey(),
                'meli_account_scope' => $accountScope,
            ],
            [
                'meli_account_id' => $accountScope,
                'documental_vendor' => $part->vendor_name,
                'commercial_mpn' => $part->manufacturer_part_number,
                'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_DRAFT,
                'ai_status' => AutomotiveMeliDraft::AI_PENDING,
                'approval_status' => AutomotiveMeliDraft::APPROVAL_UNPREPARED,
                'media_status' => AutomotiveMeliDraft::MEDIA_PENDING,
                'media_count' => 0,
                'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
                'draft_version' => 1,
            ]
        );

        $searchQuery = trim(implode(' ', array_filter([
            $draft->commercial_title ?: $part->description,
            $draft->commercial_mpn ?: $part->manufacturer_part_number,
        ])));

        $candidates = $this->predictCategories($account, $searchQuery);

        $targetCategoryId = $manualCategoryId !== null && trim($manualCategoryId) !== ''
            ? strtoupper(trim($manualCategoryId))
            : ($candidates[0]['category_id'] ?? null);

        $selectedDetail = null;
        $missingAttributes = [];
        $titleWarnings = [];
        $gtinRequired = false;

        if ($targetCategoryId !== null) {
            if (! preg_match('/^MLM\d+$/', $targetCategoryId)) {
                throw ValidationException::withMessages([
                    'meli_category_id' => "El ID de categoría [{$targetCategoryId}] no tiene un formato MLM válido.",
                ]);
            }

            $selectedDetail = $this->fetchCategoryDetail($account, $targetCategoryId);
            if ($selectedDetail === null) {
                throw ValidationException::withMessages([
                    'meli_category_id' => "La categoría [{$targetCategoryId}] no existe o no fue devuelta por Mercado Libre.",
                ]);
            }

            $requiredAttrs = $this->fetchRequiredAttributes($account, $targetCategoryId);
            $existingAttrs = is_array($draft->attributes_json) ? $draft->attributes_json : [];
            $existingIds = array_map(
                static fn ($a): string => is_array($a) ? (string) ($a['id'] ?? '') : '',
                $existingAttrs
            );

            foreach ($requiredAttrs as $attr) {
                if (strtoupper($attr['id']) === 'GTIN') {
                    $gtinRequired = true;
                }
                if (! in_array($attr['id'], $existingIds, true)) {
                    $missingAttributes[] = $attr;
                }
            }

            $maxTitleLen = (int) ($selectedDetail['max_title_length'] ?? 60);
            if (filled($draft->commercial_title) && mb_strlen((string) $draft->commercial_title) > $maxTitleLen) {
                $titleWarnings[] = "El título comercial supera el máximo permitido por la categoría ({$maxTitleLen} caracteres).";
            }
        }

        // Búsqueda de productos de catálogo oficial ML (solo lectura; registra candidatos de foto sin descargar)
        $catalogProducts = $this->searchCatalogProducts($account, $searchQuery);

        AutopartesModel::transaction(function () use ($branch, $part, $draft, $account, $actor, $candidates, $selectedDetail, $missingAttributes, $catalogProducts, $titleWarnings, $gtinRequired): void {
            $draft->candidate_categories_json = $candidates;

            if ($selectedDetail !== null) {
                $draft->meli_category_id = $selectedDetail['id'];
                $draft->meli_category_name = $selectedDetail['name'];
                $draft->meli_category_path = $selectedDetail['path'];
                $draft->category_validated_at = now();
                $draft->missing_attributes_json = $missingAttributes;
                $draft->attributes_consulted_at = now();
                $draft->gtin_required = $gtinRequired;
            }

            if ($titleWarnings !== []) {
                $existingContradictions = is_array($draft->ai_contradictions_json) ? $draft->ai_contradictions_json : [];
                $draft->ai_contradictions_json = array_values(array_unique(array_merge($existingContradictions, $titleWarnings)));
            }

            $draft->draft_version = ((int) $draft->draft_version) + 1;
            $draft->updated_by = (int) $actor->getKey();
            $eval = $this->commercialValidator->evaluate($branch, $part, $draft, (int) $account->getKey(), $actor);
            $draft->approval_status = $eval['approval_status'];
            $draft->save();

            // PASO 2.7: Registrar referencias de imágenes del catálogo ML sin descargar ni subir archivos
            foreach ($catalogProducts as $catProd) {
                $picUrl = $catProd['picture_url'] ?? null;
                if (! is_string($picUrl) || $picUrl === '') {
                    continue;
                }
                AutomotiveMeliMediaCandidate::query()->firstOrCreate(
                    [
                        'automotive_part_id' => $part->getKey(),
                        'branch_id' => $branch->getKey(),
                        'meli_account_scope' => (int) $account->getKey(),
                        'source_url' => $picUrl,
                    ],
                    [
                        'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MELI_CATALOG,
                        'source_label' => 'Catálogo ML: '.($catProd['id'] ?? 'sin-id'),
                        'identity_note' => 'Candidato de catálogo ML (requiere verificación de coincidencia exacta en Fase 3).',
                        'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
                        'created_by' => (int) $actor->getKey(),
                    ]
                );
            }
        });

        return [
            'part_id' => (int) $part->getKey(),
            'code' => (string) $part->code,
            'candidates' => $candidates,
            'selected_category' => $selectedDetail,
            'missing_attributes' => $missingAttributes,
            'catalog_products' => $catalogProducts,
            'title_warnings' => $titleWarnings,
        ];
    }

    /**
     * @param  list<int>  $partIds
     * @return list<array<string, mixed>>
     */
    public function categorizeBatch(
        AutomotiveBranch $branch,
        array $partIds,
        MeliAccount $account,
        User $actor,
    ): array {
        $batchLimit = max(1, min(5, (int) config('autopartes.meli.ai_batch_size', 5)));
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $partIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            throw ValidationException::withMessages(['part_ids' => 'Seleccione al menos una autoparte para categorizar.']);
        }
        if (count($cleanIds) > $batchLimit) {
            throw ValidationException::withMessages(['part_ids' => "El lote máximo para categorización es de {$batchLimit} autopartes."]);
        }

        $parts = AutomotivePart::query()->whereIn('id', $cleanIds)->get()->keyBy('id');
        $results = [];
        foreach ($cleanIds as $partId) {
            $part = $parts->get($partId);
            if (! $part) {
                $results[] = ['part_id' => $partId, 'status' => 'not_found'];

                continue;
            }
            $results[] = $this->categorizePart($branch, $part, $account, $actor);
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function predictCategories(MeliAccount $account, string $query): array
    {
        if ($query === '') {
            return [];
        }

        try {
            $response = $this->apiClient->request(
                $account,
                'get',
                '/sites/'.self::SITE_ID.'/domain_discovery/search',
                ['q' => mb_substr($query, 0, 120), 'limit' => 6],
                true,
                [],
                2
            );
        } catch (\Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $items = $response->json();
        if (! is_array($items)) {
            return [];
        }

        $candidates = [];
        foreach ($items as $item) {
            if (! is_array($item) || empty($item['category_id'])) {
                continue;
            }
            $candidates[] = [
                'category_id' => (string) $item['category_id'],
                'category_name' => (string) ($item['category_name'] ?? ''),
                'domain_id' => (string) ($item['domain_id'] ?? ''),
                'domain_name' => (string) ($item['domain_name'] ?? ''),
            ];
        }

        return $candidates;
    }

    /**
     * @return ?array{id: string, name: string, path: string, max_title_length: int, catalog_domain: ?string}
     */
    private function fetchCategoryDetail(MeliAccount $account, string $categoryId): ?array
    {
        try {
            $response = $this->apiClient->request(
                $account,
                'get',
                '/categories/'.urlencode($categoryId),
                [],
                true,
                [],
                2
            );
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json) || empty($json['id'])) {
            return null;
        }

        $pathNodes = is_array($json['path_from_root'] ?? null)
            ? array_values(array_filter(array_map(static fn ($n): ?string => is_array($n) ? (string) ($n['name'] ?? '') : null, $json['path_from_root'])))
            : [];

        $settings = is_array($json['settings'] ?? null) ? $json['settings'] : [];

        return [
            'id' => (string) $json['id'],
            'name' => (string) ($json['name'] ?? ''),
            'path' => implode(' > ', $pathNodes),
            'max_title_length' => max(40, (int) ($settings['max_title_length'] ?? 60)),
            'catalog_domain' => isset($settings['catalog_domain']) ? (string) $settings['catalog_domain'] : null,
        ];
    }

    /**
     * @return list<array{id: string, name: string, required: bool, value_type: string}>
     */
    private function fetchRequiredAttributes(MeliAccount $account, string $categoryId): array
    {
        try {
            $response = $this->apiClient->request(
                $account,
                'get',
                '/categories/'.urlencode($categoryId).'/attributes',
                [],
                true,
                [],
                2
            );
        } catch (\Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $attrs = $response->json();
        if (! is_array($attrs)) {
            return [];
        }

        $required = [];
        foreach ($attrs as $attr) {
            if (! is_array($attr) || empty($attr['id'])) {
                continue;
            }
            $tags = is_array($attr['tags'] ?? null) ? $attr['tags'] : [];
            $isRequired = ! empty($tags['required']) || ! empty($tags['catalog_required']);
            if (! $isRequired) {
                continue;
            }
            $required[] = [
                'id' => (string) $attr['id'],
                'name' => (string) ($attr['name'] ?? $attr['id']),
                'required' => true,
                'value_type' => (string) ($attr['value_type'] ?? 'string'),
            ];
        }

        return $required;
    }

    /**
     * @return list<array{id: string, name: string, picture_url: ?string}>
     */
    private function searchCatalogProducts(MeliAccount $account, string $query): array
    {
        if ($query === '') {
            return [];
        }

        try {
            $response = $this->apiClient->request(
                $account,
                'get',
                '/products/search',
                [
                    'site_id' => self::SITE_ID,
                    'status' => 'active',
                    'q' => mb_substr($query, 0, 100),
                    'limit' => 5,
                ],
                true,
                [],
                2
            );
        } catch (\Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            return [];
        }

        $out = [];
        foreach ($results as $item) {
            if (! is_array($item) || empty($item['id'])) {
                continue;
            }
            $picUrl = null;
            if (is_array($item['pictures'] ?? null) && ! empty($item['pictures'][0]['url'])) {
                $picUrl = (string) $item['pictures'][0]['url'];
            }
            $out[] = [
                'id' => (string) $item['id'],
                'name' => (string) ($item['name'] ?? ''),
                'picture_url' => $picUrl,
            ];
        }

        return $out;
    }

    private function assertAuthorizedAccount(User $actor, MeliAccount $account): void
    {
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }
    }
}
