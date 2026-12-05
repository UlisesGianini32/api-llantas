<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_rules')) {
            Schema::create('commission_rules', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('beneficiary_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('channel', 24)->index(); // syscom | llantas
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();

                // Porcentaje exacto en puntos base (bps): 1000 = 10.00%, 1250 = 12.50%, 0 = 0.00%
                $table->unsignedInteger('rate_bps');
                $table->date('effective_from')->index();
                $table->date('effective_to')->nullable()->index();

                $table->string('calculation_base', 48)->default('operating_profit_reconciled');
                $table->json('policy_config')->nullable();
                $table->string('status', 24)->default('draft')->index(); // draft | authorized | inactive
                $table->unsignedInteger('version')->default(1);

                $table->foreignId('authorized_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('authorized_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['beneficiary_user_id', 'channel', 'status'], 'cr_benef_channel_status_idx');
            });
        }

        if (! Schema::hasTable('monthly_closes')) {
            Schema::create('monthly_closes', function (Blueprint $table): void {
                $table->id();
                $table->string('close_key', 191)->unique();
                $table->string('period_ym', 7)->index(); // YYYY-MM
                $table->string('accounting_timezone', 64)->default('America/Hermosillo');
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();
                $table->string('channel', 24)->index(); // syscom | llantas | consolidated
                $table->foreignId('commission_rule_id')->nullable()->constrained('commission_rules')->nullOnDelete();
                $table->unsignedInteger('rule_version')->default(1);

                // Máquina de estados: borrador | pendiente_evidencia | listo_revision | aprobado | liquidado | anulado
                $table->string('status', 32)->default('borrador')->index();
                $table->string('currency_id', 8)->default('MXN');

                $table->unsignedInteger('total_orders_count')->default(0);
                $table->unsignedInteger('included_orders_count')->default(0);
                $table->unsignedInteger('excluded_orders_count')->default(0);
                $table->decimal('coverage_pct', 5, 2)->default(0);

                // Importes en centavos enteros
                $table->bigInteger('original_sales_cents')->default(0);
                $table->bigInteger('confirmed_refunds_cents')->default(0);
                $table->bigInteger('reconciled_profit_cents')->default(0);
                $table->bigInteger('reconciled_losses_cents')->default(0);
                $table->bigInteger('pending_sales_cents')->default(0);
                $table->bigInteger('eligible_base_cents')->default(0);
                $table->bigInteger('prior_carryforward_cents')->default(0);
                $table->unsignedInteger('rate_bps')->default(0);
                $table->bigInteger('calculated_commission_cents')->default(0);
                $table->bigInteger('prior_period_adjustments_cents')->default(0);
                $table->bigInteger('authorized_commission_cents')->default(0);
                $table->bigInteger('paid_commission_cents')->default(0);

                $table->string('calculation_version', 32)->default('v4.0');
                $table->json('policy_snapshot')->nullable();
                $table->json('summary_snapshot')->nullable();

                $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('generated_at')->nullable();
                $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('voided_at')->nullable();
                $table->string('void_reason', 255)->nullable();
                $table->timestamps();

                $table->index(['period_ym', 'channel', 'status'], 'mc_period_channel_status_idx');
            });
        }

        if (! Schema::hasTable('monthly_close_items')) {
            Schema::create('monthly_close_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('monthly_close_id')->constrained('monthly_closes')->cascadeOnDelete();
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->string('order_id', 64)->index();
                $table->string('channel', 24);
                $table->string('inclusion_status', 32)->index(); // included | excluded_pending
                $table->json('exclusion_reasons')->nullable();
                $table->string('quality_state', 48);

                $table->bigInteger('original_sale_cents')->default(0);
                $table->bigInteger('buyer_refund_confirmed_cents')->nullable();
                $table->bigInteger('acquisition_cost_cents')->nullable();
                $table->bigInteger('ml_commission_net_cents')->nullable();
                $table->bigInteger('ml_logistic_net_cents')->nullable();
                $table->bigInteger('provider_recoveries_cents')->default(0);
                $table->bigInteger('recoverable_asset_cents')->nullable();
                $table->bigInteger('internal_expenses_cents')->default(0);
                $table->bigInteger('operating_profit_reconciled_cents')->nullable();
                $table->bigInteger('reconciled_cashflow_cents')->nullable();
                $table->json('snapshot_payload')->nullable();
                $table->timestamps();

                $table->unique(['monthly_close_id', 'order_id'], 'mci_close_order_unique');
            });
        }

        if (! Schema::hasTable('monthly_close_adjustments')) {
            Schema::create('monthly_close_adjustments', function (Blueprint $table): void {
                $table->id();
                $table->string('adjustment_key', 191)->unique();
                $table->foreignId('origin_monthly_close_id')->nullable()->constrained('monthly_closes')->nullOnDelete();
                $table->foreignId('applied_monthly_close_id')->nullable()->constrained('monthly_closes')->nullOnDelete();
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->string('order_id', 64)->index();
                $table->string('channel', 24)->index();
                $table->string('origin_period_ym', 7)->index();
                $table->string('recognition_period_ym', 7)->index();
                $table->string('adjustment_type', 40)->index();

                $table->bigInteger('delta_profit_cents');
                $table->bigInteger('commission_delta_cents')->default(0);
                $table->string('currency_id', 8)->default('MXN');
                $table->string('status', 24)->default('pending_review')->index(); // pending_review | applied | voided
                $table->string('reason', 255);

                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('commission_settlements')) {
            Schema::create('commission_settlements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('monthly_close_id')->unique()->constrained('monthly_closes')->cascadeOnDelete();
                $table->foreignId('beneficiary_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();
                $table->string('channel', 24)->index();
                $table->string('period_ym', 7)->index();
                $table->string('status', 32)->default('authorized')->index(); // authorized | partially_paid | paid | voided

                $table->bigInteger('authorized_amount_cents')->default(0);
                $table->bigInteger('paid_amount_cents')->default(0);
                $table->bigInteger('remaining_amount_cents')->default(0);
                $table->string('currency_id', 8)->default('MXN');

                $table->foreignId('authorized_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('authorized_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('commission_payments')) {
            Schema::create('commission_payments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('commission_settlement_id')->constrained('commission_settlements')->cascadeOnDelete();
                $table->string('idempotency_key', 191)->unique();
                $table->bigInteger('amount_cents');
                $table->string('currency_id', 8)->default('MXN');
                $table->date('payment_date')->index();
                $table->string('reference', 120);
                $table->string('payment_method', 40)->default('transferencia');
                $table->string('receipt_path', 255)->nullable();
                $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_payments');
        Schema::dropIfExists('commission_settlements');
        Schema::dropIfExists('monthly_close_adjustments');
        Schema::dropIfExists('monthly_close_items');
        Schema::dropIfExists('monthly_closes');
        Schema::dropIfExists('commission_rules');
    }
};
