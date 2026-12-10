<?php

use App\Support\AutopartesConnectionGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = AutopartesConnectionGuard::CONNECTION_NAME;
        AutopartesConnectionGuard::assertSafeForSchemaChange($conn);

        if (! Schema::connection($conn)->hasTable('automotive_meli_order_return_receipts')) {
            Schema::connection($conn)->create('automotive_meli_order_return_receipts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('automotive_part_id');
                $table->unsignedBigInteger('location_id');
                $table->unsignedBigInteger('meli_account_id');
                $table->string('meli_order_id', 64);
                $table->string('order_item_key', 120);
                $table->string('receipt_key', 120);
                $table->string('return_case_id', 80)->nullable();
                $table->unsignedInteger('quantity');
                $table->unsignedBigInteger('movement_id')->nullable();
                $table->unsignedBigInteger('received_by');
                $table->timestamp('received_at');
                $table->timestamps();

                $table->unique(
                    ['meli_account_id', 'meli_order_id', 'order_item_key', 'receipt_key'],
                    'auto_meli_ret_rec_idempotent_uq'
                );
                $table->index(['order_id', 'received_at'], 'auto_meli_ret_rec_order_idx');
            });
        }

        if (! Schema::connection($conn)->hasTable('automotive_meli_order_sync_failures')) {
            Schema::connection($conn)->create('automotive_meli_order_sync_failures', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('meli_account_id');
                $table->string('seller_id', 64);
                $table->string('meli_order_id', 64);
                $table->string('status', 32)->default('pending_recovery');
                $table->unsignedInteger('attempts')->default(1);
                $table->unsignedInteger('max_attempts')->default(5);
                $table->text('last_error')->nullable();
                $table->timestamp('last_attempted_at')->nullable();
                $table->timestamp('recovered_at')->nullable();
                $table->unsignedBigInteger('recovered_by')->nullable();
                $table->boolean('has_unreserved_paid_alert')->default(true);
                $table->timestamps();

                $table->unique(['meli_account_id', 'meli_order_id'], 'auto_meli_ord_fail_acc_ord_uq');
                $table->index(['status', 'last_attempted_at'], 'auto_meli_ord_fail_status_idx');
            });
        }
    }

    public function down(): void
    {
        $conn = AutopartesConnectionGuard::CONNECTION_NAME;
        AutopartesConnectionGuard::assertSafeForSchemaChange($conn);

        Schema::connection($conn)->dropIfExists('automotive_meli_order_sync_failures');
        Schema::connection($conn)->dropIfExists('automotive_meli_order_return_receipts');
    }
};
