<?php

namespace App\Http\Controllers\Autopartes;

use App\Http\Controllers\Controller;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotivePart;
use App\Models\MeliAccount;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliCatalogService;
use App\Services\Autopartes\Meli\AutomotiveMeliPublishService;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Services\Autopartes\Meli\AutomotiveMeliStockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeliPublishController extends Controller
{
    public function __construct(
        private readonly BranchCatalogAccess $access,
        private readonly AutomotiveMeliCatalogService $meliCatalog,
        private readonly AutomotiveMeliPublishService $publishService,
        private readonly AutomotiveMeliReservationService $reservationService,
        private readonly AutomotiveMeliStockSyncService $stockSyncService,
    ) {}

    public function approveChannelPrice(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_APPROVE);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'channel_price_mxn' => 'required|numeric|gt:0',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $draft = $this->publishService->approveChannelPrice($branch, $part, (int) $accountId, (float) $validated['channel_price_mxn'], $user);

        return response()->json([
            'ok' => true,
            'channel_price_mxn' => $draft->channel_price_mxn,
            'channel_price_approved_at' => $draft->channel_price_approved_at?->toIso8601String(),
        ]);
    }

    public function allocateQuota(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_QUOTA_MANAGE);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'quota' => 'required|integer|min:0|max:500',
            'publication_id' => 'nullable|integer|min:1',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $pub = isset($validated['publication_id'])
            ? AutomotiveMeliPublication::query()->findOrFail((int) $validated['publication_id'])
            : null;

        $quota = $this->reservationService->allocateChannelQuota($branch, $part, (int) $accountId, (int) $validated['quota'], $user, $pub);

        return response()->json([
            'ok' => true,
            'quota' => $quota,
            'stock' => $this->reservationService->stockBreakdown($branch, $part),
        ]);
    }

    public function preview(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        abort_unless((bool) config('autopartes.meli.publish_preview_enabled', false), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_PREVIEW);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'quantity' => 'required|integer|min:1|max:500',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        $preview = $this->publishService->buildPreview($branch, $part, $account, (int) $validated['quantity'], $user);

        return response()->json(['ok' => true, 'preview' => $preview]);
    }

    public function publishSingle(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        abort_unless(
            (bool) config('autopartes.meli.meli_writes_enabled', false)
            && (bool) config('autopartes.meli.publish_enabled', false),
            403,
            'La publicación real en Mercado Libre está deshabilitada por banderas de seguridad.'
        );

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_PUBLISH);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'quantity' => 'required|integer|min:1|max:500',
            'idempotency_key' => 'nullable|string|max:96',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        $pub = $this->publishService->publishSingle(
            $branch,
            $part,
            $account,
            (int) $validated['quantity'],
            $user,
            $validated['idempotency_key'] ?? null
        );

        return response()->json(['ok' => true, 'publication' => $pub]);
    }

    public function publishBatch(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        abort_unless(
            (bool) config('autopartes.meli.meli_writes_enabled', false)
            && (bool) config('autopartes.meli.bulk_publish_enabled', false),
            403,
            'La publicación masiva está deshabilitada por banderas de seguridad.'
        );

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_PUBLISH_BULK);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'confirmed' => 'required|boolean',
            'items' => 'required|array|min:1|max:5',
            'items.*.part_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1|max:500',
            'items.*.idempotency_key' => 'nullable|string|max:96',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        $result = $this->publishService->publishBatch($branch, $account, $validated['items'], (bool) $validated['confirmed'], $user);

        return response()->json(['ok' => true, 'batch' => $result]);
    }

    public function pause(Request $request, AutomotiveBranch $branch, AutomotiveMeliPublication $publication): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_PAUSE);

        $account = MeliAccount::query()->findOrFail($publication->meli_account_id);
        $updated = $this->publishService->pausePublication($branch, $publication, $account, $user);

        return response()->json(['ok' => true, 'publication' => $updated]);
    }

    public function reconcile(Request $request, AutomotiveBranch $branch, AutomotiveMeliPublication $publication): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_RECONCILE);

        $validated = $request->validate([
            'confirm_release_after_window' => 'nullable|boolean',
        ]);

        $account = MeliAccount::query()->findOrFail($publication->meli_account_id);
        $updated = $this->publishService->reconcilePublication(
            $branch,
            $publication,
            $account,
            $user,
            (bool) ($validated['confirm_release_after_window'] ?? false)
        );

        return response()->json(['ok' => true, 'publication' => $updated]);
    }

    public function syncStock(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE);

        $validated = $request->validate([
            'meli_account_id' => 'required|integer|min:1',
            'publication_ids' => 'required|array|min:1|max:5',
            'publication_ids.*' => 'integer|min:1',
            'dry_run' => 'nullable|boolean',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        $results = $this->stockSyncService->syncBatch(
            $branch,
            $account,
            $validated['publication_ids'],
            $user,
            (bool) ($validated['dry_run'] ?? false)
        );

        return response()->json(['ok' => true, 'results' => $results]);
    }
}
