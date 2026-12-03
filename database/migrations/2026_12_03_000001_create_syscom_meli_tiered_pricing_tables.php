<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('syscom_meli_price_decisions')) {
            Schema::create('syscom_meli_price_decisions', function (Blueprint $table): void {
                $table->id();
                $table->string('decision_uuid', 64)->unique();
                $table->unsignedBigInteger('meli_account_id');
                $table->unsignedBigInteger('user_id');
                $table->string('mlm', 32);
                $table->unsignedBigInteger('syscom_product_id');
                $table->unsignedBigInteger('syscom_producto_id');
                $table->string('price_scope', 16)->default('llanta');
                $table->unsignedTinyInteger('piezas')->default(1);
                $table->decimal('costo_unitario_mxn', 12, 4);
                $table->decimal('costo_total_mxn', 12, 4);
                $table->string('costo_fingerprint', 64);
                $table->decimal('formula_price_mxn', 12, 2);
                $table->decimal('legacy_floor_mxn', 12, 2);
                $table->decimal('approved_price_mxn', 12, 2);
                $table->boolean('approved_free_shipping')->default(true);
                $table->string('tier_key', 32);
                $table->decimal('min_net_profit_mxn', 12, 2);
                $table->decimal('estimated_net_profit_mxn', 12, 2);
                $table->decimal('estimated_recibes_mxn', 12, 2);
                $table->decimal('estimated_taxes_mxn', 12, 2);
                $table->decimal('sale_fee_amount', 12, 2);
                $table->decimal('shipping_cost', 12, 2);
                $table->string('verification_status', 24)->default('VERIFIED');
                $table->string('decision_status', 24)->default('APPROVED');
                $table->longText('evidence_json');
                $table->timestamp('verified_at');
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->index(['meli_account_id', 'mlm', 'decision_status', 'expires_at'], 'syscom_price_dec_lookup_idx');
                $table->index(['user_id', 'mlm', 'decision_status'], 'syscom_price_dec_user_mlm_idx');
            });
        }

        if (! Schema::hasTable('syscom_meli_price_transitions')) {
            Schema::create('syscom_meli_price_transitions', function (Blueprint $table): void {
                $table->id();
                $table->string('operation_id', 64)->unique();
                $table->unsignedBigInteger('decision_id')->nullable();
                $table->unsignedBigInteger('meli_account_id');
                $table->unsignedBigInteger('user_id');
                $table->string('mlm', 32);
                $table->decimal('original_price_mxn', 12, 2);
                $table->boolean('original_free_shipping')->default(true);
                $table->string('original_shipping_mode', 32)->nullable();
                $table->string('original_logistic_type', 32)->nullable();
                $table->string('original_status', 32)->nullable();
                $table->decimal('target_price_mxn', 12, 2);
                $table->boolean('target_free_shipping')->default(true);
                $table->longText('financial_evidence_json');
                $table->string('execution_status', 32)->default('BACKUP_CREATED');
                $table->longText('verification_result_json')->nullable();
                $table->longText('rollback_result_json')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['meli_account_id', 'mlm', 'execution_status'], 'syscom_price_trans_acct_mlm_idx');
                $table->index(['decision_id'], 'syscom_price_trans_dec_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('syscom_meli_price_transitions');
        Schema::dropIfExists('syscom_meli_price_decisions');
    }
};
