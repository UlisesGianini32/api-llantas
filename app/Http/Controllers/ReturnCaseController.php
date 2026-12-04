<?php

namespace App\Http\Controllers;

use App\Models\MeliOrder;
use App\Models\RecoveredMerchandiseLot;
use App\Models\ReturnCase;
use App\Models\ReturnCaseItem;
use App\Models\ReturnCaseMovement;
use App\Policies\ReturnCasePolicy;
use App\Services\Profitability\RecoveredInventoryService;
use App\Services\Profitability\ReturnCaseEconomicsService;
use App\Services\Profitability\ReturnCaseService;
use App\Services\Profitability\ReturnCaseStateMachine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

class ReturnCaseController extends Controller
{
    public function __construct(
        private readonly ReturnCaseService $returnCaseService,
        private readonly ReturnCaseEconomicsService $economicsService,
        private readonly ReturnCaseStateMachine $stateMachine,
        private readonly ReturnCasePolicy $policy,
        private readonly RecoveredInventoryService $recoveredInventoryService,
    ) {}

    /**
     * Vista de detalle de un expediente de devolución.
     * Estrictamente de solo lectura (sin llamadas HTTP externas ni escrituras en BD).
     */
    public function show(Request $request, ReturnCase $returnCase): Response
    {
        $user = $request->user();
        abort_unless($user && $this->policy->view($user, $returnCase), 403);

        $returnCase->load([
            'meliAccount:id,nickname,meli_user_id',
            'responsibleUser:id,name',
            'order.items',
            'order.financialReconciliation',
            'items',
            'movements.user:id,name',
            'audits.user:id,name',
        ]);

        $economics = $this->economicsService->calculate($returnCase);

        $restockPreviews = [];
        foreach ($returnCase->items as $it) {
            $restockPreviews[$it->id] = $this->recoveredInventoryService->previewRestock($returnCase, $it);
        }

        $recoveredLots = Schema::hasTable('recovered_merchandise_lots')
            ? $returnCase->recoveredLots()->with('consumptions')->get()->map(fn (RecoveredMerchandiseLot $l) => [
                'id' => $l->id,
                'sku' => $l->sku,
                'disposition' => $l->disposition,
                'status' => $l->status,
                'quantity_total' => $l->quantity_total,
                'quantity_restocked' => $l->quantity_restocked,
                'quantity_available' => $l->quantity_available,
                'quantity_consumed' => $l->quantity_consumed,
                'original_unit_cost' => round($l->original_unit_cost_cents / 100, 2),
                'carrying_value_unit' => round($l->carrying_value_unit_cents / 100, 2),
                'impairment_unit' => round($l->impairment_unit_cents / 100, 2),
                'currency_id' => $l->currency_id,
                'inventory_movement_id' => $l->inventory_movement_id,
                'restocked_at' => $l->restocked_at?->format('d/m/Y H:i'),
                'reason' => $l->reason,
            ])->values()->all()
            : [];

        return Inertia::render('Profitability/ReturnShow', [
            'returnCase' => [
                'id' => $returnCase->id,
                'meli_account_id' => $returnCase->meli_account_id,
                'account_nickname' => $returnCase->meliAccount?->nickname ?? ('Cuenta #'.$returnCase->meli_account_id),
                'meli_order_id' => $returnCase->meli_order_id,
                'order_id' => $returnCase->order_id,
                'claim_id' => $returnCase->claim_id,
                'return_id' => $returnCase->return_id,
                'channel' => $returnCase->channel,
                'status' => $returnCase->status,
                'status_label' => $this->stateMachine->label($returnCase->status),
                'allowed_transitions' => array_map(
                    fn (string $st) => ['value' => $st, 'label' => $this->stateMachine->label($st)],
                    $this->stateMachine->allowedTransitions($returnCase->status)
                ),
                'ml_financial_status' => $returnCase->ml_financial_status,
                'logistic_status' => $returnCase->logistic_status,
                'inspection_status' => $returnCase->inspection_status,
                'responsible_name' => $returnCase->responsibleUser?->name,
                'syscom_rma_folio' => $returnCase->syscom_rma_folio,
                'syscom_request_status' => $returnCase->syscom_request_status,
                'syscom_requested_at' => $returnCase->syscom_requested_at?->toDateString(),
                'syscom_shipped_at' => $returnCase->syscom_shipped_at?->toDateString(),
                'syscom_resolved_at' => $returnCase->syscom_resolved_at?->toDateString(),
                'syscom_credit_note_folio' => $returnCase->syscom_credit_note_folio,
                'received_at' => $returnCase->received_at?->format('d/m/Y H:i'),
                'inspected_at' => $returnCase->inspected_at?->format('d/m/Y H:i'),
                'reconciled_at' => $returnCase->reconciled_at?->format('d/m/Y H:i'),
                'internal_notes' => $returnCase->internal_notes,
                'version' => $returnCase->version,
                'created_at' => $returnCase->created_at?->format('d/m/Y H:i'),
                'order_created_at' => $returnCase->order?->created_at?->format('d/m/Y H:i'),
                'order_status' => $returnCase->order?->status,
                'order_shipping_id' => $returnCase->order?->shipping_id,
                'items' => $returnCase->items->map(fn (ReturnCaseItem $item) => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'item_id' => $item->item_id,
                    'title' => $item->title,
                    'compound_type' => $item->compound_type,
                    'units_per_commercial_qty' => $item->units_per_commercial_qty,
                    'commercial_qty_sold' => $item->commercial_qty_sold,
                    'physical_qty_sold' => $item->physical_qty_sold,
                    'qty_claimed' => $item->qty_claimed,
                    'qty_authorized' => $item->qty_authorized,
                    'qty_shipped_back' => $item->qty_shipped_back,
                    'qty_received_physical' => $item->qty_received_physical,
                    'unit_acquisition_cost' => $item->unit_acquisition_cost_cents !== null ? round($item->unit_acquisition_cost_cents / 100, 2) : null,
                    'total_acquisition_cost' => $item->total_acquisition_cost_cents !== null ? round($item->total_acquisition_cost_cents / 100, 2) : null,
                    'cost_source' => $item->cost_source,
                    'cost_has_historical_evidence' => (bool) $item->cost_has_historical_evidence,
                    'physical_condition' => $item->physical_condition,
                    'recoverable_value' => $item->recoverable_value_cents !== null ? round($item->recoverable_value_cents / 100, 2) : null,
                    'inspection_evidence' => $item->inspection_evidence,
                    'disposition' => $item->disposition,
                ])->values(),
                'movements' => $returnCase->movements->map(fn (ReturnCaseMovement $m) => [
                    'id' => $m->id,
                    'movement_type' => $m->movement_type,
                    'direction' => $m->direction,
                    'amount' => round($m->amount_cents / 100, 2),
                    'currency_id' => $m->currency_id,
                    'included_in_net_refund' => (bool) $m->included_in_net_refund,
                    'reference_folio' => $m->reference_folio,
                    'reason' => $m->reason,
                    'user_name' => $m->user?->name ?? 'Sistema',
                    'occurred_at' => $m->occurred_at?->format('d/m/Y H:i'),
                ])->values(),
                'audits' => $returnCase->audits->map(fn ($a) => [
                    'id' => $a->id,
                    'action' => $a->action,
                    'field' => $a->field,
                    'old_values' => $a->old_values,
                    'new_values' => $a->new_values,
                    'reason' => $a->reason,
                    'user_name' => $a->user?->name ?? 'Sistema',
                    'created_at' => $a->created_at?->format('d/m/Y H:i:s'),
                ])->values(),
            ],
            'economics' => $economics,
            'conditions' => ReturnCaseItem::ALL_CONDITIONS,
            'movementTypes' => ReturnCaseMovement::ALL_TYPES,
            'restockFeatureEnabled' => (bool) config('profitability.return_restock_enabled', false),
            'restockPreviews' => $restockPreviews,
            'recoveredLots' => $recoveredLots,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'meli_order_id' => ['required', 'integer', 'exists:meli_orders,id'],
            'claim_id' => ['nullable', 'string', 'max:64'],
            'return_id' => ['nullable', 'string', 'max:64'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $order = MeliOrder::query()->findOrFail((int) $validated['meli_order_id']);
        $user = $request->user();
        abort_unless($user && $order->meli_account_id !== null && $this->policy->createForAccount($user, (int) $order->meli_account_id), 403);

        $case = $this->returnCaseService->openOrSyncFromOrder(
            order: $order,
            claimId: $validated['claim_id'] ?? null,
            returnId: $validated['return_id'] ?? null,
            actor: $user,
            overrides: ['internal_notes' => $validated['internal_notes'] ?? null],
        );

        return redirect()->route('profitability.returns.show', $case);
    }

    public function transition(Request $request, ReturnCase $returnCase): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', ReturnCase::ALL_STATUSES)],
            'reason' => ['nullable', 'string', 'max:255'],
            'version' => ['nullable', 'integer'],
        ]);

