<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('return_cases')) {
            Schema::create('return_cases', function (Blueprint $table): void {
                $table->id();
                $table->string('case_key', 191)->unique();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('meli_order_id')->constrained('meli_orders')->cascadeOnDelete();
                $table->string('order_id', 64)->index();
                $table->string('claim_id', 64)->nullable()->index();
                $table->string('return_id', 64)->nullable()->index();
                $table->string('channel', 24)->index();

                // Estados separados: máquina principal + logístico + financiero ML + inspección
                $table->string('status', 48)->default('pendiente_devolucion')->index();
                $table->string('ml_financial_status', 40)->default('pending')->index();
                $table->string('logistic_status', 40)->default('pending_return')->index();
                $table->string('inspection_status', 40)->default('pending_inspection')->index();

                $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();

                // Gestión específica Syscom (RMA / proveedor)
                $table->string('syscom_rma_folio', 64)->nullable()->index();
                $table->string('syscom_request_status', 40)->nullable();
                $table->timestamp('syscom_requested_at')->nullable();
                $table->timestamp('syscom_shipped_at')->nullable();
                $table->timestamp('syscom_resolved_at')->nullable();
                $table->string('syscom_credit_note_folio', 64)->nullable();

                // Fechas clave y notas internas
                $table->timestamp('received_at')->nullable();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamp('reconciled_at')->nullable();
                $table->text('internal_notes')->nullable();

                $table->unsignedInteger('version')->default(1);
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['meli_account_id', 'channel', 'status'], 'rc_account_channel_status_idx');
            });
        }

        if (! Schema::hasTable('return_case_items')) {
            Schema::create('return_case_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('return_case_id')->constrained('return_cases')->cascadeOnDelete();
                $table->foreignId('meli_order_item_id')->nullable()->constrained('meli_order_items')->nullOnDelete();
                $table->string('item_key', 191);
                $table->string('item_id', 64)->nullable();
                $table->string('sku', 120)->nullable()->index();
                $table->string('title', 255)->nullable();

                // Unidades comerciales vs físicas (individual, par=2, juego4=4, kit)
                $table->string('compound_type', 24)->default('individual');
                $table->unsignedInteger('units_per_commercial_qty')->default(1);
                $table->unsignedInteger('commercial_qty_sold')->default(1);
                $table->unsignedInteger('physical_qty_sold')->default(1);
                $table->unsignedInteger('qty_claimed')->default(0);
                $table->unsignedInteger('qty_authorized')->default(0);
                $table->unsignedInteger('qty_shipped_back')->default(0);
                $table->unsignedInteger('qty_received_physical')->default(0);

                // Costo histórico de adquisición y trazabilidad
                $table->bigInteger('unit_acquisition_cost_cents')->nullable();
                $table->bigInteger('total_acquisition_cost_cents')->nullable();
                $table->string('cost_source', 64)->default('unknown');
                $table->boolean('cost_has_historical_evidence')->default(false);

                // Inspección física y valor recuperable (Llantas y Syscom rechazado)
                $table->string('physical_condition', 40)->default('pendiente_inspeccion');
                $table->bigInteger('recoverable_value_cents')->nullable();
                $table->text('inspection_evidence')->nullable();
                $table->string('disposition', 64)->nullable();

                $table->json('meta')->nullable();
                $table->timestamps();

                $table->unique(['return_case_id', 'item_key'], 'rci_case_item_unique');
            });
        }

        if (! Schema::hasTable('return_case_movements')) {
            Schema::create('return_case_movements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('return_case_id')->constrained('return_cases')->cascadeOnDelete();
                $table->foreignId('return_case_item_id')->nullable()->constrained('return_case_items')->nullOnDelete();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->string('idempotency_key', 191)->unique();

                $table->string('movement_type', 40)->index();
                $table->string('direction', 16);
                $table->bigInteger('amount_cents');
                $table->string('currency_id', 8)->default('MXN');
                $table->boolean('included_in_net_refund')->default(false);
                $table->string('recovery_group_key', 80)->nullable()->index();
                $table->string('settlement_status', 32)->default('applied')->index();
                $table->string('reference_folio', 80)->nullable();
                $table->string('reason', 255);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('occurred_at')->useCurrent()->index();
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['return_case_id', 'movement_type'], 'rcm_case_type_idx');
            });
        }

        if (! Schema::hasTable('return_case_item_inspections')) {
            Schema::create('return_case_item_inspections', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('return_case_id')->constrained('return_cases')->cascadeOnDelete();
                $table->foreignId('return_case_item_id')->constrained('return_case_items')->cascadeOnDelete();
                $table->unsignedInteger('quantity');
                $table->string('physical_condition', 40)->index();
                $table->bigInteger('unit_recoverable_value_cents')->nullable();
                $table->bigInteger('total_recoverable_value_cents')->nullable();
                $table->string('disposition', 64)->nullable();
                $table->text('inspection_evidence')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('inspected_at')->nullable();
                $table->timestamps();

                $table->index(['return_case_item_id', 'physical_condition'], 'rcii_item_cond_idx');
            });
        }

        if (! Schema::hasTable('return_case_audits')) {
            Schema::create('return_case_audits', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('return_case_id')->constrained('return_cases')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 64)->index();
                $table->string('field', 64)->nullable();
                $table->json('old_values')->nullable();
                $table->json('new_values')->nullable();
                $table->string('reason', 255)->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('return_case_audits');
        Schema::dropIfExists('return_case_item_inspections');
        Schema::dropIfExists('return_case_movements');
        Schema::dropIfExists('return_case_items');
        Schema::dropIfExists('return_cases');
    }
};
