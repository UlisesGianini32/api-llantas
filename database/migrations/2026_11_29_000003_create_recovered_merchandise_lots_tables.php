<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('recovered_merchandise_lots')) {
            Schema::create('recovered_merchandise_lots', function (Blueprint $table): void {
                $table->id();
                $table->string('lot_key', 191)->unique();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('return_case_id')->constrained('return_cases')->cascadeOnDelete();
                $table->foreignId('return_case_item_id')->constrained('return_case_items')->cascadeOnDelete();
                $table->foreignId('return_case_item_inspection_id')->nullable()->constrained('return_case_item_inspections', 'id', 'fk_rml_rc_item_insp')->nullOnDelete();

                $table->string('channel', 24)->index();
                $table->string('sku', 120)->nullable()->index();
                $table->foreignId('inventory_product_id')->nullable()->constrained('inventory_products')->nullOnDelete();
                $table->foreignId('llanta_id')->nullable()->constrained('llantas')->nullOnDelete();

                // Disposición y estado físico vs económico
                $table->string('disposition', 40)->index();
                $table->string('status', 32)->default('valued_only')->index();

                // Cantidades físicas (nunca solo unidades comerciales)
                $table->unsignedInteger('quantity_total');
                $table->unsignedInteger('quantity_restocked')->default(0);
                $table->unsignedInteger('quantity_available')->default(0);
                $table->unsignedInteger('quantity_consumed')->default(0);

                // Valoración en centavos enteros (sin sobrescribir el costo maestro del SKU)
                $table->bigInteger('original_unit_cost_cents');
                $table->bigInteger('approved_recoverable_unit_cents');
                $table->bigInteger('impairment_unit_cents')->default(0);
                $table->bigInteger('carrying_value_unit_cents');
                $table->string('currency_id', 8)->default('MXN');
                $table->string('valuation_source', 64)->default('inspection_approved');

                // Vínculo a movimiento real de inventario (y reversión auditada si aplica)
                $table->foreignId('inventory_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();
                $table->foreignId('reversal_movement_id')->nullable()->constrained('inventory_movements')->nullOnDelete();

                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('restocked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('restocked_at')->nullable();
                $table->foreignId('reversed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->string('reason', 255)->nullable();
                $table->text('evidence')->nullable();
                $table->json('meta')->nullable();
                $table->timestamps();

                $table->index(['meli_account_id', 'channel', 'status'], 'rml_account_channel_status_idx');
            });
        }

        if (! Schema::hasTable('recovered_lot_consumptions')) {
            Schema::create('recovered_lot_consumptions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('recovered_merchandise_lot_id')->constrained('recovered_merchandise_lots', 'id', 'fk_rlc_rml')->cascadeOnDelete();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->string('external_sale_ref', 120)->index();
                $table->string('idempotency_key', 191)->unique();

                $table->unsignedInteger('quantity_consumed');
                $table->bigInteger('carrying_cost_unit_cents');
                $table->bigInteger('carrying_cost_total_cents');
                $table->bigInteger('sale_price_total_cents');
                $table->bigInteger('gross_profit_cents');
                $table->string('currency_id', 8)->default('MXN');

                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('consumed_at')->useCurrent()->index();
                $table->string('reason', 255)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recovered_lot_consumptions');
        Schema::dropIfExists('recovered_merchandise_lots');
    }
};
