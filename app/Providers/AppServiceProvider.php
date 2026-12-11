<?php

namespace App\Providers;

use App\Models\PurchaseOrder;
use App\Policies\PurchaseOrderPolicy;
use App\Services\TelegramAlertService;
use App\Support\AutopartesFailedJobProvider;
use App\Support\PilotDatabaseGuard;
use App\Support\StagingExternalHttpGuard;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            \App\Contracts\Profitability\MercadoPagoReportImporterContract::class,
            \App\Services\Profitability\MercadoPagoReportImporterService::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);

        $this->registerProfitabilityCacheInvalidation();

        PilotDatabaseGuard::enforceIfConfigured();

        $this->app->extend('queue.failer', function ($defaultFailer, $app) {
            return new AutopartesFailedJobProvider($defaultFailer, $app['db']);
        });

        if (StagingExternalHttpGuard::shouldBlock() && ! app()->runningUnitTests()) {
            Http::preventStrayRequests();
        }

        Queue::failing(function (JobFailed $event): void {
            if (StagingExternalHttpGuard::shouldBlock()) {
                return;
            }

            if ($event->job->resolveName() === \App\Jobs\ProcessAutomotiveImport::class) {
                // Import failures are reviewed locally; never alert through an external integration.
                return;
            }

            /** @var TelegramAlertService $alerts */
            $alerts = app(TelegramAlertService::class);

            $ex = $event->exception;
            $alerts->notifyQueueFailure(
                connection: (string) $event->connectionName,
                queue: (string) ($event->job->getQueue() ?: 'default'),
                jobName: (string) $event->job->resolveName(),
                exceptionMessage: $ex?->getMessage(),
                exceptionClass: $ex !== null ? $ex::class : null
            );
        });
    }

    /**
     * Invalida la caché de métricas de Rentabilidad y Comisiones ante cambios relevantes
     * de órdenes, ledger, costos, perfiles fiscales, devoluciones o cierres mensuales.
     */
    private function registerProfitabilityCacheInvalidation(): void
    {
        $invalidate = static function (object $model): void {
            $accountId = null;
            if (isset($model->meli_account_id) && is_numeric($model->meli_account_id)) {
                $accountId = (int) $model->meli_account_id;
            }
            app(\App\Services\Profitability\ProfitabilityCacheService::class)->invalidate($accountId);
        };

        foreach ([
            \App\Models\MeliOrder::class,
            \App\Models\MeliOrderItem::class,
            \App\Models\MeliClaim::class,
            \App\Models\MeliOrderFinancialReconciliation::class,
            \App\Models\FinancialSourceEvent::class,
            \App\Models\MpReportImport::class,
            \App\Models\ReturnCase::class,
            \App\Models\ReturnCaseItem::class,
            \App\Models\ReturnCaseMovement::class,
            \App\Models\ReturnCaseItemInspection::class,
            \App\Models\MonthlyClose::class,
            \App\Models\MonthlyCloseAdjustment::class,
            \App\Models\CommissionRule::class,
            \App\Models\MeliAccountTaxProfile::class,
            \App\Models\Llanta::class,
            \App\Models\LlantaSkuAlias::class,
            \App\Models\ProductoCompuesto::class,
            \App\Models\SyscomProduct::class,
            \App\Models\MeliPublication::class,
            \App\Models\SyscomMeliQueue::class,
        ] as $modelClass) {
            if (class_exists($modelClass)) {
                $modelClass::saved($invalidate);
                $modelClass::deleted($invalidate);
            }
        }
    }
}
