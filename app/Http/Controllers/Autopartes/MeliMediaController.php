<?php

namespace App\Http\Controllers\Autopartes;

use App\Http\Controllers\Controller;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\MeliAccount;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliCatalogService;
use App\Services\Autopartes\Meli\AutomotiveMeliMediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeliMediaController extends Controller
{
    public function __construct(
        private readonly BranchCatalogAccess $access,
        private readonly AutomotiveMeliCatalogService $meliCatalog,
        private readonly AutomotiveMeliMediaService $mediaService,
    ) {}

    public function searchBatch(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $validated = $request->validate([
            'part_ids' => 'required|array|min:1|max:5',
            'part_ids.*' => 'integer|min:1',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $accountId = isset($validated['meli_account_id'])
            ? $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id'])
            : null;
        $account = $accountId !== null ? MeliAccount::query()->findOrFail($accountId) : null;

        $parts = AutomotivePart::query()->whereIn('id', $validated['part_ids'])->get()->keyBy('id');
        $results = [];
        foreach ($validated['part_ids'] as $partId) {
            $part = $parts->get((int) $partId);
            if (! $part) {
                $results[] = ['part_id' => (int) $partId, 'status' => 'not_found'];

                continue;
            }
            $results[] = $this->mediaService->searchCandidatesForPart($branch, $part, $account, $user);
        }

        return response()->json(['ok' => true, 'results' => $results]);
    }

    public function importManufacturerCsv(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $validated = $request->validate([
            'csv' => 'required|string|max:500000',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $accountId = isset($validated['meli_account_id'])
            ? $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id'])
            : null;

        $result = $this->mediaService->importManufacturerReferencesCsv($branch, $accountId, (string) $validated['csv'], $user);

        return response()->json(['ok' => true, 'result' => $result]);
    }

    /**
     * PASO 3.3: Búsqueda rápida de autoparte por código de barras / SKU / MPN para flujo de cámara móvil.
     * Solo lectura: nunca genera movimientos ni reservas de inventario.
     */
    public function lookupMobilePart(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        if (
            ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_VIEW)
            && ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_MANAGE)
        ) {
            $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_VIEW);
        }

        $validated = $request->validate([
            'code' => 'required|string|max:120',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $raw = trim((string) $validated['code']);
        $upper = mb_strtoupper($raw);

        $matches = AutomotivePart::query()
            ->where(static function ($q) use ($raw, $upper): void {
                $q->where('verified_barcode', $raw)
                    ->orWhereRaw('UPPER(TRIM(code)) = ?', [$upper])
                    ->orWhereRaw('UPPER(TRIM(manufacturer_part_number)) = ?', [$upper])
                    ->orWhereRaw('UPPER(TRIM(item_number)) = ?', [$upper]);
            })
            ->limit(5)
            ->get(['id', 'code', 'item_number', 'manufacturer_part_number', 'description', 'vendor_name']);

        return response()->json([
            'ok' => true,
            'ambiguous' => $matches->count() > 1,
            'matches' => $matches->map(fn (AutomotivePart $p): array => [
                'id' => (int) $p->id,
                'code' => (string) $p->code,
                'mpn' => $p->manufacturer_part_number,
                'description' => $p->description,
                'edit_url' => route('autopartes.meli.edit', array_filter([
                    'branch' => $branch->code,
                    'part' => $p->id,
                    'meli_account_id' => $validated['meli_account_id'] ?? null,
                ]), false),
            ])->values()->all(),
        ]);
    }

    public function registerUrl(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $validated = $request->validate([
            'url' => 'required|string|max:1000',
            'source_label' => 'nullable|string|max:160',
            'authorization_status' => ['nullable', 'string', Rule::in([
                AutomotiveMeliMediaCandidate::AUTH_PENDING,
                AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED,
            ])],
            'rights_evidence' => 'nullable|string|max:255',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $accountId = isset($validated['meli_account_id'])
            ? $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id'])
            : null;

        $candidate = $this->mediaService->registerManualUrl(
            $branch,
            $part,
            $accountId,
            (string) $validated['url'],
            (string) ($validated['source_label'] ?? ''),
            (string) ($validated['authorization_status'] ?? AutomotiveMeliMediaCandidate::AUTH_PENDING),
            $validated['rights_evidence'] ?? null,
            $user
        );

        return response()->json(['ok' => true, 'candidate' => $candidate]);
    }

    public function uploadToMeli(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        $this->assertMediaManagerEnabled();
        abort_unless((bool) config('autopartes.meli.media_upload_enabled', false), 403, 'La carga real a Mercado Libre está deshabilitada por bandera de seguridad.');

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_UPLOAD);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'candidate_id' => 'nullable|integer|min:1',
            'file' => 'nullable|file|max:8192',
            'source_type' => ['nullable', 'string', Rule::in([
                AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE,
                AutomotiveMeliMediaCandidate::SOURCE_CLIPBOARD_PASTE,
                AutomotiveMeliMediaCandidate::SOURCE_FILE_UPLOAD,
            ])],
            'shot_type' => ['nullable', 'string', Rule::in(['product', 'label', 'packaging'])],
            'source_label' => 'nullable|string|max:160',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        $candidate = isset($validated['candidate_id'])
            ? AutomotiveMeliMediaCandidate::query()->findOrFail((int) $validated['candidate_id'])
            : null;

        $rawBytes = $request->hasFile('file')
            ? (string) file_get_contents($request->file('file')->getRealPath())
            : null;

        $uploaded = $this->mediaService->uploadToMercadoLibre(
            $branch,
            $part,
            $account,
            $user,
            $candidate,
            $rawBytes,
            [
                'source_type' => $validated['source_type'] ?? AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE,
                'shot_type' => $validated['shot_type'] ?? 'product',
                'source_label' => $validated['source_label'] ?? 'Fotografía propia',
            ]
        );

        return response()->json(['ok' => true, 'candidate' => $uploaded]);
    }

    public function approve(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
    ): JsonResponse {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_APPROVE);

        $validated = $request->validate([
            'rights_evidence' => 'nullable|string|max:255',
        ]);

        $updated = $this->mediaService->approveCandidate($branch, $part, $candidate, $user, $validated['rights_evidence'] ?? null);

        return response()->json(['ok' => true, 'candidate' => $updated]);
    }

    public function reject(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
    ): JsonResponse {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        if (
            ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_APPROVE)
            && ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_MANAGE)
        ) {
            $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_APPROVE);
        }

        $validated = $request->validate(['reason' => 'nullable|string|max:255']);
        $updated = $this->mediaService->rejectCandidate($branch, $part, $candidate, (string) ($validated['reason'] ?? ''), $user);

        return response()->json(['ok' => true, 'candidate' => $updated]);
    }

    public function setPrimary(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
    ): JsonResponse {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $updated = $this->mediaService->setPrimary($branch, $part, $candidate, $user);

        return response()->json(['ok' => true, 'candidate' => $updated]);
    }

    public function reorder(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $validated = $request->validate([
            'ordered_ids' => 'required|array|min:1|max:30',
            'ordered_ids.*' => 'integer|min:1',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $accountId = isset($validated['meli_account_id'])
            ? $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id'])
            : null;

        $this->mediaService->reorder($branch, $part, $accountId, $validated['ordered_ids'], $user);

        return response()->json(['ok' => true]);
    }

    public function destroy(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
    ): JsonResponse {
        $this->assertMediaManagerEnabled();

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_MEDIA_MANAGE);

        $this->mediaService->deleteCandidate($branch, $part, $candidate, $user);

        return response()->json(['ok' => true]);
    }

    private function assertMediaManagerEnabled(): void
    {
        abort_unless(
            $this->meliCatalog->isEnabled() && (bool) config('autopartes.meli.media_manager_enabled', false),
            404
        );
    }
}
