<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use Carbon\Carbon;

class MeliBillingNormalizer
{
    /**
     * Normaliza la respuesta de GET /billing/integration/group/ML/order/details
     * en una lista de eventos canónicos listos para persistencia idempotente.
     *
     * @param  array<string, mixed>  $responsePayload
     * @param  array<string, array{refunded_cents: int, max_revision: int}>  $existingTaxRefundState
     * @return list<array<string, mixed>>
     */
    public function normalizeOrderDetails(
        MeliAccount $account,
        MeliOrder $order,
        array $responsePayload,
        Carbon $observedAt,
        array $existingTaxRefundState = [],
    ): array {
        $rows = $this->extractRows($responsePayload);
        if ($rows === []) {
            return [];
        }

        $events = [];
        $fallbackCounters = [];
        $taxRefundState = $existingTaxRefundState;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $rowOrderId = $this->extractRowOrderId($row, (string) $order->order_id);
            if ($rowOrderId !== '' && (string) $order->order_id !== '' && $rowOrderId !== (string) $order->order_id) {
                continue;
            }

            $packId = $this->extractPackId($row, $order);
            $shippingId = $this->extractShippingId($row, $order);
            $salesInfo = is_array($row['sales_info'] ?? null) ? $row['sales_info'] : [];
            $shippingInfo = is_array($row['shipping_info'] ?? null) ? $row['shipping_info'] : [];
            $discountInfo = is_array($row['discount_info'] ?? null) ? $row['discount_info'] : [];

            $rowCurrencyFallback = $this->firstNonEmptyString([
                $row['currency_id'] ?? null,
                $salesInfo['currency_id'] ?? null,
                is_array($salesInfo[0] ?? null) ? ($salesInfo[0]['currency_id'] ?? null) : null,
                $shippingInfo['currency_id'] ?? null,
            ]);

            $rowDocumentType = strtoupper(trim((string) ($row['document_type'] ?? '')));

            foreach ($this->extractChargeItems($row) as $charge) {
                if ($rowDocumentType === 'CREDIT_NOTE' && trim((string) ($charge['detail_type'] ?? $charge['type'] ?? '')) === '') {
                    $charge['detail_type'] = 'BONUS';
                }
                if ($rowDocumentType !== '' && ! isset($charge['document_type'])) {
                    $charge['document_type'] = $rowDocumentType;
                }

                $event = $this->normalizeChargeItem(
                    account: $account,
                    order: $order,
                    charge: $charge,
                    packId: $packId,
                    shippingId: $shippingId,
                    discountInfo: $discountInfo,
                    rowCurrencyFallback: $rowCurrencyFallback,
                    observedAt: $observedAt,
                    fallbackCounters: $fallbackCounters,
                );

                if ($event !== null) {
                    $events[] = $event;
                }
            }

            foreach ($this->extractPaymentItems($row) as $payment) {
                $paymentEvents = $this->normalizePaymentTaxes(
                    account: $account,
                    order: $order,
                    payment: $payment,
                    packId: $packId,
                    shippingId: $shippingId,
                    rowCurrencyFallback: $rowCurrencyFallback,
                    observedAt: $observedAt,
                    taxRefundState: $taxRefundState,
                );

                foreach ($paymentEvents as $pe) {
                    $events[] = $pe;
                }
            }
        }