        try {
            $this->returnCaseService->transitionStatus(
                case: $returnCase,
                newStatus: $validated['status'],
                actor: $user,
                reason: $validated['reason'] ?? null,
                expectedVersion: isset($validated['version']) ? (int) $validated['version'] : null,
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('success', 'Estado del expediente actualizado.');
    }

    public function registerReceipt(Request $request, ReturnCase $returnCase): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'items' => ['required', 'array'],
            'items.*.qty_received_physical' => ['required', 'integer', 'min:0'],
            'items.*.qty_shipped_back' => ['nullable', 'integer', 'min:0'],
            'items.*.mark_not_received' => ['nullable', 'boolean'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            'received_at' => ['nullable', 'date'],
        ]);

        try {
            $this->returnCaseService->registerPhysicalReceipt(
                case: $returnCase,
                itemsData: $validated['items'],
                actor: $user,
                notes: $validated['internal_notes'] ?? null,
                receivedAt: $validated['received_at'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['items' => $e->getMessage()]);
        }

        return back()->with('success', 'Recepción física registrada.');
    }

    public function updateSyscom(Request $request, ReturnCase $returnCase): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'syscom_rma_folio' => ['nullable', 'string', 'max:64'],
            'syscom_request_status' => ['nullable', 'string', 'in:not_requested,requested,shipped_to_provider,pending_refund,approved_full,approved_partial,rejected_recoverable,rejected_non_recoverable'],
            'syscom_requested_at' => ['nullable', 'date'],
            'syscom_shipped_at' => ['nullable', 'date'],
            'syscom_resolved_at' => ['nullable', 'date'],
            'syscom_credit_note_folio' => ['nullable', 'string', 'max:64'],
            'internal_notes' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->returnCaseService->updateSyscomRma($returnCase, $validated, $user);

