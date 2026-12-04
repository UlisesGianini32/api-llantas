<?php

namespace App\Services\Profitability;

use App\Models\ReturnCase;
use InvalidArgumentException;

class ReturnCaseStateMachine
{
    /** @var array<string, string> */
    public const LABELS = [
        ReturnCase::STATUS_PENDIENTE_DEVOLUCION => 'Pendiente de devolución',
        ReturnCase::STATUS_ETIQUETA_GENERADA => 'Etiqueta generada',
        ReturnCase::STATUS_EN_TRANSITO => 'En tránsito',
        ReturnCase::STATUS_RECIBIDO_ALMACEN => 'Recibido en almacén',
        ReturnCase::STATUS_PENDIENTE_INSPECCION => 'Pendiente de inspección',
        ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR => 'Pendiente de devolución al proveedor',
        ReturnCase::STATUS_ENVIADO_PROVEEDOR => 'Enviado al proveedor',
        ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR => 'Pendiente de reembolso del proveedor',
        ReturnCase::STATUS_REEMBOLSO_PARCIAL => 'Reembolso parcial',
        ReturnCase::STATUS_REEMBOLSO_TOTAL => 'Reembolso total',
        ReturnCase::STATUS_MERCANCIA_RECUPERABLE => 'Mercancía recuperable',
        ReturnCase::STATUS_PERDIDA_DEFINITIVA => 'Pérdida definitiva',
        ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA => 'Pendiente de conciliación financiera',
        ReturnCase::STATUS_CONCILIADO => 'Conciliado',
    ];

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        ReturnCase::STATUS_PENDIENTE_DEVOLUCION => [
            ReturnCase::STATUS_ETIQUETA_GENERADA,
            ReturnCase::STATUS_EN_TRANSITO,
            ReturnCase::STATUS_RECIBIDO_ALMACEN,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        ],
        ReturnCase::STATUS_ETIQUETA_GENERADA => [
            ReturnCase::STATUS_EN_TRANSITO,
            ReturnCase::STATUS_RECIBIDO_ALMACEN,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        ],
        ReturnCase::STATUS_EN_TRANSITO => [
            ReturnCase::STATUS_RECIBIDO_ALMACEN,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        ],
        ReturnCase::STATUS_RECIBIDO_ALMACEN => [
            ReturnCase::STATUS_PENDIENTE_INSPECCION,
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_PENDIENTE_INSPECCION => [
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        ],
        ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR => [
            ReturnCase::STATUS_ENVIADO_PROVEEDOR,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_ENVIADO_PROVEEDOR => [
            ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
            ReturnCase::STATUS_REEMBOLSO_PARCIAL,
            ReturnCase::STATUS_REEMBOLSO_TOTAL,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR => [
            ReturnCase::STATUS_REEMBOLSO_PARCIAL,
            ReturnCase::STATUS_REEMBOLSO_TOTAL,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_REEMBOLSO_PARCIAL => [
            ReturnCase::STATUS_REEMBOLSO_TOTAL,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
            ReturnCase::STATUS_CONCILIADO,
        ],
        ReturnCase::STATUS_REEMBOLSO_TOTAL => [
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
            ReturnCase::STATUS_CONCILIADO,
        ],
        ReturnCase::STATUS_MERCANCIA_RECUPERABLE => [
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
            ReturnCase::STATUS_CONCILIADO,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_PERDIDA_DEFINITIVA => [
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
            ReturnCase::STATUS_CONCILIADO,
        ],
        ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA => [
            ReturnCase::STATUS_CONCILIADO,
            ReturnCase::STATUS_REEMBOLSO_PARCIAL,
            ReturnCase::STATUS_REEMBOLSO_TOTAL,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA,
        ],
        ReturnCase::STATUS_CONCILIADO => [
            // Permite reapertura auditada si llega un ajuste o bonificación posterior de ML/proveedor
            ReturnCase::STATUS_PENDIENTE_CONCILIACION_FINANCIERA,
        ],
    ];

    public function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        if (! in_array($to, ReturnCase::ALL_STATUSES, true)) {
            return false;
        }

        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * @return list<string>
     */
    public function allowedTransitions(string $from): array
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    public function assertCanTransition(string $from, string $to): void
    {
        if (! $this->canTransition($from, $to)) {
            throw new InvalidArgumentException("Transición de estado no permitida: '{$from}' -> '{$to}'.");
        }
    }

    public function label(string $status): string
    {
        return self::LABELS[$status] ?? $status;
    }

    public function deriveLogisticStatus(string $status): string
    {
        return match ($status) {
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION => 'pending_return',
            ReturnCase::STATUS_ETIQUETA_GENERADA => 'label_generated',
            ReturnCase::STATUS_EN_TRANSITO => 'in_transit',
            ReturnCase::STATUS_RECIBIDO_ALMACEN,
            ReturnCase::STATUS_PENDIENTE_INSPECCION,
            ReturnCase::STATUS_MERCANCIA_RECUPERABLE,
            ReturnCase::STATUS_PERDIDA_DEFINITIVA => 'received_warehouse',
            ReturnCase::STATUS_PENDIENTE_DEVOLUCION_PROVEEDOR => 'pending_provider_shipment',
            ReturnCase::STATUS_ENVIADO_PROVEEDOR,
            ReturnCase::STATUS_PENDIENTE_REEMBOLSO_PROVEEDOR,
            ReturnCase::STATUS_REEMBOLSO_PARCIAL,
            ReturnCase::STATUS_REEMBOLSO_TOTAL => 'at_provider',
            default => 'reconciliation_stage',
        };
    }

    /**
     * Mapea un estado de devolución reportado por el ledger ML a un estado inicial interno seguro.
     * Un reclamo cerrado en ML NUNCA se mapea automáticamente a 'conciliado'.
     */
    public function mapInitialStatusFromLedger(?string $mlReturnStatus): string
    {
        return match ($mlReturnStatus) {
            'label_generated' => ReturnCase::STATUS_ETIQUETA_GENERADA,
            'in_transit', 'refunded_pending_physical' => ReturnCase::STATUS_EN_TRANSITO,
            'delivered_pending_inspection' => ReturnCase::STATUS_PENDIENTE_INSPECCION,
            default => ReturnCase::STATUS_PENDIENTE_DEVOLUCION,
        };
    }
}
