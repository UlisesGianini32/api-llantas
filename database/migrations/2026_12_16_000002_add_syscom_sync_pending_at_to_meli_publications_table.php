<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meli_publications', function (Blueprint $table) {
            if (! Schema::hasColumn('meli_publications', 'syscom_sync_pending_at')) {
                $table->timestamp('syscom_sync_pending_at')
                    ->nullable()
                    ->after('last_sync_at')
                    ->index('meli_pub_syscom_sync_pending_idx');
            }

            if (! Schema::hasColumn('meli_publications', 'syscom_sync_version')) {
                $table->unsignedBigInteger('syscom_sync_version')
                    ->default(0)
                    ->after('syscom_sync_pending_at');
            }

            if (! Schema::hasColumn('meli_publications', 'syscom_stock_applied_at')) {
                $table->timestamp('syscom_stock_applied_at')
                    ->nullable()
                    ->after('syscom_sync_version');
            }
        });
    }

    public function down(): void
    {
        Schema::table('meli_publications', function (Blueprint $table) {
            if (Schema::hasColumn('meli_publications', 'syscom_stock_applied_at')) {
                $table->dropColumn('syscom_stock_applied_at');
            }

            if (Schema::hasColumn('meli_publications', 'syscom_sync_version')) {
                $table->dropColumn('syscom_sync_version');
            }

            if (Schema::hasColumn('meli_publications', 'syscom_sync_pending_at')) {
                $table->dropIndex('meli_pub_syscom_sync_pending_idx');
                $table->dropColumn('syscom_sync_pending_at');
            }
        });
    }
};
