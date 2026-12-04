<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('financial_source_events')) {
            Schema::create('financial_source_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->string('order_id', 64)->nullable()->index();
                $table->string('pack_id', 64)->nullable()->index();
                $table->string('shipping_id', 64)->nullable()->index();
                $table->string('claim_id', 64)->nullable()->index();
                $table->string('payment_id', 64)->nullable()->index();

                $table->string('source', 40)->index();
                $table->string('external_event_id', 160);
                $table->string('idempotency_key', 191)->unique();

                $table->string('event_role', 24)->default('authoritative')->index();
                $table->string('event_category', 40)->index();
                $table->string('movement_type', 40)->index();
                $table->string('movement_subtype', 64)->nullable()->index();

                $table->bigInteger('amount_cents')->default(0);
                $table->bigInteger('raw_amount_cents')->default(0);
                $table->string('currency_id', 8)->nullable();
                $table->string('currency_source', 40)->nullable();

                $table->timestamp('event_date')->nullable()->index();
                $table->string('accounting_period', 7)->nullable()->index();
                $table->timestamp('observed_at')->useCurrent()->index();

                $table->string('reconciliation_status', 32)->default('observed')->index();
                $table->unsignedInteger('revision_number')->default(1);
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['meli_account_id', 'order_id', 'source'], 'fse_account_order_source_idx');
                $table->index(['meli_account_id', 'shipping_id', 'source'], 'fse_account_shipping_source_idx');
            });
        }

        if (! Schema::hasTable('financial_reconciliation_links')) {
            Schema::create('financial_reconciliation_links', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->foreignId('informative_event_id')->constrained('financial_source_events')->cascadeOnDelete();
                $table->foreignId('authoritative_event_id')->constrained('financial_source_events')->cascadeOnDelete();
                $table->string('link_type', 40)->index();
                $table->bigInteger('reconciled_amount_cents')->default(0);
                $table->string('notes', 255)->nullable();
                $table->timestamp('reconciled_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['informative_event_id', 'authoritative_event_id', 'link_type'],
                    'frl_inf_auth_type_unique'
                );
            });
        }

        if (! Schema::hasTable('meli_order_financial_reconciliations')) {
            Schema::create('meli_order_financial_reconciliations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('meli_order_id')->unique()->constrained('meli_orders')->cascadeOnDelete();
                $table->string('order_id', 64)->index();

                $table->string('reconciliation_status', 40)->default('pending')->index();
                $table->string('return_status', 40)->nullable()->index();
                $table->string('money_status', 40)->nullable();

                $table->bigInteger('commission_original_cents')->nullable();
                $table->bigInteger('commission_bonus_cents')->nullable();
                $table->bigInteger('commission_net_cents')->nullable();

                $table->bigInteger('shipping_outbound_cents')->nullable();
                $table->bigInteger('shipping_bonus_cents')->nullable();
                $table->bigInteger('shipping_return_informed_cents')->nullable();
                $table->bigInteger('shipping_return_reconciled_cents')->nullable();

                $table->bigInteger('tax_iva_original_cents')->nullable();
                $table->bigInteger('tax_iva_refunded_cents')->nullable();
                $table->bigInteger('tax_isr_original_cents')->nullable();
                $table->bigInteger('tax_isr_refunded_cents')->nullable();

                $table->unsignedInteger('unclassified_events_count')->default(0);
                $table->boolean('has_cross_month_adjustments')->default(false);
                $table->boolean('has_incomplete_source_data')->default(false);
                $table->timestamp('last_synced_at')->nullable()->index();
                $table->json('summary_meta')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('financial_sync_runs')) {
            Schema::create('financial_sync_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('meli_account_id')->nullable()->constrained('meli_accounts')->nullOnDelete();
                $table->string('status', 32)->default('running')->index();
                $table->boolean('dry_run')->default(false);
                $table->unsignedInteger('orders_selected')->default(0);
                $table->unsignedInteger('orders_processed')->default(0);
                $table->unsignedInteger('events_created')->default(0);
                $table->unsignedInteger('events_skipped_idempotent')->default(0);
                $table->unsignedInteger('links_created')->default(0);
                $table->unsignedInteger('http_requests_count')->default(0);
                $table->unsignedInteger('http_206_count')->default(0);
                $table->unsignedInteger('http_429_count')->default(0);
                $table->unsignedInteger('errors_count')->default(0);
                $table->json('options')->nullable();
                $table->json('notes')->nullable();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_sync_runs');
        Schema::dropIfExists('meli_order_financial_reconciliations');
        Schema::dropIfExists('financial_reconciliation_links');
        Schema::dropIfExists('financial_source_events');
    }
};
