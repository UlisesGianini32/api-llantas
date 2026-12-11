<?php

namespace App\Http\Controllers\Autopartes;

use App\Http\Controllers\Controller;
use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveBranch;
use App\Models\AutomotivePart;
use App\Models\MeliAccount;
use App\Services\Autopartes\Ai\AutomotiveAiEnrichmentService;
use App\Services\Autopartes\Ai\AutomotiveAiProposalReviewService;
use App\Services\Autopartes\Ai\ChatGptBridgeService;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliCatalogService;
use App\Services\Autopartes\Meli\AutomotiveMeliCategoryGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MeliAiController extends Controller
{
    public function __construct(
        private readonly BranchCatalogAccess $access,
        private readonly AutomotiveMeliCatalogService $meliCatalog,
        private readonly AutomotiveAiEnrichmentService $enrichmentService,
        private readonly AutomotiveMeliCategoryGateway $categoryGateway,
        private readonly ChatGptBridgeService $chatGptBridge,
        private readonly AutomotiveAiProposalReviewService $proposalReviewService,
    ) {}

    public function enrichBatch(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isExternalChannelAllowed(), 404);
        abort_unless((bool) config('autopartes.meli.ai_enabled', false), 404);
        abort_if((bool) config('autopartes.meli.ai_kill_switch', false), 503, 'Kill switch de IA activo.');

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_AI_RUN);

        $validated = $request->validate([
            'part_ids' => 'required|array|min:1|max:5',
            'part_ids.*' => 'integer|min:1',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $selectedAccountId = $this->meliCatalog->resolveAccountScope($user, $meliAccountId);

        $result = $this->enrichmentService->enrichBatch($branch, $validated['part_ids'], $selectedAccountId, $user);

        return response()->json([
            'ok' => true,
            'result' => $result,
            'usage' => $this->meliCatalog->getAiUsageMetrics($branch),
        ]);
    }

    public function categorizeBatch(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isExternalChannelAllowed(), 404);
        abort_unless((bool) config('autopartes.meli.categories_enabled', false), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        $validated = $request->validate([
            'part_ids' => 'required|array|min:1|max:5',
            'part_ids.*' => 'integer|min:1',
            'meli_account_id' => 'required|integer|min:1',
            'manual_category_id' => 'nullable|string|max:32',
        ]);

        $accountId = $this->meliCatalog->resolveAccountScope($user, (int) $validated['meli_account_id']);
        $account = MeliAccount::query()->findOrFail($accountId);

        if (count($validated['part_ids']) === 1 && filled($validated['manual_category_id'] ?? null)) {
            $part = AutomotivePart::query()->findOrFail((int) $validated['part_ids'][0]);
            $single = $this->categoryGateway->categorizePart(
                $branch,
                $part,
                $account,
                $user,
                (string) $validated['manual_category_id']
            );

            return response()->json(['ok' => true, 'results' => [$single]]);
        }

        $results = $this->categoryGateway->categorizeBatch($branch, $validated['part_ids'], $account, $user);

        return response()->json(['ok' => true, 'results' => $results]);
    }

    public function exportChatGpt(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        abort_unless((bool) config('autopartes.meli.chatgpt_bridge_enabled', false), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_AI_RUN);

        $validated = $request->validate([
            'part_ids' => 'required|array|min:1|max:5',
            'part_ids.*' => 'integer|min:1',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $selectedAccountId = $this->meliCatalog->resolveAccountScope($user, $meliAccountId);

        $export = $this->chatGptBridge->exportBatch($branch, $validated['part_ids'], $selectedAccountId, $user);

        return response()->json(['ok' => true, 'export' => $export]);
    }

    public function importChatGpt(Request $request, AutomotiveBranch $branch): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);
        abort_unless((bool) config('autopartes.meli.chatgpt_bridge_enabled', false), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        $validated = $request->validate([
            'format' => ['nullable', 'string', Rule::in(['json', 'csv'])],
            'payload' => 'nullable|string|max:300000',
            'file' => 'nullable|file|max:256',
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $selectedAccountId = $this->meliCatalog->resolveAccountScope($user, $meliAccountId);

        $rawContent = (string) ($validated['payload'] ?? '');
        $format = (string) ($validated['format'] ?? 'json');

        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $rawContent = (string) file_get_contents($uploaded->getRealPath());
            $ext = strtolower((string) $uploaded->getClientOriginalExtension());
            if ($ext === 'csv') {
                $format = 'csv';
            }
        }

        $result = $format === 'csv'
            ? $this->chatGptBridge->importCsv($branch, $selectedAccountId, $rawContent, $user)
            : $this->chatGptBridge->importJson($branch, $selectedAccountId, $rawContent, $user);

        return response()->json(['ok' => true, 'import' => $result]);
    }

    public function reviewProposal(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
    ): JsonResponse {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        $validated = $request->validate([
            'approved_fields' => 'array',
            'approved_fields.*' => 'string|max:64',
            'rejected_fields' => 'array',
            'rejected_fields.*' => 'string|max:64',
            'confirm_stale_override' => 'nullable|boolean',
            'reviewed_draft_version' => 'nullable|integer|min:1',
            'field_evidences' => 'nullable|array',
        ]);

        $result = $this->proposalReviewService->review(
            $branch,
            $part,
            $proposal,
            $validated['approved_fields'] ?? [],
            $validated['rejected_fields'] ?? [],
            (bool) ($validated['confirm_stale_override'] ?? false),
            $user,
            isset($validated['reviewed_draft_version']) ? (int) $validated['reviewed_draft_version'] : null,
            $validated['field_evidences'] ?? []
        );

        return response()->json([
            'ok' => true,
            'proposal_status' => $result['proposal']->status,
            'applied_fields' => $result['applied_fields'],
            'skipped_approved_fields' => $result['skipped_approved_fields'],
            'draft_version' => $result['draft']->draft_version,
            'idempotent' => $result['idempotent'],
        ]);
    }

    public function refreshProposalDiff(
        Request $request,
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
    ): JsonResponse {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        $refreshed = $this->proposalReviewService->refreshDiff($branch, $part, $proposal, $user);

        return response()->json(['ok' => true, 'refresh' => $refreshed]);
    }

    public function resolveContradiction(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_EDIT);

        $validated = $request->validate([
            'meli_account_id' => 'nullable|integer|min:1',
            'contradiction_index' => 'required|integer|min:0',
            'resolution_note' => 'required|string|min:5|max:500',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $draft = $this->proposalReviewService->resolveContradiction(
            $branch,
            $part,
            $meliAccountId,
            (int) $validated['contradiction_index'],
            (string) $validated['resolution_note'],
            $user
        );

        return response()->json([
            'ok' => true,
            'remaining_contradictions' => $draft->ai_contradictions_json ?? [],
            'draft_version' => $draft->draft_version,
        ]);
    }

    public function approveDraft(Request $request, AutomotiveBranch $branch, AutomotivePart $part): JsonResponse
    {
        abort_unless($this->meliCatalog->isEnabled(), 404);

        $user = $request->user();
        $this->access->authorize($user, $branch, BranchCatalogAccess::MELI_APPROVE);

        $validated = $request->validate([
            'meli_account_id' => 'nullable|integer|min:1',
        ]);

        $meliAccountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        $result = $this->meliCatalog->approveDraft($branch, $part, $meliAccountId, $user);

        return response()->json([
            'ok' => true,
            'approval_status' => $result['draft']->approval_status,
            'commercial_status' => $result['draft']->commercial_status,
            'validation' => $result['validation'],
        ]);
    }
}
