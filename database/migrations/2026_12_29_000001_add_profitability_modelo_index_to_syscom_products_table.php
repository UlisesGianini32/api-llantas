<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'syscom_products';

    // Nombre exclusivo de esta migración: down() conserva los índices externos,
    // incluyendo syscom_products_modelo_index si ya fue instalado manualmente.
    private const INDEX = 'idx_prof_p0_syscom_products_modelo';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'modelo')) {
            return;
        }

        if ($this->hasUsableLookupIndex()) {
            return;
        }

        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            throw new \RuntimeException('El índice reservado de rentabilidad existe pero no cubre modelo correctamente.');
        }

        if ($this->usesMySqlDriver()) {
            DB::statement('ALTER TABLE `syscom_products` ADD INDEX `'.self::INDEX.'` (`modelo`), ALGORITHM=INPLACE, LOCK=NONE');
        } else {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index('modelo', self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if ($index['name'] !== self::INDEX || $index['columns'] !== ['modelo'] || $index['unique']) {
                continue;
            }

            if ($this->usesMySqlDriver()) {
                DB::statement('ALTER TABLE `syscom_products` DROP INDEX `'.self::INDEX.'`, ALGORITHM=INPLACE, LOCK=NONE');
            } else {
                Schema::table(self::TABLE, function (Blueprint $table): void {
                    $table->dropIndex(self::INDEX);
                });
            }

            return;
        }
    }

    private function usesMySqlDriver(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function hasUsableLookupIndex(): bool
    {
        if ($this->usesMySqlDriver()) {
            // El índice debe cubrir modelo como primera columna, sin prefijo truncado,
            // y estar disponible para el optimizador. Ignored/Visible no existen en
            // todas las versiones (por ejemplo, MariaDB 10.5).
            foreach (DB::select('SHOW INDEX FROM `syscom_products`') as $index) {
                if ((int) $index->Seq_in_index === 1
                    && $index->Column_name === 'modelo'
                    && $index->Sub_part === null
                    && strtoupper((string) $index->Index_type) === 'BTREE'
                    && strtoupper((string) ($index->Ignored ?? 'NO')) !== 'YES'
                    && strtoupper((string) ($index->Visible ?? 'YES')) !== 'NO') {
                    return true;
                }
            }

            return false;
        }

        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if (($index['columns'][0] ?? null) === 'modelo') {
                return true;
            }
        }

        return false;
    }
};
