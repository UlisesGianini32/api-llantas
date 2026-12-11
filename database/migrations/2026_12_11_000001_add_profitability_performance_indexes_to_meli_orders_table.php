<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Índices con prefijo exclusivo de esta migración (idx_prof_p0_*) para que down()
     * jamás elimine índices preexistentes ajenos a esta migración.
     *
     * @var array<string, list<string>>
     */
    private const INDEXES = [
        'idx_prof_p0_meli_orders_created_id' => ['created_at', 'id'],
        'idx_prof_p0_meli_orders_acc_created_id' => ['meli_account_id', 'created_at', 'id'],
        'idx_prof_p0_meli_orders_shipping_id' => ['shipping_id'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        foreach (self::INDEXES as $name => $columns) {
            if (! $this->allColumnsExist('meli_orders', $columns)) {
                continue;
            }

            // Verificar tanto por nombre como por columnas equivalentes en orden exacto (P0.1-04)
            if ($this->indexExistsByName('meli_orders', $name) || $this->equivalentIndexExists('meli_orders', $columns)) {
                continue;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
                DB::statement("ALTER TABLE `meli_orders` ADD INDEX `{$name}` ({$colList}), ALGORITHM=INPLACE, LOCK=NONE");
            } else {
                Schema::table('meli_orders', function (Blueprint $table) use ($columns, $name): void {
                    $table->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('meli_orders')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        // Solo elimina índices con el prefijo exclusivo de esta migración (jamás índices preexistentes)
        foreach (array_keys(self::INDEXES) as $name) {
            if (! str_starts_with($name, 'idx_prof_p0_')) {
                continue;
            }
            if (! $this->indexExistsByName('meli_orders', $name)) {
                continue;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `meli_orders` DROP INDEX `{$name}`, ALGORITHM=INPLACE, LOCK=NONE");
            } else {
                Schema::table('meli_orders', function (Blueprint $table) use ($name): void {
                    $table->dropIndex($name);
                });
            }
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

    private function indexExistsByName(string $table, string $indexName): bool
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

    /**
     * Verifica si ya existe un índice (con cualquier nombre) cuyas columnas líderes coinciden
     * exactamente en orden con $targetColumns (ej. un índice sobre (a, b, c) ya cubre (a, b)).
     *
     * @param  list<string>  $targetColumns
     */
    private function equivalentIndexExists(string $table, array $targetColumns): bool
    {
        $driver = DB::connection()->getDriverName();
        $targetNormalized = array_map('strtolower', $targetColumns);
        $targetLen = count($targetNormalized);

        $indexesByName = [];

        if ($driver === 'sqlite') {
            $list = DB::select("PRAGMA index_list('{$table}')");
            foreach ($list as $idx) {
                $idxName = (string) ($idx->name ?? '');
                if ($idxName === '') {
                    continue;
                }
                $info = DB::select("PRAGMA index_info('{$idxName}')");
                usort($info, static fn ($a, $b): int => ((int) ($a->seqno ?? 0)) <=> ((int) ($b->seqno ?? 0)));
                $cols = [];
                foreach ($info as $colRow) {
                    if (isset($colRow->name) && is_string($colRow->name)) {
                        $cols[] = strtolower($colRow->name);
                    }
                }
                $indexesByName[$idxName] = $cols;
            }
        } else {
            $rows = DB::select(
                'SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
                [$table]
            );
            foreach ($rows as $row) {
                $idxName = (string) ($row->INDEX_NAME ?? '');
                $colName = strtolower((string) ($row->COLUMN_NAME ?? ''));
                if ($idxName !== '' && $colName !== '') {
                    $indexesByName[$idxName][] = $colName;
                }
            }
        }

        foreach ($indexesByName as $existingCols) {
            if (count($existingCols) < $targetLen) {
                continue;
            }
            if (array_slice($existingCols, 0, $targetLen) === $targetNormalized) {
                return true;
            }
        }

        return false;
    }
};
