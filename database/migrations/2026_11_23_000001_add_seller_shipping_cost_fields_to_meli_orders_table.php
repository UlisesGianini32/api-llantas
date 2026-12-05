<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        Schema::table('meli_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('meli_orders', 'seller_shipping_cost')) {
                $table->decimal('seller_shipping_cost', 10, 2)->nullable()->after('shipping_raw');
            }

            if (! Schema::hasColumn('meli_orders', 'seller_shipping_cost_source')) {
                $table->string('seller_shipping_cost_source', 40)->nullable()->after('seller_shipping_cost')->index();
            }

            if (! Schema::hasColumn('meli_orders', 'seller_shipping_cost_synced_at')) {
                $table->timestamp('seller_shipping_cost_synced_at')->nullable()->after('seller_shipping_cost_source');
            }

            if (! Schema::hasColumn('meli_orders', 'seller_shipping_cost_raw')) {
                $table->json('seller_shipping_cost_raw')->nullable()->after('seller_shipping_cost_synced_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        Schema::table('meli_orders', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('meli_orders', 'seller_shipping_cost_raw') ? 'seller_shipping_cost_raw' : null,
                Schema::hasColumn('meli_orders', 'seller_shipping_cost_synced_at') ? 'seller_shipping_cost_synced_at' : null,
                Schema::hasColumn('meli_orders', 'seller_shipping_cost_source') ? 'seller_shipping_cost_source' : null,
                Schema::hasColumn('meli_orders', 'seller_shipping_cost') ? 'seller_shipping_cost' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
