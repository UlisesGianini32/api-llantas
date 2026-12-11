<?php

namespace App\Services\Profitability;

use RuntimeException;

/**
 * Excepción controlada cuando otro proceso ya está recalculando el mismo resumen financiero
 * y no existe snapshot reciente disponible, evitando cache stampede sobre MariaDB.
 */
class ProfitabilityCacheBusyException extends RuntimeException {}
