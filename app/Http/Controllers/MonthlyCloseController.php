<?php

namespace App\Http\Controllers;

use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\MonthlyClose;
use App\Policies\ReturnCasePolicy;
use App\Services\Profitability\CommissionRuleService;
use App\Services\Profitability\MonthlyCloseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MonthlyCloseController extends Controller
{
    public function __construct(
        private readonly CommissionRuleService $ruleService,
        private readonly MonthlyCloseService $closeService,
        private readonly ReturnCasePolicy $policy,
    ) {}

    public function storeRule(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Creación de reglas contractuales deshabilitada en modo de consulta y auditoría.');

        $validated = $request->validate([
            'beneficiary_user_id' => ['required', 'integer', 'exists:users,id'],
            'channel' => ['required', 'string', 'in:syscom,llantas'],
            'meli_account_id' => ['nullable', 'integer', 'exists:meli_accounts,id'],
            'rate_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date'],
            'calculation_base' => ['nullable', 'string', 'in:operating_profit_reconciled,cash_reconciled_profit'],
            'policy_config' => ['nullable', 'array'],
            'authorize_immediately' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->ruleService->createRule(
                $validated,
                $user,
                (bool) ($validated['authorize_immediately'] ?? false),
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['rule' => $e->getMessage()]);
        }

        return back()->with('success', 'Regla de comisión guardada.');
    }

    public function authorizeRule(Request $request, CommissionRule $commissionRule): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Autorización de reglas contractuales deshabilitada en modo de consulta y auditoría.');

        try {
            $this->ruleService->authorizeRule($commissionRule, $user);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['rule' => $e->getMessage()]);
        }

        return back()->with('success', 'Regla de comisión autorizada.');
    }

    public function generateDraft(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Generación de cierres oficiales deshabilitada en modo de consulta y auditoría.');

        $validated = $request->validate([
            'period_ym' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'channel' => ['required', 'string', 'in:syscom,llantas'],
            'meli_account_id' => ['nullable', 'integer', 'exists:meli_accounts,id'],
            'commission_rule_id' => ['nullable', 'integer', 'exists:commission_rules,id'],
        ]);

        $accountId = isset($validated['meli_account_id']) ? (int) $validated['meli_account_id'] : null;
        if ($accountId !== null) {
            abort_unless($this->policy->createForAccount($user, $accountId), 403);
        }

        try {
            $close = $this->closeService->generateDraft(
                periodYm: $validated['period_ym'],
                channel: $validated['channel'],
                accountId: $accountId,
                actor: $user,
                options: ['commission_rule_id' => $validated['commission_rule_id'] ?? null],
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['close' => $e->getMessage()]);
        }

        return back()->with('success', "Borrador de cierre #{$close->id} generado ({$close->status}).");
    }

    public function approve(Request $request, MonthlyClose $monthlyClose): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Aprobación de cierres oficiales deshabilitada en modo de consulta y auditoría.');
        if ($monthlyClose->meli_account_id !== null) {
            abort_unless($this->policy->createForAccount($user, (int) $monthlyClose->meli_account_id), 403);
        }

        try {
            $this->closeService->approveClose($monthlyClose, $user);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['close' => $e->getMessage()]);
        }

        return back()->with('success', 'Cierre mensual aprobado con snapshot inmutable.');
    }

    public function authorizeSettlement(Request $request, MonthlyClose $monthlyClose): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Autorización de liquidaciones oficiales deshabilitada en modo de consulta y auditoría.');
        if ($monthlyClose->meli_account_id !== null) {
            abort_unless($this->policy->createForAccount($user, (int) $monthlyClose->meli_account_id), 403);
        }

        try {
            $this->closeService->authorizeSettlement($monthlyClose, $user, $request->string('notes')->toString() ?: null);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['close' => $e->getMessage()]);
        }

        return back()->with('success', 'Liquidación de comisión autorizada.');
    }

    public function recordPayment(Request $request, CommissionSettlement $settlement): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'Registro oficial de pagos deshabilitado en modo de consulta y auditoría.');
        if ($settlement->meli_account_id !== null) {
            abort_unless($this->policy->createForAccount($user, (int) $settlement->meli_account_id), 403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['required', 'date'],
            'reference' => ['required', 'string', 'max:120'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'receipt_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);

        $receiptPath = null;
        if ($request->hasFile('receipt_file')) {
            $receiptPath = Storage::disk('local')->putFile("private/commission_receipts/settlement_{$settlement->id}", $request->file('receipt_file'));
        }

        try {
            $this->closeService->recordPayment($settlement, array_merge($validated, ['receipt_path' => $receiptPath]), $user);
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($receiptPath !== null) {
                Storage::disk('local')->delete($receiptPath);
            }

            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        return back()->with('success', 'Pago externo de comisión registrado administrativamente.');
    }

    public function voidClose(Request $request, MonthlyClose $monthlyClose): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.official_settlements_enabled', false), 423, 'La anulación de cierres mensuales oficiales está deshabilitada en modo de consulta y auditoría (PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED=false).');
        if ($monthlyClose->meli_account_id !== null) {
            abort_unless($this->policy->createForAccount($user, (int) $monthlyClose->meli_account_id), 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $this->closeService->voidClose($monthlyClose, $user, $validated['reason']);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['close' => $e->getMessage()]);
        }

        return back()->with('success', 'Cierre mensual anulado de forma auditada.');
    }

    /**
     * Exportación CSV ejecutiva y de detalle del cierre mensual (estrictamente READ-ONLY, 0 HTTP, 0 escrituras).
     * Protegida contra CSV Injection.
     */
    public function exportCsv(Request $request, MonthlyClose $monthlyClose): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        if ($monthlyClose->meli_account_id !== null) {
            abort_unless($this->policy->createForAccount($user, (int) $monthlyClose->meli_account_id), 403);
        }

        $monthlyClose->load(['items', 'appliedAdjustments', 'commissionRule.beneficiary', 'meliAccount', 'settlement.payments']);

        $filename = "cierre_mensual_{$monthlyClose->period_ym}_{$monthlyClose->channel}_{$monthlyClose->id}.csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($monthlyClose): void {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF");

            $safe = static function (mixed $v): string {
                $s = (string) ($v ?? '');
                if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'".$s;
                }

                return $s;
            };
            $mxn = static fn (?int $cents): string => $cents !== null ? number_format($cents / 100, 2, '.', '') : 'PENDIENTE';

            fputcsv($handle, ['RESUMEN EJECUTIVO DE CIERRE MENSUAL Y COMISIONES']);
            fputcsv($handle, ['Periodo:', $monthlyClose->period_ym]);
            fputcsv($handle, ['Canal:', strtoupper($monthlyClose->channel)]);
            fputcsv($handle, ['Cuenta ML:', $safe($monthlyClose->meliAccount?->nickname ?? 'Todas las cuentas')]);
            fputcsv($handle, ['Beneficiario:', $safe($monthlyClose->commissionRule?->beneficiary?->name ?? 'N/A')]);
            fputcsv($handle, ['Estado del cierre:', strtoupper($monthlyClose->status)]);
            fputcsv($handle, ['Cobertura de conciliacion:', "{$monthlyClose->included_orders_count}/{$monthlyClose->total_orders_count} ({$monthlyClose->coverage_pct}%)"]);
            fputcsv($handle, ['Ventas originales (MXN):', $mxn($monthlyClose->original_sales_cents)]);
            fputcsv($handle, ['Reembolsos confirmados (MXN):', $mxn($monthlyClose->confirmed_refunds_cents)]);
            fputcsv($handle, ['Utilidad operativa conciliada (MXN):', $mxn($monthlyClose->reconciled_profit_cents)]);
            fputcsv($handle, ['Perdidas conciliadas (MXN):', $mxn($monthlyClose->reconciled_losses_cents)]);
            fputcsv($handle, ['Ventas pendientes de conciliacion (MXN):', $mxn($monthlyClose->pending_sales_cents)]);
            fputcsv($handle, ['Base elegible comision (MXN):', $mxn($monthlyClose->eligible_base_cents)]);
            fputcsv($handle, ['Arrastre negativo anterior (MXN):', $mxn($monthlyClose->prior_carryforward_cents)]);
            fputcsv($handle, ['Porcentaje autorizado (%):', number_format($monthlyClose->rate_bps / 100, 2, '.', '').'%']);
            fputcsv($handle, ['Comision calculada (MXN):', $mxn($monthlyClose->calculated_commission_cents)]);
            fputcsv($handle, ['Ajustes de periodos anteriores (MXN):', $mxn($monthlyClose->prior_period_adjustments_cents)]);
            fputcsv($handle, ['Comision autorizada (MXN):', $mxn($monthlyClose->authorized_commission_cents)]);
            fputcsv($handle, ['Comision pagada (MXN):', $mxn($monthlyClose->paid_commission_cents)]);
            fputcsv($handle, ['Saldo pendiente de pago (MXN):', $mxn(max(0, $monthlyClose->authorized_commission_cents - $monthlyClose->paid_commission_cents))]);
            fputcsv($handle, []);

            fputcsv($handle, [
                'ID Orden ML',
                'Canal',
                'Inclusion Cierre',
                'Estado Calidad',
                'Motivos Exclusion',
                'Venta Original (MXN)',
                'Reembolso Confirmado (MXN)',
                'Costo Adquisicion (MXN)',
                'Comision Neta ML (MXN)',
                'Logistica Neta ML (MXN)',
                'Recuperaciones Proveedor (MXN)',
                'Activo Recuperable (MXN)',
                'Gastos Internos (MXN)',
                'Utilidad Operativa Conciliada (MXN)',
                'Flujo Efectivo Conciliado (MXN)',
            ]);

            foreach ($monthlyClose->items as $it) {
                fputcsv($handle, [
                    $safe($it->order_id),
                    strtoupper($it->channel),
                    $it->inclusion_status,
                    $it->quality_state,
                    $safe(implode(' | ', $it->exclusion_reasons ?? [])),
                    $mxn($it->original_sale_cents),
                    $mxn($it->buyer_refund_confirmed_cents),
                    $mxn($it->acquisition_cost_cents),
                    $mxn($it->ml_commission_net_cents),
                    $mxn($it->ml_logistic_net_cents),
                    $mxn($it->provider_recoveries_cents),
                    $mxn($it->recoverable_asset_cents),
                    $mxn($it->internal_expenses_cents),
                    $mxn($it->operating_profit_reconciled_cents),
                    $mxn($it->reconciled_cashflow_cents),
                ]);
            }

            if ($monthlyClose->appliedAdjustments->isNotEmpty()) {
                fputcsv($handle, []);
                fputcsv($handle, ['AJUSTES DE PERIODOS ANTERIORES APLICADOS']);
                fputcsv($handle, ['Orden', 'Periodo Origen', 'Tipo', 'Delta Utilidad (MXN)', 'Delta Comision (MXN)', 'Motivo']);
                foreach ($monthlyClose->appliedAdjustments as $adj) {
                    fputcsv($handle, [
                        $safe($adj->order_id),
                        $adj->origin_period_ym,
                        $adj->adjustment_type,
                        $mxn($adj->delta_profit_cents),
                        $mxn($adj->commission_delta_cents),
                        $safe($adj->reason),
                    ]);
                }
            }

            fclose($handle);
        }, 200, $headers);
    }
}
