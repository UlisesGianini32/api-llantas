<?php

namespace App\Http\Controllers;

use App\Models\MeliOrder;
use App\Models\User;
use App\Services\SyscomOrderFromMeliService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SyscomOrdersController extends Controller
{
    public function index(Request $request, SyscomOrderFromMeliService $service): Response
    {
        $search = trim((string) $request->get('search', ''));
        $statusFilter = trim((string) $request->get('status', 'all'));
        $dateFilter = trim((string) $request->get('date', 'all'));

        $today = now()->toDateString();

        $syscomSyncOkToday = MeliOrder::query()
            ->whereDate('syscom_order_synced_at', $today)
            ->whereNotNull('syscom_order_folio')
            ->where('syscom_order_folio', '!=', '')
            ->count();

        $syscomSyncSkipToday = MeliOrder::query()
            ->whereDate('updated_at', $today)
            ->where('syscom_order_error', 'like', 'SKIP_NO_SYSCOM_ITEMS:%')
            ->count();

        $syscomSyncErrToday = MeliOrder::query()
            ->whereDate('updated_at', $today)
            ->whereNotNull('syscom_order_error')
            ->where('syscom_order_error', 'not like', 'SKIP_NO_SYSCOM_ITEMS:%')
            ->count();

        $totalFolios = MeliOrder::query()
            ->whereNotNull('syscom_order_folio')
            ->where('syscom_order_folio', '!=', '')
            ->count();

        // Alerta operativa visible en SBS: pedidos ML pagados y vigentes que NO pudieron comprarse en SYSCOM.
        $paidUnpurchasedBase = MeliOrder::query()
            ->whereRaw("LOWER(COALESCE(status, '')) = 'paid'")
            ->whereNull('syscom_order_cancelled_at')
            ->where(function ($q): void {
                $q->whereNull('syscom_order_folio')
                    ->orWhere('syscom_order_folio', '');
            })
            ->whereNotNull('syscom_order_error')
            ->where('syscom_order_error', '!=', '')
            ->where('syscom_order_error', 'not like', 'SKIP_NO_SYSCOM_ITEMS:%');

        $paidUnpurchasedAlerts = (clone $paidUnpurchasedBase)->count();
        $paidOutOfStockAlerts = (clone $paidUnpurchasedBase)
            ->where('syscom_order_error', 'like', SyscomOrderFromMeliService::OUT_OF_STOCK_ERROR_PREFIX . '%')
            ->count();
        $paidAmbiguousAlerts = (clone $paidUnpurchasedBase)
            ->where('syscom_order_error', 'like', SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX . '%')
            ->count();

        $alertOrders = (clone $paidUnpurchasedBase)
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(static fn (MeliOrder $o): array => [
                'id' => $o->id,
                'order_id' => (string) $o->order_id,
                'meli_account_id' => $o->meli_account_id,
                'error_code' => (string) ($o->syscom_order_error_code ?? ''),
                'is_ambiguous' => $service->hasAmbiguousError($o),
                'is_out_of_stock' => $service->hasOutOfStockError($o),
                'error' => (string) ($o->syscom_order_error ?? ''),
                'updated_at' => $o->updated_at?->format('d/m/Y H:i'),
            ])
            ->values()
            ->all();

        $query = MeliOrder::query()
            ->where(function ($q) {
                $q->whereNotNull('syscom_order_folio')
                    ->where('syscom_order_folio', '!=', '')
                    ->orWhereNotNull('syscom_order_synced_at')
                    ->orWhereNotNull('syscom_order_error');
            });

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('order_id', 'like', "%{$search}%")
                    ->orWhere('syscom_order_folio', 'like', "%{$search}%")
                    ->orWhere('syscom_order_error', 'like', "%{$search}%");
            });
        }

        if ($dateFilter === 'today') {
            $query->where(function ($q) use ($today) {
                $q->whereDate('syscom_order_synced_at', $today)
                    ->orWhereDate('updated_at', $today);
            });
        }

        if ($statusFilter === 'ok') {
            $query->whereNotNull('syscom_order_folio')
                ->where('syscom_order_folio', '!=', '')
                ->whereNull('syscom_order_cancelled_at');
        } elseif ($statusFilter === 'error') {
            $query->whereNotNull('syscom_order_error')
                ->where('syscom_order_error', 'not like', 'SKIP_NO_SYSCOM_ITEMS:%');
        } elseif ($statusFilter === 'skip') {
            $query->where('syscom_order_error', 'like', 'SKIP_NO_SYSCOM_ITEMS:%');
        } elseif ($statusFilter === 'cancelled') {
            $query->whereNotNull('syscom_order_cancelled_at');
        }

        $orders = $query->orderByDesc('syscom_order_synced_at')
            ->orderByDesc('updated_at')
            ->paginate(30)
            ->withQueryString()
            ->through(function (MeliOrder $o) use ($service) {
                $status = mb_strtolower(trim((string) ($o->status ?? '')));
                $mlCancelled = in_array($status, ['cancelled', 'canceled', 'invalid', 'expired'], true);
                $syscomCancelled = $o->syscom_order_cancelled_at !== null;

                // Auto-reparación inteligente: solo si no hay folio, hay respuesta cruda y NO es un rechazo explícito de negocio.
                if (
                    empty($o->syscom_order_folio)
                    && ! empty($o->syscom_order_raw)
                    && ! SyscomOrderFromMeliService::isExplicitBusinessRejection($o->syscom_order_raw)
                ) {
                    $forbidden = array_values(array_filter([
                        (string) ($o->order_id ?? ''),
                        (string) ($o->shipping_id ?? ''),
                        (string) ($o->pack_id ?? ''),
                    ], static fn (string $v): bool => trim($v) !== ''));

                    $extracted = SyscomOrderFromMeliService::extractFolioFromSyscomResponse(
                        $o->syscom_order_raw,
                        'ML-' . $o->order_id,
                        $forbidden,
                    );
                    if ($extracted) {
                        $o->syscom_order_folio = $extracted;
                        $o->syscom_order_synced_at = $o->syscom_order_synced_at ?? now();
                        if ($o->syscom_order_error && str_contains($o->syscom_order_error, 'no devolvió folio')) {
                            $o->syscom_order_error = null;
                        }
                        if ($service->hasReliabilityColumns($o)) {
                            $o->syscom_order_error_code = null;
                            $o->syscom_order_next_retry_at = null;
                        }
                        $o->save();
                    }
                }

                $isAmbiguous = $service->hasAmbiguousError($o);
                $isOutOfStock = $service->hasOutOfStockError($o);

                return [
                    'id' => $o->id,
                    'order_id' => (string) $o->order_id,
                    'referencia_ml' => 'ML-' . $o->order_id,
                    'status' => $o->status,
                    'meli_account_id' => $o->meli_account_id,
                    'syscom_order_folio' => (string) ($o->syscom_order_folio ?? ''),
                    'syscom_order_synced_at' => $o->syscom_order_synced_at?->format('d/m/Y H:i'),
                    'syscom_order_error' => (string) ($o->syscom_order_error ?? ''),
                    'syscom_order_error_code' => (string) ($o->syscom_order_error_code ?? ''),
                    'syscom_order_attempt_count' => (int) ($o->syscom_order_attempt_count ?? 0),
                    'syscom_order_next_retry_at' => $o->syscom_order_next_retry_at?->format('d/m/Y H:i'),
                    'syscom_order_attempts' => is_array($o->syscom_order_attempts) ? $o->syscom_order_attempts : [],
                    'is_ambiguous' => $isAmbiguous,
                    'is_out_of_stock' => $isOutOfStock,
                    'can_safe_retry' => $service->canSafelyManualRetry($o),
                    'ml_cancelled' => $mlCancelled,
                    'syscom_cancelled' => $syscomCancelled,
                    'syscom_order_cancelled_at' => $o->syscom_order_cancelled_at?->format('d/m/Y H:i'),
                    'syscom_order_cancel_error' => $syscomCancelled
                        ? null
                        : ($mlCancelled ? (string) ($o->syscom_order_cancel_error ?? '') : null),
                    'has_raw' => ! empty($o->syscom_order_raw),
                    'syscom_order_raw' => $o->syscom_order_raw,
                ];
            });

        return Inertia::render('Syscom/Orders', [
            'orders' => $orders,
            'alertOrders' => $alertOrders,
            'filters' => [
                'search' => $search,
                'status' => $statusFilter,
                'date' => $dateFilter,
            ],
            'stats' => [
                'syncOkToday' => $syscomSyncOkToday,
                'syncSkipToday' => $syscomSyncSkipToday,
                'syncErrToday' => $syscomSyncErrToday,
                'totalFolios' => $totalFolios,
                'paidUnpurchasedAlerts' => $paidUnpurchasedAlerts,
                'paidOutOfStockAlerts' => $paidOutOfStockAlerts,
                'paidAmbiguousAlerts' => $paidAmbiguousAlerts,
            ],
        ]);
    }

    /**
     * Permite asignar o editar manualmente el folio SYSCOM de un pedido.
     */
    public function updateFolio(Request $request, MeliOrder $order, SyscomOrderFromMeliService $service): JsonResponse
    {
        $validated = $request->validate([
            'syscom_order_folio' => ['required', 'string', 'max:100'],
        ]);

        $newFolio = trim($validated['syscom_order_folio']);
        $forbidden = array_values(array_filter([
            (string) ($order->order_id ?? ''),
            (string) ($order->shipping_id ?? ''),
            (string) ($order->pack_id ?? ''),
        ], static fn (string $v): bool => trim($v) !== ''));

        if (! SyscomOrderFromMeliService::isValidSyscomFolioCandidate($newFolio, 'ML-' . $order->order_id, null, $forbidden)) {
            return response()->json([
                'success' => false,
                'error' => 'El valor ingresado no corresponde a un folio SYSCOM válido (no puede ser ML-*, MLM*, SYSCOM-* ni un identificador ajeno).',
            ], 422);
        }

        $order->syscom_order_folio = $newFolio;
        $order->syscom_order_synced_at = $order->syscom_order_synced_at ?? now();

        if (
            $order->syscom_order_error
            && (
                str_contains($order->syscom_order_error, 'no devolvió folio')
                || $service->hasAmbiguousError($order)
                || $service->hasOutOfStockError($order)
            )
        ) {
            $order->syscom_order_error = null;
        }

        if ($service->hasReliabilityColumns($order)) {
            $order->syscom_order_error_code = null;
            $order->syscom_order_next_retry_at = null;
        }

        $order->save();

        return response()->json([
            'success' => true,
            'message' => "Folio SYSCOM guardado exitosamente: {$newFolio}",
            'syscom_order_folio' => $newFolio,
        ]);
    }

    /**
     * Re-analiza la respuesta cruda de SYSCOM para extraer el folio si no se capturó inicialmente.
     */
    public function extractFolio(MeliOrder $order, SyscomOrderFromMeliService $service): JsonResponse
    {
        if (empty($order->syscom_order_raw)) {
            return response()->json([
                'success' => false,
                'error' => 'No hay respuesta cruda guardada de SYSCOM para este pedido.',
            ], 422);
        }

        if (SyscomOrderFromMeliService::isExplicitBusinessRejection($order->syscom_order_raw)) {
            return response()->json([
                'success' => false,
                'error' => 'La respuesta cruda corresponde a un rechazo explícito de negocio de SYSCOM; no contiene un folio válido.',
                'raw' => $order->syscom_order_raw,
            ], 422);
        }

        $forbidden = array_values(array_filter([
            (string) ($order->order_id ?? ''),
            (string) ($order->shipping_id ?? ''),
            (string) ($order->pack_id ?? ''),
        ], static fn (string $v): bool => trim($v) !== ''));

        $extracted = SyscomOrderFromMeliService::extractFolioFromSyscomResponse(
            $order->syscom_order_raw,
            'ML-' . $order->order_id,
            $forbidden,
        );

        if ($extracted) {
            $order->syscom_order_folio = $extracted;
            $order->syscom_order_synced_at = $order->syscom_order_synced_at ?? now();
            if ($order->syscom_order_error && (str_contains($order->syscom_order_error, 'no devolvió folio') || $service->hasAmbiguousError($order))) {
                $order->syscom_order_error = null;
            }
            if ($service->hasReliabilityColumns($order)) {
                $order->syscom_order_error_code = null;
                $order->syscom_order_next_retry_at = null;
            }
            $order->save();

            return response()->json([
                'success' => true,
                'message' => "¡Folio encontrado y asignado exitosamente!: {$extracted}",
                'syscom_order_folio' => $extracted,
            ]);
        }

        return response()->json([
            'success' => false,
            'error' => 'No se detectó ningún folio en el JSON de SYSCOM. Puedes asignarlo manualmente tras verificar en el portal SYSCOM.',
            'raw' => $order->syscom_order_raw,
        ], 404);
    }

    /**
     * Reintento individual seguro para un pedido rechazado explícitamente.
     * Nunca elimina AMBIGUOUS_MANUAL_VERIFY ni folios existentes.
     */
    public function retrySync(Request $request, MeliOrder $order, SyscomOrderFromMeliService $service): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'error' => 'Se requiere sesión autenticada para ejecutar un reintento.',
            ], 401);
        }

        $result = $service->retryOrderSafely($user, $order);

        if ($result['ok']) {
            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'syscom_order_folio' => $result['folio'] ?? null,
                'raw' => $result['raw'] ?? null,
            ], 200);
        }

        return response()->json([
            'success' => false,
            'code' => $result['code'],
            'error' => $result['message'],
            'syscom_order_folio' => $result['folio'] ?? null,
            'raw' => $result['raw'] ?? null,
        ], $result['http_status']);
    }
}

