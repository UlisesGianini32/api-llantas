<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'meli_orders_created_id_index' => ['created_at', 'id'],
        'meli_orders_account_created_id_index' => ['meli_account_id', 'created_at', 'id'],
        'meli_orders_shipping_id_index' => ['shipping_id'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        foreach (self::INDEXES as $name => $columns) {
            if (! $this->allColumnsExist('meli_orders', $columns)) {
                continue;
            }
            if ($this->indexExists('meli_orders', $name)) {
                continue;
            }

            Schema::table('meli_orders', function (Blueprint $table) use ($columns, $name): void {
                $table->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            if (! $this->indexExists('meli_orders', $name)) {
                continue;
            }

            Schema::table('meli_orders', function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function allColumnsExist(string $table, array $columns): bool
    {
        foreach ($columns as $col) {
            if (! Schema::hasColumn($table, $col)) {
                return false;
            }
        }

        return true;
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ((string) ($row->name ?? '') === $indexName) {
                    return true;
                }
            }

            return false;
        }

        $rows = DB::select(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1',
            [$table, $indexName]
        );

        return $rows !== [];
    }
};