        return back()->with('success', 'Información RMA Syscom actualizada.');
    }

    public function updateInspection(Request $request, ReturnCase $returnCase, ReturnCaseItem $item): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'physical_condition' => ['required', 'string', 'in:'.implode(',', ReturnCaseItem::ALL_CONDITIONS)],
            'recoverable_value' => ['nullable', 'numeric', 'min:0'],
            'qty_received_physical' => ['nullable', 'integer', 'min:0'],
            'inspection_evidence' => ['nullable', 'string', 'max:2000'],
            'disposition' => ['nullable', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->returnCaseService->updateItemInspection($returnCase, $item, $validated, $user);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['physical_condition' => $e->getMessage()]);
        }

        return back()->with('success', 'Inspección física actualizada.');
    }

    public function storeMovement(Request $request, ReturnCase $returnCase): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'return_case_item_id' => ['nullable', 'integer'],
            'movement_type' => ['required', 'string', 'in:'.implode(',', ReturnCaseMovement::ALL_TYPES)],
            'amount' => ['required', 'numeric'],
            'currency_id' => ['nullable', 'string', 'in:MXN,USD'],
            'included_in_net_refund' => ['nullable', 'boolean'],
            'recovery_group_key' => ['nullable', 'string', 'max:80'],
            'settlement_status' => ['nullable', 'string', 'in:'.implode(',', ReturnCaseMovement::ALL_SETTLEMENT_STATUSES)],
            'reference_folio' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'max:255'],
            'occurred_at' => ['nullable', 'date'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->returnCaseService->recordMovement($returnCase, $validated, $user);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('success', 'Movimiento económico registrado.');
    }

    public function reopen(Request $request, ReturnCase $returnCase): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->returnCaseService->reopenForAdjustment($returnCase, $user, $validated['reason']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return back()->with('success', 'Expediente reabierto para ajustes posteriores.');
    }

    public function storeInspectionSplits(Request $request, ReturnCase $returnCase, ReturnCaseItem $item): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);

        $validated = $request->validate([
            'splits' => ['required', 'array', 'min:1'],
            'splits.*.quantity' => ['required', 'integer', 'min:1'],
            'splits.*.physical_condition' => ['required', 'string', 'in:'.implode(',', ReturnCaseItem::ALL_CONDITIONS)],
            'splits.*.unit_recoverable_value' => ['nullable', 'numeric', 'min:0'],
            'splits.*.disposition' => ['nullable', 'string', 'max:64'],
            'splits.*.inspection_evidence' => ['nullable', 'string', 'max:2000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->returnCaseService->recordItemInspectionSplits(
                case: $returnCase,
                item: $item,
                splits: $validated['splits'],
                actor: $user,
                reason: $validated['reason'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['splits' => $e->getMessage()]);
        }

        return back()->with('success', 'Inspección por cantidades registrada.');
    }

    public function restockItem(Request $request, ReturnCase $returnCase, ReturnCaseItem $item): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);
        abort_unless((bool) config('profitability.return_restock_enabled', false), 423, 'El reingreso físico de mercancía recuperada está deshabilitado en modo de consulta y auditoría (PROFITABILITY_RETURN_RESTOCK_ENABLED=false).');

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'disposition' => ['nullable', 'string', 'in:reingreso_vendible,reingreso_condicionado'],
            'inspection_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:255'],
            'evidence' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->recoveredInventoryService->confirmRestock($returnCase, $item, $validated, $user);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['restock' => $e->getMessage()]);
        }

        return back()->with('success', 'Reingreso físico a inventario registrado con trazabilidad de valor en libros.');
    }

    public function reverseLot(Request $request, ReturnCase $returnCase, RecoveredMerchandiseLot $lot): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->update($user, $returnCase), 403);
        abort_unless((bool) config('profitability.return_restock_enabled', false), 423, 'La reversión de reingresos de mercancía recuperada está deshabilitada en modo de consulta y auditoría (PROFITABILITY_RETURN_RESTOCK_ENABLED=false).');
        abort_unless((int) $lot->return_case_id === (int) $returnCase->id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->recoveredInventoryService->reverseRestock($lot, $user, $validated['reason']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['restock' => $e->getMessage()]);
        }

        return back()->with('success', 'Reingreso revertido de forma auditada.');
    }
}
