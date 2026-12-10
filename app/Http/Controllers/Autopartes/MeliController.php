<?php

namespace App\Http\Controllers\Autopartes;

use App\Http\Controllers\Controller;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliCatalogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MeliController extends Controller
{
    public function __construct(
        private readonly BranchCatalogAccess $access,
        private readonly AutomotiveMeliCatalogService $meliCatalog,
    ) {}

    public function index(Request $request, AutomotiveBranch $branch): Response
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->authorizeViewOrEdit($user, $branch);

        $validated = $request->validate([
            'q' => 'nullable|string|max:200',
            'stock_scope' => ['nullable', 'string', Rule::in([
                AutomotiveMeliCatalogService::STOCK_SCOPE_AVAILABLE,
                AutomotiveMeliCatalogService::STOCK_SCOPE_ALL,
            ])],
            'status_filter' => ['nullable', 'string', Rule::in(AutomotiveMeliCatalogService::STATUS_FILTERS)],
            'meli_account_id' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:10|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $panel = $this->meliCatalog->paginatePanel($branch, $user, $validated);

        return Inertia::render('Autopartes/Meli/Index', [
            'branch' => $branch->only('code', 'name'),
            'products' => $panel['products'],
            'summary' => $panel['summary'],
            'usage' => $panel['usage'],
            'filters' => $panel['filters'],
            'accounts' => $panel['accounts'],
            'selectedAccountId' => $panel['selected_account_id'],
            'flags' => $panel['flags'],
            'canEdit' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_EDIT),
            'canRunAi' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_AI_RUN),
            'canApprove' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_APPROVE),
            'canManageMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_MANAGE),
            'canApproveMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_APPROVE),
            'canUploadMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_UPLOAD),
            'canPreview' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PREVIEW),
            'canPublish' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PUBLISH),
            'canPublishBulk' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PUBLISH_BULK),
            'canManageQuota' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_QUOTA_MANAGE),
            'capabilities' => $this->access->capabilities($user, $branch),
        ]);
    }

    public function edit(Request $request, AutomotiveBranch $branch, AutomotivePart $part): Response
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->authorizeViewOrEdit($user, $branch);

        $validated = $request->validate([
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $payload = $this->meliCatalog->getEditPayload($branch, $part, $meliAccountId, $user);

        return Inertia::render('Autopartes/Meli/Edit', [
            'branch' => $branch->only('code', 'name'),
            'part' => $payload['part'],
            'stock' => $payload['stock'],
            'pricing' => $payload['pricing'],
            'validation' => $payload['validation'],
            'draft' => $payload['draft'],
            'proposals' => $payload['proposals'],
            'mediaCandidates' => $payload['media_candidates'],
            'usage' => $payload['usage'],
            'sourceHeaders' => $payload['source_headers'],
            'sourceCells' => $payload['source_cells'],
            'accounts' => $payload['accounts'],
            'selectedAccountId' => $payload['selected_account_id'],
            'flags' => $payload['flags'],
            'canEdit' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_EDIT),
            'canRunAi' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_AI_RUN),
            'canApprove' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_APPROVE),
            'canManageMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_MANAGE),
            'canApproveMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_APPROVE),
            'canUploadMedia' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_MEDIA_UPLOAD),
            'canPreview' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PREVIEW),
            'canPublish' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PUBLISH),
            'canPublishBulk' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_PUBLISH_BULK),
            'canManageQuota' => $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_QUOTA_MANAGE),
            'capabilities' => $this->access->capabilities($user, $branch),
            'backUrl' => route('autopartes.meli.index', array_filter([
                'branch' => $branch->code,
                'meli_account_id' => $payload['selected_account_id'],
            ]), false),
        ]);
    }

    public function update(Request $request, AutomotiveBranch $branch, AutomotivePart $part): RedirectResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        // P1-01: commercial_status solo permite estados manuales (nunca 'ready' desde HTTP).
        $validated = $request->validate([
            'meli_account_id' => 'nullable|integer|min:1',
            'commercial_title' => 'nullable|string|max:120',
            'commercial_brand' => 'nullable|string|max:120',
            'candidate_manufacturer' => 'nullable|string|max:120',
            'candidate_brand' => 'nullable|string|max:120',
            'verified_brand' => 'nullable|string|max:120',
            'verified_manufacturer' => 'nullable|string|max:120',
            'commercial_mpn' => 'nullable|string|max:120',
            'commercial_description' => 'nullable|string|max:10000',
            'universal_code' => 'nullable|string|max:64',
            'gtin_verified' => 'nullable|boolean',
            'meli_category_id' => 'nullable|string|max:32',
            'meli_category_name' => 'nullable|string|max:160',
            'meli_category_path' => 'nullable|string|max:500',
            'commercial_status' => ['required', 'string', Rule::in(AutomotiveMeliDraft::MANUAL_COMMERCIAL_STATUSES)],
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;

        $this->meliCatalog->saveDraft($branch, $part, $meliAccountId, $validated, $user);

        return redirect()
            ->route('autopartes.meli.edit', array_filter([
                'branch' => $branch->code,
                'part' => $part->getKey(),
                'meli_account_id' => $meliAccountId,
            ]))
            ->with('success', 'Información comercial guardada correctamente sin modificar el Excel original.');
    }

    private function authorizeViewOrEdit($user, AutomotiveBranch $branch): void
    {
        if (
            ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_VIEW)
            && ! $this->access->allows($user, $branch, BranchCatalogAccess::CATALOG_AUTOMOTIVE, BranchCatalogAccess::MELI_EDIT)
        ) {
            $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_VIEW);
        }
    }
}
