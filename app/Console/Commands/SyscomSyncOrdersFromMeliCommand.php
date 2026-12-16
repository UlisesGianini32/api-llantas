<?php

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\User;
use App\Services\SyscomOrderFromMeliService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SyscomSyncOrdersFromMeliCommand extends Command
{
    protected $signature = 'syscom:sync-orders-from-ml
                            {--user_id= : Usuario ML a usar (default: usuario de la cuenta de la orden o primero con access_token)}
                            {--account= : Filtra por ID local de cuenta ML (meli_account_id)}
                            {--since= : Fecha ISO-8601 mínima de vigencia (sobrescribe SYSCOM_ORDERS_FROM_MELI_SYNC_AFTER)}
                            {--max-age-hours= : Antigüedad máxima en horas (sobrescribe SYSCOM_ORDERS_FROM_MELI_MAX_AGE_HOURS)}
                            {--order_id= : Procesa solo esta orden ML específica}
                            {--dry-run : Lista las órdenes elegibles sin llamar a SYSCOM}
                            {--max=100 : Máximo de órdenes a procesar}';

    protected $description = 'Crea pedidos SYSCOM para órdenes ML paid vigentes y asociadas a su cuenta vendedora';

    public function handle(SyscomOrderFromMeliService $service): int
    {
        $explicitUserId = (int) ($this->option('user_id') ?: 0);
        $accountOption = (int) ($this->option('account') ?: 0);
        $onlyOrderId = trim((string) ($this->option('order_id') ?: ''));
        $isDryRun = (bool) $this->option('dry-run');
        $max = max(1, (int) ($this->option('max') ?: 100));

        $sinceRaw = trim((string) ($this->option('since') ?: ''));
        $syncAfter = $sinceRaw !== ''
            ? $service->configuredSyncAfter($sinceRaw)
            : $service->configuredSyncAfter();

        if ($sinceRaw !== '' && ! $syncAfter) {
            $this->error("La opción --since='{$sinceRaw}' no es una fecha ISO-8601 válida.");

            return self::INVALID;
        }

        $maxAgeOption = $this->option('max-age-hours');
        $maxAgeHours = ($maxAgeOption !== null && $maxAgeOption !== '')
            ? max(0, (int) $maxAgeOption)
            : max(0, (int) config('syscom.orders_from_meli.max_order_age_hours', 72));

        $explicitUser = null;
        if ($explicitUserId > 0) {
            $explicitUser = User::query()->find($explicitUserId);
            if (! $explicitUser || ! $explicitUser->access_token) {
                $this->error("No se encontró el usuario --user_id={$explicitUserId} con access_token válido.");

                return self::FAILURE;
            }
        }

        $allowedAccountIds = array_values(array_filter(
            array_map('intval', (array) config('syscom.orders_from_meli.allowed_meli_account_ids', [])),
            static fn (int $id): bool => $id > 0,
        ));
        $requireAccount = (bool) config('syscom.orders_from_meli.require_meli_account', true);

        $hasReliabilityColumns = $service->hasReliabilityColumns();
        $maxAutoAttempts = max(1, (int) config('syscom.orders_from_meli.max_auto_attempts', 3));

        $query = MeliOrder::query()
            ->with(['items', 'meliAccount.user'])
            ->whereRaw("LOWER(COALESCE(status, '')) = 'paid'")
            ->whereNull('syscom_order_synced_at')
            ->where(function ($q): void {
                $q->whereNull('syscom_order_folio')
                    ->orWhere('syscom_order_folio', '');
            })
            ->where(function ($q): void {
                $q->whereNull('syscom_order_error')
                    ->orWhere(function ($nested): void {
                        $nested->where('syscom_order_error', 'not like', SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX . '%')
                            ->where('syscom_order_error', 'not like', SyscomOrderFromMeliService::MANUAL_HOLD_ERROR_PREFIX . '%')
                            ->where('syscom_order_error', 'not like', SyscomOrderFromMeliService::SKIP_NO_ITEMS_PREFIX . '%');
                    });
            });

        if ($hasReliabilityColumns && $onlyOrderId === '') {
            $query->where(function ($q): void {
                $q->whereNull('syscom_order_error_code')
                    ->orWhereNotIn('syscom_order_error_code', [
                        SyscomOrderFromMeliService::CODE_AMBIGUOUS,
                        SyscomOrderFromMeliService::CODE_MANUAL_HOLD,
                        SyscomOrderFromMeliService::CODE_SKIP_NO_ITEMS,
                    ]);
            })->where(function ($q) use ($maxAutoAttempts): void {
                $q->whereNull('syscom_order_attempt_count')
                    ->orWhere('syscom_order_attempt_count', '<', $maxAutoAttempts);
            })->where(function ($q): void {
                $q->whereNull('syscom_order_next_retry_at')
                    ->orWhere('syscom_order_next_retry_at', '<=', now());
            });
        }

        if ($requireAccount) {
            $query->whereNotNull('meli_account_id')
                ->where('meli_account_id', '>', 0);
        }

        if ($accountOption > 0) {
            $query->where('meli_account_id', $accountOption);
        }

        if ($allowedAccountIds !== []) {
            $query->whereIn('meli_account_id', $allowedAccountIds);
        }

        if ($onlyOrderId !== '') {
            $query->where('order_id', $onlyOrderId);
        } else {
            // Pre-filtro conservador en SQL para no escanear históricos completos;
            // la vigencia exacta (raw.date_created vs created_at) se valida por orden.
            $lowerBound = $this->computeSqlLowerBound($syncAfter, $maxAgeHours);
            if ($lowerBound !== null) {
                $query->where('created_at', '>=', $lowerBound->subDay());
            }
        }

        // Priorizar órdenes más recientes primero (nunca reprocesar backlog antiguo en orden ascendente).
        $candidates = $query
            ->orderByDesc('id')
            ->limit($max)
            ->get();

        if ($candidates->isEmpty()) {
            $this->line('No hay órdenes paid vigentes pendientes de enviar a SYSCOM.');

            return self::SUCCESS;
        }

        $ok = 0;
        $err = 0;
        $skip = 0;
        $filtered = 0;

        foreach ($candidates as $order) {
            if (! $service->isAccountEligible($order, $accountOption > 0 ? $accountOption : null)) {
                $filtered++;
                $this->line("OMIT ML {$order->order_id}: cuenta ML no elegible");

                continue;
            }

            if ($onlyOrderId === '' && ! $service->isWithinAutomaticWindow($order, $syncAfter, $maxAgeHours)) {
                $filtered++;
                $this->line("OMIT ML {$order->order_id}: fuera de ventana temporal vigente");

                continue;
            }

            if ($service->hasAmbiguousError($order) || $service->hasManualHold($order)) {
                $filtered++;
                $this->warn("HOLD ML {$order->order_id}: requiere verificación manual previa en SYSCOM o está en MANUAL_HOLD");

                continue;
            }

            if ($onlyOrderId === '' && ! $service->canAutoRetry($order)) {
                $filtered++;
                $this->line("OMIT ML {$order->order_id}: en espera de backoff o límite de reintentos automáticos alcanzado");

                continue;
            }

            $resolvedUser = $this->resolveUserForOrder($order, $explicitUser);
            if (! $resolvedUser) {
                $filtered++;
                $this->warn(sprintf(
                    'OMIT ML %s: cuenta ML %s sin usuario asociado válido (se evita fallback silencioso a otro usuario)',
                    $order->order_id,
                    (string) ($order->meli_account_id ?? 'NULL'),
                ));

                continue;
            }

            if ($isDryRun) {
                $this->line(sprintf(
                    'DRY-RUN ML %s | cuenta=%s | fecha=%s | user=%d',
                    $order->order_id,
                    (string) ($order->meli_account_id ?? 'N/A'),
                    $service->resolveOrderCreatedAt($order)?->toIso8601String() ?? 'N/A',
                    $resolvedUser->id,
                ));

                continue;
            }

            $service->syncIfEligible($resolvedUser, $order, bypassTemporalWindow: $onlyOrderId !== '');
            $order->refresh();

            if ($service->hasConfirmedPurchase($order)) {
                $ok++;
                $this->line("OK  ML {$order->order_id} -> SYSCOM {$order->syscom_order_folio}");
            } elseif (str_starts_with((string) $order->syscom_order_error, SyscomOrderFromMeliService::SKIP_NO_ITEMS_PREFIX)) {
                $skip++;
                $this->line("SKIP ML {$order->order_id}: no corresponde a publicación SYSCOM");
            } else {
                $err++;
                $this->warn("ERR ML {$order->order_id}: " . (string) $order->syscom_order_error);
            }
        }

        $this->info("Evaluadas: {$candidates->count()} | OK: {$ok} | SKIP: {$skip} | Omitidas: {$filtered} | Error: {$err}");

        return self::SUCCESS;
    }

    private function computeSqlLowerBound(?CarbonImmutable $syncAfter, int $maxAgeHours): ?CarbonImmutable
    {
        $rolling = $maxAgeHours > 0 ? CarbonImmutable::now()->subHours($maxAgeHours) : null;

        if ($syncAfter !== null && $rolling !== null) {
            return $syncAfter->gt($rolling) ? $syncAfter : $rolling;
        }

        return $syncAfter ?? $rolling;
    }

    private function resolveUserForOrder(MeliOrder $order, ?User $explicitUser): ?User
    {
        if ($explicitUser !== null) {
            return $explicitUser;
        }

        if (! $order->meli_account_id) {
            return null;
        }

        $account = $order->relationLoaded('meliAccount')
            ? $order->meliAccount
            : MeliAccount::query()->with('user')->find($order->meli_account_id);

        if (! $account || ! $account->user) {
            return null;
        }

        return $account->user;
    }
}
