<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meli_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('meli_orders', 'syscom_order_error_code')) {
                $table->string('syscom_order_error_code', 64)
                    ->nullable()
                    ->after('syscom_order_error')
                    ->index('meli_orders_syscom_error_code_idx');
            }

            if (! Schema::hasColumn('meli_orders', 'syscom_order_attempt_count')) {
                $table->unsignedSmallInteger('syscom_order_attempt_count')
                    ->default(0)
                    ->after('syscom_order_error_code');
            }

            if (! Schema::hasColumn('meli_orders', 'syscom_order_last_attempt_at')) {
                $table->timestamp('syscom_order_last_attempt_at')
                    ->nullable()
                    ->after('syscom_order_attempt_count');
            }

            if (! Schema::hasColumn('meli_orders', 'syscom_order_next_retry_at')) {
                $table->timestamp('syscom_order_next_retry_at')
                    ->nullable()
                    ->after('syscom_order_last_attempt_at')
                    ->index('meli_orders_syscom_next_retry_idx');
            }

            if (! Schema::hasColumn('meli_orders', 'syscom_order_attempts')) {
                $table->json('syscom_order_attempts')
                    ->nullable()
                    ->after('syscom_order_raw');
            }
        });
    }

    public function down(): void
    {
        Schema::table('meli_orders', function (Blueprint $table) {
            if (Schema::hasColumn('meli_orders', 'syscom_order_attempts')) {
                $table->dropColumn('syscom_order_attempts');
            }

            if (Schema::hasColumn('meli_orders', 'syscom_order_next_retry_at')) {
                $table->dropIndex('meli_orders_syscom_next_retry_idx');
                $table->dropColumn('syscom_order_next_retry_at');
            }

            if (Schema::hasColumn('meli_orders', 'syscom_order_last_attempt_at')) {
                $table->dropColumn('syscom_order_last_attempt_at');
            }

            if (Schema::hasColumn('meli_orders', 'syscom_order_attempt_count')) {
                $table->dropColumn('syscom_order_attempt_count');
            }

            if (Schema::hasColumn('meli_orders', 'syscom_order_error_code')) {
                $table->dropIndex('meli_orders_syscom_error_code_idx');
                $table->dropColumn('syscom_order_error_code');
            }
        });
    }
};
