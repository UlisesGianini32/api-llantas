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
        });
    }

    public function down(): void
    {
        Schema::table('meli_publications', function (Blueprint $table) {
            if (Schema::hasColumn('meli_publications', 'syscom_sync_pending_at')) {
                $table->dropIndex('meli_pub_syscom_sync_pending_idx');
                $table->dropColumn('syscom_sync_pending_at');
            }
        });
    }
};
