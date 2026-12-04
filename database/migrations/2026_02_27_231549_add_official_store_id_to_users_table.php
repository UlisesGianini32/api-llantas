<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $col = $table->unsignedBigInteger('official_store_id')->nullable();
            if (Schema::hasColumn('users', 'meli_id')) {
                $col->after('meli_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('official_store_id');
        });
    }
};