        return $events;
    }

    /**
     * Agrupa filas de respuestas agrupadas (`order/details?order_ids=...`) o por periodo
     * (`periods/key/{KEY}/group/ML/details`) por `order_id`, preservando intacta la forma
     * de cada fila para reutilizar exactamente el mismo normalizador e idempotencia.
     *
     * @param  array<string, mixed>  $responsePayload
     * @return array{
     *   by_order: array<string, list<array<string, mixed>>>,
     *   unattributed: list<array<string, mixed>>,
     *   total_rows: int
     * }
     */
    public function groupRowsByOrderId(array $responsePayload): array
    {
        $rows = $this->extractRows($responsePayload);
        $byOrder = [];
        $unattributed = [];

        foreach ($rows as $row) {
            $orderId = $this->extractRowOrderId($row, '');
            if ($orderId === '') {
                $unattributed[] = $row;

                continue;
            }

            $byOrder[$orderId][] = $row;
        }

        return [
            'by_order' => $byOrder,
            'unattributed' => $unattributed,
            'total_rows' => count($rows),
        ];
    }

    /**
     * Extrae el cursor `from_id` para paginación del endpoint de detalles por periodo.
     *
     * @param  array<string, mixed>  $responsePayload
     */
    public function extractPeriodPaginationCursor(array $responsePayload): ?string
    {
        $direct = $this->firstNonEmptyString([
            $responsePayload['last_id'] ?? null,
            $responsePayload['next_from_id'] ?? null,
            is_array($responsePayload['paging'] ?? null) ? ($responsePayload['paging']['last_id'] ?? null) : null,
        ]);

        if ($direct !== null) {
            return $direct;
        }

        $rows = $this->extractRows($responsePayload);
        if ($rows === []) {
            return null;
        }

        $lastRow = $rows[array_key_last($rows)];
        $chargeInfo = is_array($lastRow['charge_info'] ?? null) ? $lastRow['charge_info'] : [];
        if (array_is_list($chargeInfo) && $chargeInfo !== []) {
            $lastCharge = $chargeInfo[array_key_last($chargeInfo)];
            $chargeInfo = is_array($lastCharge) ? $lastCharge : [];
        }

        return $this->firstNonEmptyString([
            $chargeInfo['detail_id'] ?? null,
            $lastRow['detail_id'] ?? null,
            $lastRow['id'] ?? null,
        ]);
    }

    /**
     * Construye la clave determinística base para una retención fiscal (incluso sin tax_id).
     * Para impuestos desconocidos (`other`) sin `tax_id`, agrega un discriminador determinístico
     * para evitar colisiones silenciosas bajo `other:default`.
     */
    public function taxBaseIdentity(
        int $accountId,
        string $orderId,
        string $paymentId,
        string $concept,
        string $entity,
        ?string $taxId = null,
        ?string $unknownDiscriminator = null,
    ): string {
        $cleanTaxId = trim((string) $taxId);
        if ($cleanTaxId !== '') {
            return "tax:{$accountId}:{$orderId}:{$paymentId}:id:{$cleanTaxId}";
        }

        $cleanEntity = $entity !== '' ? $entity : 'default';
        $base = "tax:{$accountId}:{$orderId}:{$paymentId}:{$concept}:{$cleanEntity}";

        if ($unknownDiscriminator !== null && trim($unknownDiscriminator) !== '') {
            return $base.':'.trim($unknownDiscriminator);
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $responsePayload
     * @return list<array<string, mixed>>
     */
    private function extractRows(array $responsePayload): array
    {
        if (isset($responsePayload['results']) && is_array($responsePayload['results'])) {
            return array_values(array_filter($responsePayload['results'], 'is_array'));
        }

        if (isset($responsePayload['data']) && is_array($responsePayload['data'])) {
            return array_values(array_filter($responsePayload['data'], 'is_array'));
        }

        if (isset($responsePayload['charge_info']) || isset($responsePayload['payment_info'])) {
            return [$responsePayload];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function extractChargeItems(array $row): array
    {
        $items = [];

        if (isset($row['charge_info']) && is_array($row['charge_info'])) {
            if (array_is_list($row['charge_info'])) {
                foreach ($row['charge_info'] as $item) {
                    if (is_array($item)) {
                        $items[] = $this->unwrapDetailChargeItem($item);
                    }
                }
            } elseif ($row['charge_info'] !== []) {
                $items[] = $this->unwrapDetailChargeItem($row['charge_info']);
            }
        }

        foreach (['charges', 'details', 'billing_details'] as $key) {
            if (isset($row[$key]) && is_array($row[$key]) && array_is_list($row[$key])) {
                foreach ($row[$key] as $item) {
                    if (is_array($item)) {
                        $items[] = $this->unwrapDetailChargeItem($item);
                    }
                }
            }
        }

        if ($items === [] && (isset($row['detail_type']) || isset($row['detail_sub_type']))) {
            $items[] = $this->unwrapDetailChargeItem($row);
        }

        return $items;
    }

    /**
     * Desenvuelve un elemento de `details[]` que en la API real de Billing ML
     * anida `charge_info`, `sales_info`, `discount_info` y `shipping_info`.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function unwrapDetailChargeItem(array $item): array
    {
        $chargeInfo = is_array($item['charge_info'] ?? null) ? $item['charge_info'] : [];
        $salesInfo = is_array($item['sales_info'] ?? null) ? $item['sales_info'] : [];
        $discountInfo = is_array($item['discount_info'] ?? null) ? $item['discount_info'] : [];

        if ($chargeInfo === [] && $salesInfo === [] && $discountInfo === []) {
            return $item;
        }

        return array_merge($chargeInfo, [
            'detail_id' => $item['detail_id'] ?? $chargeInfo['detail_id'] ?? $item['id'] ?? $chargeInfo['id'] ?? null,
            'detail_type' => $item['detail_type'] ?? $chargeInfo['detail_type'] ?? $item['type'] ?? $chargeInfo['type'] ?? null,
            'detail_sub_type' => $item['detail_sub_type'] ?? $chargeInfo['detail_sub_type'] ?? $item['sub_type'] ?? $chargeInfo['sub_type'] ?? null,
            'detail_amount' => $item['detail_amount'] ?? $item['amount'] ?? $chargeInfo['detail_amount'] ?? $chargeInfo['amount'] ?? null,
            'currency_id' => $item['currency_id'] ?? $chargeInfo['currency_id'] ?? $salesInfo['currency_id'] ?? null,
            'creation_date_time' => $item['creation_date_time'] ?? $item['date'] ?? $chargeInfo['creation_date_time'] ?? $salesInfo['sale_date_time'] ?? $item['date_created'] ?? null,
            'concept_type' => $item['concept_type'] ?? $chargeInfo['concept_type'] ?? $chargeInfo['transaction_detail'] ?? null,
            'status' => $item['status'] ?? $chargeInfo['status'] ?? null,
            'payer' => $item['payer'] ?? $chargeInfo['payer'] ?? $chargeInfo['borne_by'] ?? $chargeInfo['charge_owner'] ?? null,
            'resale_included' => $item['resale_included'] ?? $chargeInfo['resale_included'] ?? $chargeInfo['included_in_reventa'] ?? false,
            '_discount_info' => $discountInfo,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function extractPaymentItems(array $row): array
    {
        if (! isset($row['payment_info']) || ! is_array($row['payment_info'])) {
            return [];
        }

        if (array_is_list($row['payment_info'])) {
            return array_values(array_filter($row['payment_info'], 'is_array'));
        }

        return $row['payment_info'] !== [] ? [$row['payment_info']] : [];
    }

    /**
     * @param  array<string, mixed>  $charge
     * @param  array<string, mixed>  $discountInfo
     * @param  array<string, int>  $fallbackCounters
     * @return array<string, mixed>|null
     */
    private function normalizeChargeItem(
        MeliAccount $account,
        MeliOrder $order,
        array $charge,
        ?string $packId,
        ?string $shippingId,
        array $discountInfo,
        ?string $rowCurrencyFallback,
        Carbon $observedAt,
        array &$fallbackCounters,
    ): ?array {
        $detailType = strtoupper(trim((string) ($charge['detail_type'] ?? $charge['type'] ?? '')));
        $detailSubType = strtoupper(trim((string) ($charge['detail_sub_type'] ?? $charge['sub_type'] ?? '')));

        if ($detailType === '' && $detailSubType === '') {
            return null;
        }

        $rawAmount = $charge['detail_amount'] ?? $charge['amount'] ?? null;
        if (! is_numeric($rawAmount)) {
            return null;
        }

        $rawAmountCents = $this->toCents((float) $rawAmount);
        $classification = $this->classifyChargeCode($detailType, $detailSubType, $rawAmountCents);
        $isAbsorbedByMlReventa = $this->isChargeAbsorbedByMlReventa($charge, $detailType, $detailSubType);
        $eventRole = $isAbsorbedByMlReventa
            ? FinancialSourceEvent::ROLE_INFORMATIVE
            : FinancialSourceEvent::ROLE_AUTHORITATIVE;
        $reconciliationStatus = $isAbsorbedByMlReventa
            ? 'absorbed_by_ml_reventa'
            : $classification['reconciliation_status'];

        $eventDate = $this->parseDate($charge['creation_date_time'] ?? $charge['date'] ?? $charge['date_created'] ?? null);
        $accountingPeriod = $eventDate?->format('Y-m');
        $effectiveDiscountInfo = is_array($charge['_discount_info'] ?? null) && $charge['_discount_info'] !== []
            ? $charge['_discount_info']
            : $discountInfo;

        [$currencyId, $currencySource] = $this->resolveCurrency(
            $this->firstNonEmptyString([$charge['currency_id'] ?? null, $rowCurrencyFallback]),
            $order,
            $account,
        );

        $detailId = trim((string) ($charge['detail_id'] ?? $charge['id'] ?? ''));
        if ($detailId !== '') {
            $externalEventId = "billing:{$detailId}";
        } else {
            $fingerprint = implode('|', [
                (string) $order->order_id,
                $detailType,
                $detailSubType,
                (string) $rawAmountCents,
                $eventDate?->toIso8601String() ?? 'nodate',
            ]);
            $idx = ($fallbackCounters[$fingerprint] ?? 0) + 1;
            $fallbackCounters[$fingerprint] = $idx;
            $externalEventId = 'billing:anon:'.substr(hash('sha256', "{$fingerprint}|{$idx}"), 0, 24);
        }

        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_BILLING,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        // Preservar solo metadatos estructurados no-PII; nunca volver a descontar discount_amount sobre detail_amount.
        $sanitizedPayload = array_filter([
            'detail_id' => $detailId !== '' ? $detailId : null,
            'detail_type' => $detailType,
            'detail_sub_type' => $detailSubType !== '' ? $detailSubType : null,
            'concept_type' => isset($charge['concept_type']) ? (string) $charge['concept_type'] : null,
            'detail_amount' => round((float) $rawAmount, 2),
            'discount_amount_observed' => isset($effectiveDiscountInfo['discount_amount']) && is_numeric($effectiveDiscountInfo['discount_amount'])
                ? round((float) $effectiveDiscountInfo['discount_amount'], 2)
                : null,
            'creation_date_time' => $eventDate?->toIso8601String(),
            'status' => isset($charge['status']) ? (string) $charge['status'] : null,
            'absorbed_by_ml_reventa' => $isAbsorbedByMlReventa ? true : null,
        ], static fn ($v) => $v !== null);

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $packId,
            'shipping_id' => $shippingId,
            'claim_id' => null,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => $eventRole,
            'event_category' => $classification['event_category'],
            'movement_type' => $detailType !== '' ? $detailType : 'UNKNOWN',
            'movement_subtype' => $detailSubType !== '' ? $detailSubType : null,
            'amount_cents' => $classification['amount_cents'],
            'raw_amount_cents' => $rawAmountCents,
            'currency_id' => $currencyId,
            'currency_source' => $currencySource,
            'event_date' => $eventDate,
            'accounting_period' => $accountingPeriod,
            'observed_at' => $observedAt,
            'reconciliation_status' => $reconciliationStatus,
            'revision_number' => 1,
            'payload' => $sanitizedPayload,
        ];
    }

    /**
     * @return array{event_category: string, amount_cents: int, reconciliation_status: string}
     */
    private function classifyChargeCode(string $detailType, string $detailSubType, int $rawAmountCents): array
    {
        // Códigos observados reales en producción México:
        // CHARGE/CV  -> comisión de venta (egreso)
        // BONUS/BV   -> bonificación de comisión (ingreso; ML reporta monto positivo)
        // CHARGE/CXD -> cargo de envío observado (egreso; NO asumir devolución)
        // BONUS/BXD  -> bonificación de envío (ingreso; ML reporta monto positivo)
        if ($detailType === 'CHARGE' && $detailSubType === 'CV') {
            return [
                'event_category' => 'commission',
                'amount_cents' => -abs($rawAmountCents),
                'reconciliation_status' => 'reconciled',
            ];
        }

        if ($detailType === 'BONUS' && $detailSubType === 'BV') {
            return [
                'event_category' => 'commission',
                'amount_cents' => abs($rawAmountCents),
                'reconciliation_status' => 'reconciled',
            ];
        }

        if ($detailType === 'CHARGE' && $detailSubType === 'CXD') {
            return [
                'event_category' => 'shipping_outbound',
                'amount_cents' => -abs($rawAmountCents),
                'reconciliation_status' => 'reconciled',
            ];
        }

        if ($detailType === 'BONUS' && $detailSubType === 'BXD') {
            return [
                'event_category' => 'shipping_bonus',
                'amount_cents' => abs($rawAmountCents),
                'reconciliation_status' => 'reconciled',
            ];
        }

        // Cualquier código desconocido se preserva íntegro como unclassified.
        $signedFallback = match ($detailType) {
            'BONUS' => abs($rawAmountCents),
            'CHARGE' => -abs($rawAmountCents),
            default => $rawAmountCents,
        };

        return [
            'event_category' => 'unclassified',
            'amount_cents' => $signedFallback,
            'reconciliation_status' => 'unclassified',
        ];
    }

    /**
     * Determina si un cargo de Billing CV/CXD corresponde explícitamente a un cargo absorbido
     * por Mercado Libre en modalidad REVENTA (informativo, no descontable al vendedor).
     *
     * @param  array<string, mixed>  $charge
     */
    private function isChargeAbsorbedByMlReventa(array $charge, string $detailType, string $detailSubType): bool
    {
        if ($detailType !== 'CHARGE' || ! in_array($detailSubType, ['CV', 'CXD'], true)) {
            return false;
        }

        if (($charge['resale_included'] ?? false) === true || ($charge['included_in_reventa'] ?? false) === true) {
            return true;
        }

        $payer = mb_strtolower(trim((string) ($charge['payer'] ?? $charge['borne_by'] ?? $charge['charge_owner'] ?? '')));

        return in_array($payer, ['mercadolibre', 'mercado_libre', 'ml', 'marketplace', 'platform'], true);
    }

    /**
     * @param  array<string, mixed>  $payment
     * @param  array<string, array{refunded_cents: int, max_revision: int}>  $taxRefundState
     * @return list<array<string, mixed>>
     */
    private function normalizePaymentTaxes(
        MeliAccount $account,
        MeliOrder $order,
        array $payment,
        ?string $packId,
        ?string $shippingId,
        ?string $rowCurrencyFallback,
        Carbon $observedAt,
        array &$taxRefundState,
    ): array {
        $paymentStatus = strtolower(trim((string) ($payment['status'] ?? '')));
        if (in_array($paymentStatus, ['rejected', 'cancelled', 'canceled', 'expired'], true)) {
            return [];
        }

        $taxDetailsRaw = $payment['tax_details'] ?? null;
        if (! is_array($taxDetailsRaw) || $taxDetailsRaw === []) {
            return [];
        }

        $taxRows = array_is_list($taxDetailsRaw) ? $taxDetailsRaw : [$taxDetailsRaw];
        $paymentId = trim((string) ($payment['payment_id'] ?? $payment['id'] ?? 'unknown_payment'));
        $paymentDate = $this->parseDate($payment['date_approved'] ?? $payment['date_created'] ?? null);
        $paymentCurrency = $this->firstNonEmptyString([$payment['currency_id'] ?? null, $rowCurrencyFallback]);

        $events = [];
        $seenBaseIdentities = [];

        foreach ($taxRows as $taxIndex => $tax) {
            if (! is_array($tax)) {
                continue;
            }

            $concept = $this->normalizeTaxConcept($tax);
            $entity = $this->normalizeTaxEntity($tax);
            $taxId = trim((string) ($tax['tax_id'] ?? $tax['id'] ?? ''));

            $eventCategory = match ($concept) {
                'iva' => 'tax_iva',
                'isr' => 'tax_isr',
                default => 'unclassified',
            };
            $reconciliationStatus = $eventCategory === 'unclassified' ? 'unclassified' : 'reconciled';

            [$currencyId, $currencySource] = $this->resolveCurrency(
                $this->firstNonEmptyString([$tax['currency_id'] ?? null, $paymentCurrency]),
                $order,
                $account,
            );

            $sanitizedTaxEvidence = $this->sanitizeTaxEvidence($tax);
            $originalAmount = $tax['original_amount'] ?? $tax['amount'] ?? null;
            $refundedAmount = $tax['refunded_amount'] ?? null;

            $unknownDiscriminator = null;
            if ($taxId === '' && $concept === 'other') {
                $fpSeed = implode('|', [
                    (string) ($sanitizedTaxEvidence['mov_detail'] ?? $sanitizedTaxEvidence['mov_detail_code'] ?? ''),
                    (string) ($sanitizedTaxEvidence['mov_financial_entity'] ?? $sanitizedTaxEvidence['mov_financial_entity_code'] ?? ''),
                    (string) ($sanitizedTaxEvidence['tax_type'] ?? $sanitizedTaxEvidence['type'] ?? ''),
                    (string) ($sanitizedTaxEvidence['tax_status'] ?? ''),
                    is_numeric($originalAmount) ? (string) $this->toCents((float) $originalAmount) : 'noamt',
                ]);
                $unknownDiscriminator = 'u'.substr(hash('sha256', $fpSeed), 0, 12);
            }

            $baseIdentity = $this->taxBaseIdentity(
                accountId: (int) $account->id,
                orderId: (string) $order->order_id,
                paymentId: $paymentId,
                concept: $concept,
                entity: $entity,
                taxId: $taxId !== '' ? $taxId : null,
                unknownDiscriminator: $unknownDiscriminator,
            );

            // Evitar colisión silenciosa si existen múltiples filas fiscales idénticas sin tax_id en el mismo pago
            if (isset($seenBaseIdentities[$baseIdentity]) && $taxId === '') {
                $seenBaseIdentities[$baseIdentity]++;
                $baseIdentity .= ':dup'.$seenBaseIdentities[$baseIdentity];
            } else {
                $seenBaseIdentities[$baseIdentity] = 1;
            }

            $taxEventDate = $this->parseDate($tax['date_created'] ?? null) ?? $paymentDate;
            // PASO 5.5.2 (Tarea 9): NO atribuir la fecha de observación como fecha efectiva confirmada de devolución fiscal.
            $refundEventDate = $this->parseDate($tax['date_last_updated'] ?? $tax['refund_date'] ?? null);

            if (is_numeric($originalAmount) && (float) $originalAmount > 0) {
                $origCents = $this->toCents((float) $originalAmount);
                $origExternalId = $baseIdentity.':orig';
                $origIdempotencyKey = hash('sha256', implode('|', [
                    FinancialSourceEvent::SOURCE_ML_BILLING,
                    (string) $account->id,
                    (string) $order->order_id,
                    $origExternalId,
                ]));

                $events[] = [
                    'meli_account_id' => $account->id,
                    'meli_order_id' => $order->id,
                    'order_id' => (string) $order->order_id,
                    'pack_id' => $packId,
                    'shipping_id' => $shippingId,
                    'claim_id' => null,
                    'payment_id' => $paymentId,
                    'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
                    'external_event_id' => $origExternalId,
                    'idempotency_key' => $origIdempotencyKey,
                    'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
                    'event_category' => $eventCategory,
                    'movement_type' => 'TAX_WITHHOLDING',
                    'movement_subtype' => strtoupper($concept),
                    'amount_cents' => -abs($origCents),
                    'raw_amount_cents' => $origCents,
                    'currency_id' => $currencyId,
                    'currency_source' => $currencySource,
                    'event_date' => $taxEventDate,
                    'accounting_period' => $taxEventDate?->format('Y-m'),
                    'observed_at' => $observedAt,
                    'reconciliation_status' => $reconciliationStatus,
                    'revision_number' => 1,
                    'payload' => array_filter([
                        'tax_base_identity' => $baseIdentity,
                        'tax_id' => $taxId !== '' ? $taxId : null,
                        'concept' => $concept,
                        'entity' => $entity !== '' ? $entity : null,
                        'original_amount' => round((float) $originalAmount, 2),
                        'refunded_amount_snapshot' => is_numeric($refundedAmount) ? round((float) $refundedAmount, 2) : 0.0,
                        'event_date_confirmed' => $taxEventDate !== null,
                        'raw_tax_evidence' => $sanitizedTaxEvidence !== [] ? $sanitizedTaxEvidence : null,
                    ], static fn ($v) => $v !== null),
                ];
            }

            if (is_numeric($refundedAmount) && (float) $refundedAmount > 0) {
                $targetRefundedCents = abs($this->toCents((float) $refundedAmount));
                $currentState = $taxRefundState[$baseIdentity] ?? ['refunded_cents' => 0, 'max_revision' => 0];
                $deltaCents = $targetRefundedCents - (int) $currentState['refunded_cents'];

                if ($deltaCents > 0) {
                    $nextRevision = ((int) $currentState['max_revision']) + 1;
                    $refundExternalId = "{$baseIdentity}:refund:cum:{$targetRefundedCents}";
                    $refundIdempotencyKey = hash('sha256', implode('|', [
                        FinancialSourceEvent::SOURCE_ML_BILLING,
                        (string) $account->id,
                        (string) $order->order_id,
                        $refundExternalId,
                    ]));

                    $events[] = [
                        'meli_account_id' => $account->id,
                        'meli_order_id' => $order->id,
                        'order_id' => (string) $order->order_id,
                        'pack_id' => $packId,
                        'shipping_id' => $shippingId,
                        'claim_id' => null,
                        'payment_id' => $paymentId,
                        'source' => FinancialSourceEvent::SOURCE_ML_BILLING,
                        'external_event_id' => $refundExternalId,
                        'idempotency_key' => $refundIdempotencyKey,
                        'event_role' => FinancialSourceEvent::ROLE_AUTHORITATIVE,
                        'event_category' => $eventCategory,
                        'movement_type' => 'TAX_REFUND',
                        'movement_subtype' => strtoupper($concept),
                        'amount_cents' => $deltaCents,
                        'raw_amount_cents' => $targetRefundedCents,
                        'currency_id' => $currencyId,
                        'currency_source' => $currencySource,
                        'event_date' => $refundEventDate,
                        'accounting_period' => $refundEventDate?->format('Y-m'),
                        'observed_at' => $observedAt,
                        'reconciliation_status' => $reconciliationStatus,
                        'revision_number' => $nextRevision,
                        'payload' => array_filter([
                            'tax_base_identity' => $baseIdentity,
                            'tax_id' => $taxId !== '' ? $taxId : null,
                            'concept' => $concept,
                            'entity' => $entity !== '' ? $entity : null,
                            'previous_refunded_cents' => (int) $currentState['refunded_cents'],
                            'cumulative_refunded_cents' => $targetRefundedCents,
                            'delta_refunded_cents' => $deltaCents,
                            'event_date_confirmed' => $refundEventDate !== null,
                            'raw_tax_evidence' => $sanitizedTaxEvidence !== [] ? $sanitizedTaxEvidence : null,
                        ], static fn ($v) => $v !== null),
                    ];

                    $taxRefundState[$baseIdentity] = [
                        'refunded_cents' => $targetRefundedCents,
                        'max_revision' => $nextRevision,
                    ];
                }
            }
        }

        return $events;
    }

    /**
     * Clasifica el concepto fiscal (iva, isr, other) exclusivamente por evidencia real de ML
     * (incluyendo campos reales `mov_financial_entity` y `mov_detail`, además de formatos normalizados
     * y objetos anidados). Jamás infiere por importes.
     *
     * @param  array<string, mixed>  $tax
     */
    public function normalizeTaxConcept(array $tax): string
    {
        $candidates = [
            $tax['mov_financial_entity'] ?? null,
            $tax['mov_financial_entity_code'] ?? null,
            $tax['mov_detail'] ?? null,
            $tax['mov_detail_code'] ?? null,
            $tax['concept'] ?? null,
            $tax['tax_type'] ?? null,
            $tax['type'] ?? null,
            $tax['name'] ?? null,
            $tax['description'] ?? null,
        ];

        $tokens = [];
        foreach ($candidates as $candidate) {
            if (is_scalar($candidate)) {
                $s = trim((string) $candidate);
                if ($s !== '') {
                    $tokens[] = $s;
                }
            } elseif (is_array($candidate)) {
                foreach (['code', 'id', 'name', 'type', 'value'] as $nestedKey) {
                    if (isset($candidate[$nestedKey]) && is_scalar($candidate[$nestedKey])) {
                        $s = trim((string) $candidate[$nestedKey]);
                        if ($s !== '') {
                            $tokens[] = $s;
                        }
                    }
                }
            }
        }

        $haystack = mb_strtolower(trim(implode(' ', $tokens)));

        if ($haystack !== '' && preg_match('/\b(iva|vat)\b|(?:^|[_\-\s])(iva|vat)(?:$|[_\-\s])/u', $haystack)) {
            return 'iva';
        }

        if ($haystack !== '' && preg_match('/\b(isr|income_tax|renta)\b|(?:^|[_\-\s])(isr|income_tax|renta)(?:$|[_\-\s])/u', $haystack)) {
            return 'isr';
        }

        return 'other';
    }

    /**
     * @param  array<string, mixed>  $tax
     */
    public function normalizeTaxEntity(array $tax): string
    {
        $rawCandidate = $tax['entity']
            ?? $tax['authority']
            ?? $tax['jurisdiction']
            ?? $tax['mov_financial_entity']
            ?? $tax['mov_financial_entity_code']
            ?? null;

        if (is_array($rawCandidate)) {
            $rawCandidate = $rawCandidate['code'] ?? $rawCandidate['name'] ?? $rawCandidate['id'] ?? '';
        }

        $raw = is_scalar($rawCandidate) ? trim((string) $rawCandidate) : '';

        return $raw !== '' ? mb_strtolower(preg_replace('/[^a-zA-Z0-9_-]+/', '_', $raw) ?? 'default') : 'default';
    }

    /**
     * Preserva únicamente evidencia fiscal permitida (allowlist sin PII ni credenciales).
     *
     * @param  array<string, mixed>  $tax
     * @return array<string, mixed>
     */
    public function sanitizeTaxEvidence(array $tax): array
    {
        $allowedKeys = [
            'tax_id',
            'id',
            'mov_detail',
            'mov_detail_code',
            'mov_financial_entity',
            'mov_financial_entity_code',
            'tax_status',
            'concept',
            'tax_type',
            'type',
            'entity',
            'authority',
            'jurisdiction',
            'currency_id',
            'original_amount',
            'refunded_amount',
            'date_created',
            'date_last_updated',
            'refund_date',
        ];

        $out = [];
        foreach ($allowedKeys as $key) {
            if (! array_key_exists($key, $tax) || $tax[$key] === null) {
                continue;
            }
            $val = $tax[$key];
            if (is_numeric($val) && in_array($key, ['original_amount', 'refunded_amount'], true)) {
                $out[$key] = round((float) $val, 2);
            } elseif (is_scalar($val)) {
                $str = trim((string) $val);
                if ($str !== '') {
                    $out[$key] = mb_substr($str, 0, 120);
                }
            } elseif (is_array($val)) {
                $nested = [];
                foreach (['code', 'id', 'name', 'type'] as $nk) {
                    if (isset($val[$nk]) && is_scalar($val[$nk]) && trim((string) $val[$nk]) !== '') {
                        $nested[$nk] = mb_substr(trim((string) $val[$nk]), 0, 120);
                    }
                }
                if ($nested !== []) {
                    $out[$key] = $nested;
                }
            }
        }

        return $out;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    public function resolveCurrency(?string $explicitCurrency, MeliOrder $order, MeliAccount $account): array
    {
        $clean = strtoupper(trim((string) $explicitCurrency));
        if ($clean !== '') {
            return [$clean, 'api_explicit'];
        }

        $orderRaw = is_array($order->raw) ? $order->raw : [];
        $orderCurrency = strtoupper(trim((string) ($orderRaw['currency_id'] ?? '')));
        if ($orderCurrency !== '') {
            return [$orderCurrency, 'inferred_order_raw'];
        }

        $siteId = strtoupper(trim((string) ($account->site_id ?? $orderRaw['site_id'] ?? '')));
        if ($siteId === 'MLM') {
            return ['MXN', 'inferred_site_mlm'];
        }

        return [null, 'unknown'];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function extractRowOrderId(array $row, string $fallback): string
    {
        $salesInfo = is_array($row['sales_info'] ?? null) ? $row['sales_info'] : [];
        $firstSale = (array_is_list($salesInfo) && isset($salesInfo[0]) && is_array($salesInfo[0]))
            ? $salesInfo[0]
            : $salesInfo;

        $candidates = [
            $row['order_id'] ?? null,
            $row['order_info']['order_id'] ?? null,
            $firstSale['order_id'] ?? null,
            is_array($row['order'] ?? null) ? ($row['order']['id'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                return trim((string) $candidate);
            }
        }

        return $fallback;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function extractPackId(array $row, MeliOrder $order): ?string
    {
        $salesInfo = is_array($row['sales_info'] ?? null) ? $row['sales_info'] : [];
        $firstSale = (array_is_list($salesInfo) && isset($salesInfo[0]) && is_array($salesInfo[0]))
            ? $salesInfo[0]
            : $salesInfo;

        $candidate = $row['pack_id']
            ?? $row['order_info']['pack_id']
            ?? $firstSale['pack_id']
            ?? $order->pack_id
            ?? null;

        return is_scalar($candidate) && trim((string) $candidate) !== '' ? trim((string) $candidate) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function extractShippingId(array $row, MeliOrder $order): ?string
    {
        $candidate = $row['shipping_info']['shipping_id']
            ?? $row['shipping_id']
            ?? $order->shipping_id
            ?? null;

        return is_scalar($candidate) && trim((string) $candidate) !== '' ? trim((string) $candidate) : null;
    }

    private function toCents(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<mixed>  $values
     */
    private function firstNonEmptyString(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }
}
