<?php

namespace App\Exceptions;

use RuntimeException;

class ProfitabilityFeatureDisabledException extends RuntimeException
{
    public function __construct(
        string $message = 'Esta función oficial del módulo Rentabilidad y Comisiones está deshabilitada en modo de consulta y auditoría.',
        public readonly string $featureKey = 'unknown',
    ) {
        parent::__construct($message, 423);
    }
}
