<?php

namespace App\Services\Profitability;

use App\Contracts\Profitability\MercadoPagoReportImporterContract;
use App\Exceptions\ProfitabilityFeatureDisabledException;
use App\Models\FinancialReconciliationLink;
use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MpReportImport;
use App\Models\MpReportImportRow;
use App\Models\ReturnCase;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class MercadoPagoReportImporterService implements MercadoPagoReportImporterContract
{
    public const DEFAULT_MAX_FILE_BYTES = 10485760; // 10 MB

    public const DEFAULT_MAX_ROWS = 25000;

    public const LINK_TYPE_MP_BILLING_CASH_MATCH = 'mp_billing_cash_match';

    public function __construct(
        private readonly ReturnCaseService $returnCaseService,
    ) {}

    /**
     * Parsea por streaming un reporte CSV oficial de Mercado Pago México sin escribir en BD.
     *
     * @return list<array<string, mixed>>
     */
    public function parseOfficialReport(string $filePath, MeliAccount $account, ?int $maxFileBytes = null, ?int $maxRows = null): array
    {
        $parsed = $this->streamParseFile($filePath, $account, $maxFileBytes ?? self::DEFAULT_MAX_FILE_BYTES, $maxRows ?? self::DEFAULT_MAX_ROWS);

        return $parsed['rows'];
    }

    /**
     * Simula la importación sin crear ningún evento financiero ni vínculo en BD.
     *
     * @param  list<array<string, mixed>>  $normalizedRows
     * @return array{matched_orders: int, unmatched_rows: int, planned_events: int, duplicate_events: int}
     */
    public function dryRunImport(array $normalizedRows, MeliAccount $account): array
    {
        $matched = 0;
        $unmatched = 0;
        $planned = 0;
        $duplicates = 0;

        foreach ($normalizedRows as $row) {
            if (($row['row_status'] ?? '') === MpReportImportRow::STATUS_REJECTED) {
                continue;
            }
            if (($row['row_status'] ?? '') === MpReportImportRow::STATUS_DUPLICATE) {
                $duplicates++;

                continue;
            }
            if (($row['row_status'] ?? '') === MpReportImportRow::STATUS_MATCHED) {
                $matched++;
                $planned++;
            } elseif (($row['row_status'] ?? '') === MpReportImportRow::STATUS_CASH_ONLY) {
                $planned++;
            } elseif (($row['row_status'] ?? '') === MpReportImportRow::STATUS_UNMATCHED) {
                $unmatched++;
            }
        }

        return [
            'matched_orders' => $matched,
            'unmatched_rows' => $unmatched,
            'planned_events' => $planned,
            'duplicate_events' => $duplicates,
        ];
    }

    /**
     * Persiste idempotentemente filas normalizadas en `financial_source_events` (contrato base).
     *
     * @param  list<array<string, mixed>>  $normalizedRows
     * @return array{events_created: int, events_skipped: int, orders_recalculated: int}
     */
    public function importConfirmedMovements(array $normalizedRows, MeliAccount $account): array
    {
        $this->assertMpImportEnabled('La importación de movimientos de Mercado Pago');

        $created = 0;
        $skipped = 0;
        $touchedOrders = [];

        DB::transaction(function () use ($normalizedRows, $account, &$created, &$skipped, &$touchedOrders): void {
            foreach ($normalizedRows as $row) {
                $res = $this->persistSingleNormalizedRow($row, $account, null);
                $created += $res['created'];
                $skipped += $res['skipped'];
                if ($res['meli_order_id'] !== null) {
                    $touchedOrders[$res['meli_order_id']] = true;
                }
            }
        });

        return [
            'events_created' => $created,
            'events_skipped' => $skipped,
            'orders_recalculated' => count($touchedOrders),
        ];
    }

    /**
     * Paso 1 del flujo: analiza el archivo CSV por streaming y crea el registro de previsualización
     * SIN crear eventos financieros, vínculos ni modificar conciliaciones.
     */
    public function createPreviewFromFile(
        string $filePath,
        string $originalFilename,
        ?string $storedPath,
        MeliAccount $account,
        User $actor,
        ?int $maxFileBytes = null,
        ?int $maxRows = null,
    ): MpReportImport {
        $this->assertMpImportEnabled('La carga y previsualización de reportes de Mercado Pago');

        $parsed = $this->streamParseFile(
            $filePath,
            $account,
            $maxFileBytes ?? self::DEFAULT_MAX_FILE_BYTES,
            $maxRows ?? self::DEFAULT_MAX_ROWS,
        );

        $safeName = $this->sanitizeFilename($originalFilename);
        $fileSha = hash_file('sha256', $filePath) ?: hash('sha256', $safeName);
        $fileSize = (int) (filesize($filePath) ?: 0);

        return DB::transaction(function () use ($parsed, $safeName, $storedPath, $fileSha, $fileSize, $account, $actor): MpReportImport {
            $import = MpReportImport::query()->create([
                'meli_account_id' => $account->id,
                'report_type' => $parsed['report_type'],
                'original_filename' => $safeName,
                'stored_path' => $storedPath,
                'file_sha256' => $fileSha,
                'file_size_bytes' => $fileSize,
                'detected_encoding' => $parsed['encoding'],
                'detected_delimiter' => $parsed['delimiter'],
                'currency_id' => $parsed['currency_id'],
                'period_from' => $parsed['period_from'],
                'period_to' => $parsed['period_to'],
                'status' => $parsed['report_type'] === MpReportImport::TYPE_UNSUPPORTED
                    ? MpReportImport::STATUS_FAILED
                    : MpReportImport::STATUS_PREVIEWED,
                'total_rows' => $parsed['counts']['total'],
                'valid_rows' => $parsed['counts']['valid'],
                'duplicate_rows' => $parsed['counts']['duplicate'],
                'rejected_rows' => $parsed['counts']['rejected'],
                'matched_rows' => $parsed['counts']['matched'],
                'unmatched_rows' => $parsed['counts']['unmatched'],
                'ambiguous_rows' => $parsed['counts']['ambiguous'],
                'user_id' => $actor->id,
                'summary_meta' => [
                    'totals_by_category' => $parsed['totals_by_category'],
                    'fatal_error' => $parsed['fatal_error'],
                    'headers' => $parsed['headers'],
                    'has_account_evidence' => $parsed['has_account_evidence'],
                    'requires_account_confirmation' => ! $parsed['has_account_evidence'],
                    'is_reimport_same_sha' => MpReportImport::query()
                        ->where('meli_account_id', $account->id)
                        ->where('file_sha256', $fileSha)
                        ->where('status', MpReportImport::STATUS_CONFIRMED)
                        ->exists(),
                ],
            ]);

            foreach ($parsed['rows'] as $row) {
                MpReportImportRow::query()->create([
                    'mp_report_import_id' => $import->id,
                    'meli_account_id' => $account->id,
                    'row_number' => $row['row_number'],
                    'row_status' => $row['row_status'],
                    'movement_category' => $row['movement_category'],
                    'recognition_scope' => $row['recognition_scope'],
                    'source_id' => $row['source_id'],
                    'external_reference' => $row['external_reference'],
                    'order_id' => $row['order_id'],
                    'meli_order_id' => $row['meli_order_id'],
                    'idempotency_key' => $row['idempotency_key'],
                    'gross_amount_cents' => $row['gross_amount_cents'],
                    'net_amount_cents' => $row['net_amount_cents'],
                    'fee_amount_cents' => $row['fee_amount_cents'],
                    'shipping_amount_cents' => $row['shipping_amount_cents'],
                    'tax_amount_cents' => $row['tax_amount_cents'],
                    'currency_id' => $row['currency_id'],
                    'event_date' => $row['event_date'],
                    'accounting_period' => $row['accounting_period'],
                    'validation_error' => $row['validation_error'],
                    'candidate_order_ids' => $row['candidate_order_ids'],
                    'payload' => $row['payload'],
                ]);
            }

            return $import->fresh(['rows', 'meliAccount']);
        });
    }

    /**
     * Paso 2 del flujo: confirmación explícita con lock de concurrencia y transacción atómica.
     * Registra eventos inmutables en `financial_source_events`, crea vínculos anti-doble-conteo
     * en `financial_reconciliation_links` y evalúa reapertura auditada ante ajustes posteriores.
     */
    public function confirmImport(MpReportImport $import, User $actor, bool $accountOwnershipConfirmed = false): MpReportImport
    {
        $this->assertMpImportEnabled('La confirmación de importaciones de Mercado Pago');

        $lock = Cache::lock("mp-report-import:confirm:{$import->id}", 120);
        if (! $lock->get()) {
            throw new RuntimeException('La confirmación de esta importación ya está en proceso.');
        }

        try {
            return DB::transaction(function () use ($import, $actor, $accountOwnershipConfirmed): MpReportImport {
                /** @var MpReportImport $locked */
                $locked = MpReportImport::query()->whereKey($import->id)->with(['meliAccount', 'rows'])->lockForUpdate()->firstOrFail();

                if ($locked->status === MpReportImport::STATUS_CONFIRMED) {
                    return $locked;
                }

                if ($locked->status === MpReportImport::STATUS_FAILED || $locked->report_type === MpReportImport::TYPE_UNSUPPORTED) {
                    throw new InvalidArgumentException('No es posible confirmar una importación fallida o de formato no soportado.');
                }

                $metaCheck = is_array($locked->summary_meta) ? $locked->summary_meta : [];
                if ((bool) ($metaCheck['requires_account_confirmation'] ?? false) && ! $accountOwnershipConfirmed) {
                    throw new InvalidArgumentException('El reporte no contiene identificador de cuenta (USER_ID/SELLER_ID); se requiere confirmación explícita de pertenencia de cuenta antes de importar.');
                }

                $account = $locked->meliAccount;
                $eventsCreated = 0;
                $linksCreated = 0;
                $duplicates = 0;
                $reopenedCases = [];

                foreach ($locked->rows as $row) {
                    if (in_array($row->row_status, [
                        MpReportImportRow::STATUS_REJECTED,
                        MpReportImportRow::STATUS_AMBIGUOUS,
                        MpReportImportRow::STATUS_DUPLICATE,
                    ], true)) {
                        if ($row->row_status === MpReportImportRow::STATUS_DUPLICATE) {
                            $duplicates++;
                        }

                        continue;
                    }

                    if ($row->recognition_scope === 'non_economic' || $row->idempotency_key === null) {
                        continue;
                    }

                    $res = $this->persistSingleNormalizedRow([
                        'report_type' => $locked->report_type,
                        'row_status' => $row->row_status,
                        'movement_category' => $row->movement_category,
                        'recognition_scope' => $row->recognition_scope,
                        'source_id' => $row->source_id,
                        'external_reference' => $row->external_reference,
                        'order_id' => $row->order_id,
                        'meli_order_id' => $row->meli_order_id,
                        'idempotency_key' => $row->idempotency_key,
                        'gross_amount_cents' => $row->gross_amount_cents,
                        'net_amount_cents' => $row->net_amount_cents,
                        'fee_amount_cents' => $row->fee_amount_cents,
                        'shipping_amount_cents' => $row->shipping_amount_cents,
                        'tax_amount_cents' => $row->tax_amount_cents,
                        'currency_id' => $row->currency_id,
                        'event_date' => $row->event_date,
                        'accounting_period' => $row->accounting_period,
                        'payload' => $row->payload ?? [],
                    ], $account, $actor);

                    $eventsCreated += $res['created'];
                    $linksCreated += $res['links_created'];
                    if ($res['skipped'] > 0) {
                        $duplicates++;
                        $row->forceFill(['row_status' => MpReportImportRow::STATUS_DUPLICATE])->save();
                    }
                    if ($res['event_id'] !== null) {
                        $row->forceFill(['financial_source_event_id' => $res['event_id']])->save();
                    }
                    foreach ($res['reopened_case_ids'] as $cid) {
                        $reopenedCases[$cid] = true;
                    }
                }

                $meta = is_array($locked->summary_meta) ? $locked->summary_meta : [];
                $meta['reopened_return_case_ids'] = array_keys($reopenedCases);

                $locked->forceFill([
                    'status' => MpReportImport::STATUS_CONFIRMED,
                    'duplicate_rows' => $duplicates,
                    'events_created' => $eventsCreated,
                    'links_created' => $linksCreated,
                    'confirmed_by_user_id' => $actor->id,
                    'confirmed_at' => Carbon::now(),
                    'summary_meta' => $meta,
                ])->save();

                return $locked->fresh(['rows', 'meliAccount', 'confirmedBy']);
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Lista historial de importaciones autorizadas (estrictamente solo lectura).
     *
     * @return list<array<string, mixed>>
     */
    public function listImportsForUser(User $user, ?int $accountId = null): array
    {
        if (! Schema::hasTable('mp_report_imports')) {
            return [];
        }

        $query = MpReportImport::query()
            ->with(['meliAccount:id,nickname', 'user:id,name', 'confirmedBy:id,name'])
            ->orderByDesc('id')
            ->limit(25);

        if (! $user->isAdmin()) {
            $allowed = MeliAccount::query()->where('user_id', $user->id)->pluck('id')->all();
            if ($allowed === []) {
                return [];
            }
            $query->whereIn('meli_account_id', $allowed);
        }

        if ($accountId !== null) {
            $query->where('meli_account_id', $accountId);
        }

        return $query->get()->map(fn (MpReportImport $imp) => [
            'id' => $imp->id,
            'meli_account_id' => $imp->meli_account_id,
            'account_nickname' => $imp->meliAccount?->nickname ?? ('Cuenta #'.$imp->meli_account_id),
            'report_type' => $imp->report_type,
            'original_filename' => $imp->original_filename,
            'file_sha256' => substr($imp->file_sha256, 0, 12),
            'currency_id' => $imp->currency_id,
            'period_from' => $imp->period_from?->toDateString(),
            'period_to' => $imp->period_to?->toDateString(),
            'status' => $imp->status,
            'total_rows' => $imp->total_rows,
            'valid_rows' => $imp->valid_rows,
            'duplicate_rows' => $imp->duplicate_rows,
            'rejected_rows' => $imp->rejected_rows,
            'matched_rows' => $imp->matched_rows,
            'unmatched_rows' => $imp->unmatched_rows,
            'ambiguous_rows' => $imp->ambiguous_rows,
            'events_created' => $imp->events_created,
            'links_created' => $imp->links_created,
            'user_name' => $imp->user?->name ?? 'Sistema',
            'confirmed_by_name' => $imp->confirmedBy?->name,
            'confirmed_at' => $imp->confirmed_at?->format('d/m/Y H:i'),
            'created_at' => $imp->created_at?->format('d/m/Y H:i'),
        ])->values()->all();
    }

    /**
     * Motor streaming línea por línea con validación estricta de formato oficial MP México.
     *
     * @return array<string, mixed>
     */
    private function streamParseFile(string $filePath, MeliAccount $account, int $maxFileBytes, int $maxRows): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new InvalidArgumentException('El archivo CSV no existe o no es legible.');
        }

        $size = (int) (filesize($filePath) ?: 0);
        if ($size <= 0) {
            throw new InvalidArgumentException('El archivo CSV está vacío.');
        }
        if ($size > $maxFileBytes) {
            throw new InvalidArgumentException("El archivo excede el límite máximo permitido ({$maxFileBytes} bytes).");
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el archivo CSV.');
        }

        try {
            $firstLineRaw = fgets($handle);
            if ($firstLineRaw === false) {
                throw new InvalidArgumentException('El archivo CSV no contiene encabezados.');
            }

            $encoding = 'UTF-8';
            if (str_starts_with($firstLineRaw, "\xEF\xBB\xBF")) {
                $firstLineRaw = substr($firstLineRaw, 3);
                $encoding = 'UTF-8-BOM';
            } elseif (! mb_check_encoding($firstLineRaw, 'UTF-8')) {
                $firstLineRaw = mb_convert_encoding($firstLineRaw, 'UTF-8', 'Windows-1252');
                $encoding = 'Windows-1252';
            }

            $delimiter = $this->detectDelimiter($firstLineRaw);
            $rawHeaders = str_getcsv($firstLineRaw, $delimiter);
            $headers = array_map(static fn ($h) => strtoupper(trim((string) $h)), $rawHeaders);

            $reportType = $this->detectOfficialReportType($headers);
            if ($reportType === MpReportImport::TYPE_UNSUPPORTED) {
                return [
                    'report_type' => MpReportImport::TYPE_UNSUPPORTED,
                    'encoding' => $encoding,
                    'delimiter' => $delimiter,
                    'headers' => $headers,
                    'has_account_evidence' => false,
                    'currency_id' => null,
                    'period_from' => null,
                    'period_to' => null,
                    'fatal_error' => 'Encabezados no reconocidos como formato oficial soportado de Mercado Pago México (Liberaciones o Todas las transacciones).',
                    'counts' => ['total' => 0, 'valid' => 0, 'duplicate' => 0, 'rejected' => 0, 'matched' => 0, 'unmatched' => 0, 'ambiguous' => 0],
                    'totals_by_category' => [],
                    'rows' => [],
                ];
            }

            $rows = [];
            $seenKeysInFile = [];
            $counts = ['total' => 0, 'valid' => 0, 'duplicate' => 0, 'rejected' => 0, 'matched' => 0, 'unmatched' => 0, 'ambiguous' => 0];
            $totalsByCategory = [];
            $minDate = null;
            $maxDate = null;
            $detectedCurrency = 'MXN';
            $rowNumber = 1;
            $hasAccountEvidence = false;

            while (($line = fgets($handle)) !== false) {
                if (trim($line) === '') {
                    continue;
                }

                $rowNumber++;
                $counts['total']++;
                if ($counts['total'] > $maxRows) {
                    throw new InvalidArgumentException("El archivo supera el límite máximo de {$maxRows} filas permitidas por importación.");
                }

                if ($encoding === 'Windows-1252' || ! mb_check_encoding($line, 'UTF-8')) {
                    $line = mb_convert_encoding($line, 'UTF-8', 'Windows-1252');
                }

                $cols = str_getcsv($line, $delimiter);
                $assoc = [];
                foreach ($headers as $idx => $key) {
                    if ($key !== '') {
                        $assoc[$key] = isset($cols[$idx]) ? trim((string) $cols[$idx]) : '';
                    }
                }

                if (trim((string) ($assoc['USER_ID'] ?? $assoc['SELLER_ID'] ?? $assoc['COLLECTOR_ID'] ?? '')) !== '') {
                    $hasAccountEvidence = true;
                }

                $normalized = $this->normalizeRow($assoc, $reportType, $rowNumber, $account, $seenKeysInFile);
                $rows[] = $normalized;

                if ($normalized['event_date'] instanceof Carbon) {
                    $dStr = $normalized['event_date']->toDateString();
                    $minDate = $minDate === null || $dStr < $minDate ? $dStr : $minDate;
                    $maxDate = $maxDate === null || $dStr > $maxDate ? $dStr : $maxDate;
                }

                if ($normalized['currency_id'] !== null) {
                    $detectedCurrency = $normalized['currency_id'];
                }

                match ($normalized['row_status']) {
                    MpReportImportRow::STATUS_MATCHED => ($counts['matched']++ && $counts['valid']++),
                    MpReportImportRow::STATUS_CASH_ONLY => $counts['valid']++,
                    MpReportImportRow::STATUS_DUPLICATE => $counts['duplicate']++,
                    MpReportImportRow::STATUS_UNMATCHED => ($counts['unmatched']++ && $counts['valid']++),
                    MpReportImportRow::STATUS_AMBIGUOUS => $counts['ambiguous']++,
                    MpReportImportRow::STATUS_REJECTED => $counts['rejected']++,
                    default => null,
                };

                if ($normalized['row_status'] !== MpReportImportRow::STATUS_REJECTED
                    && $normalized['row_status'] !== MpReportImportRow::STATUS_DUPLICATE
                    && $normalized['movement_category'] !== null) {
                    $cat = $normalized['movement_category'];
                    $totalsByCategory[$cat] = ($totalsByCategory[$cat] ?? 0) + (int) ($normalized['net_amount_cents'] ?? $normalized['gross_amount_cents'] ?? 0);
                }
            }

            return [
                'report_type' => $reportType,
                'encoding' => $encoding,
                'delimiter' => $delimiter,
                'headers' => $headers,
                'has_account_evidence' => $hasAccountEvidence,
                'currency_id' => $detectedCurrency,
                'period_from' => $minDate,
                'period_to' => $maxDate,
                'fatal_error' => null,
                'counts' => $counts,
                'totals_by_category' => array_map(static fn (int $c) => round($c / 100, 2), $totalsByCategory),
                'rows' => $rows,
            ];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<string>  $headers
     */
    private function detectOfficialReportType(array $headers): string
    {
        $set = array_flip($headers);

        // Formato oficial 1: Reporte de Liberaciones (Account Release Report)
        if (isset($set['DATE'], $set['SOURCE_ID'], $set['RECORD_TYPE'], $set['DESCRIPTION'])
            && (isset($set['NET_CREDIT_AMOUNT']) || isset($set['NET_DEBIT_AMOUNT']))) {
            return MpReportImport::TYPE_RELEASE_REPORT;
        }

        // Formato oficial 2: Reporte de Todas las Transacciones / Liquidaciones (Settlement / Account Money Report)
        if (isset($set['DATE'], $set['SOURCE_ID'], $set['TRANSACTION_TYPE'])
            && (isset($set['TRANSACTION_AMOUNT']) || isset($set['GROSS_AMOUNT']) || isset($set['SETTLEMENT_NET_AMOUNT']))) {
            return MpReportImport::TYPE_SETTLEMENT_REPORT;
        }

        return MpReportImport::TYPE_UNSUPPORTED;
    }

    /**
     * @param  array<string, string>  $assoc
     * @param  array<string, bool>  $seenKeysInFile
     * @return array<string, mixed>
     */
    private function normalizeRow(
        array $assoc,
        string $reportType,
        int $rowNumber,
        MeliAccount $account,
        array &$seenKeysInFile,
    ): array {
        $sourceId = trim((string) ($assoc['SOURCE_ID'] ?? ''));
        $externalRef = trim((string) ($assoc['EXTERNAL_REFERENCE'] ?? ''));
        $orderIdRaw = trim((string) ($assoc['ORDER_ID'] ?? ''));
        $packIdRaw = trim((string) ($assoc['PACK_ID'] ?? ''));
        $recordType = strtolower(trim((string) ($assoc['RECORD_TYPE'] ?? '')));
        $txType = strtoupper(trim((string) ($assoc['TRANSACTION_TYPE'] ?? '')));
        $description = strtolower(trim((string) ($assoc['DESCRIPTION'] ?? '')));

        // 1. Validación de cuenta contradictoria (USER_ID / SELLER_ID / COLLECTOR_ID)
        $reportUserId = trim((string) ($assoc['USER_ID'] ?? $assoc['SELLER_ID'] ?? $assoc['COLLECTOR_ID'] ?? ''));
        if ($reportUserId !== '' && filled($account->meli_user_id) && $reportUserId !== (string) $account->meli_user_id) {
            return $this->rejectedRow($rowNumber, $sourceId, $externalRef, "Cuenta incompatible: el reporte indica USER_ID={$reportUserId}, distinto de la cuenta seleccionada ({$account->meli_user_id}).");
        }

        // 2. Validación de sitio / moneda (solo MXN / MLM)
        $site = strtoupper(trim((string) ($assoc['SITE'] ?? '')));
        if ($site !== '' && $site !== 'MLM') {
            return $this->rejectedRow($rowNumber, $sourceId, $externalRef, "Sitio no soportado para México: {$site}.");
        }

        $currency = strtoupper(trim((string) ($assoc['CURRENCY_ID'] ?? $assoc['SETTLEMENT_CURRENCY'] ?? 'MXN')));
        if ($currency === '') {
            $currency = 'MXN';
        }
        if ($currency !== 'MXN') {
            return $this->rejectedRow($rowNumber, $sourceId, $externalRef, "Moneda incompatible: {$currency} (se requiere MXN).");
        }

        // 3. Fecha de operación
        $eventDate = $this->parseDate($assoc['DATE'] ?? '');
        if ($eventDate === null) {
            return $this->rejectedRow($rowNumber, $sourceId, $externalRef, 'Fecha inválida o ausente en columna DATE.');
        }

        // 4. Filas resumen de saldo (no son movimientos económicos ni de efectivo transaccional)
        $isBalanceMarker = $reportType === MpReportImport::TYPE_RELEASE_REPORT
            && (in_array($recordType, ['initial_available_balance', 'total'], true)
                || ($recordType === 'available_balance' && in_array($description, ['', 'available_balance', 'initial_available_balance', 'total'], true)));

        if ($isBalanceMarker) {
            return [
                'report_type' => $reportType,
                'row_number' => $rowNumber,
                'row_status' => MpReportImportRow::STATUS_CASH_ONLY,
                'movement_category' => 'balance_marker',
                'recognition_scope' => 'non_economic',
                'source_id' => $sourceId !== '' ? $sourceId : null,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'order_id' => null,
                'meli_order_id' => null,
                'idempotency_key' => null,
                'gross_amount_cents' => 0,
                'net_amount_cents' => 0,
                'fee_amount_cents' => null,
                'shipping_amount_cents' => null,
                'tax_amount_cents' => null,
                'currency_id' => $currency,
                'event_date' => $eventDate,
                'accounting_period' => $eventDate->format('Y-m'),
                'validation_error' => null,
                'candidate_order_ids' => null,
                'payload' => ['record_type' => $recordType, 'description' => $description],
            ];
        }

        // 5. Conversión exacta de montos decimales a centavos enteros (sin flotantes)
        // Contrastar TRANSACTION_AMOUNT (bruto oficial) vs SETTLEMENT_NET_AMOUNT (neto liquidado): nunca inferir bruto de reembolso desde neto
        $grossCents = $this->parseDecimalToCents($assoc['TRANSACTION_AMOUNT'] ?? $assoc['GROSS_AMOUNT'] ?? null);
        $feeCents = $this->parseDecimalToCents($assoc['MP_FEE_AMOUNT'] ?? null);
        $shippingCents = $this->parseDecimalToCents($assoc['SHIPPING_FEE_AMOUNT'] ?? null);
        $taxCents = $this->parseDecimalToCents($assoc['TAXES_AMOUNT'] ?? null);

        // Parsear METADATA JSON preservando EXCLUSIVAMENTE campos permitidos (sin PII)
        $safeMetadata = $this->extractSafeMetadata($assoc['METADATA'] ?? '');
        $refundSubId = (string) ($safeMetadata['refund_id'] ?? $safeMetadata['partial_refund_id'] ?? '');
        $isReleasedRaw = strtoupper(trim((string) ($assoc['IS_RELEASED'] ?? '')));
        $isReleased = $isReleasedRaw === '' ? null : ($isReleasedRaw === 'TRUE' || $isReleasedRaw === '1');
        $moneyReleaseDate = $this->parseDate($assoc['MONEY_RELEASE_DATE'] ?? '');

        if ($reportType === MpReportImport::TYPE_RELEASE_REPORT) {
            $creditCents = $this->parseDecimalToCents($assoc['NET_CREDIT_AMOUNT'] ?? null) ?? 0;
            $debitCents = $this->parseDecimalToCents($assoc['NET_DEBIT_AMOUNT'] ?? null) ?? 0;
            $netCents = $creditCents - abs($debitCents);
        } else {
            $netCents = $this->parseDecimalToCents($assoc['SETTLEMENT_NET_AMOUNT'] ?? null) ?? $grossCents ?? 0;
        }

        // 6. Clasificación de movimiento (respetando IS_RELEASED=FALSE como fondos retenidos/no liberados)
        [$category, $recognitionScope] = $this->classifyMovement($reportType, $recordType, $txType, $description);
        if ($category === 'cash_release' && $isReleased === false) {
            $category = 'funds_retained';
            $recognitionScope = 'cash_only';
        }

        // Para reembolsos/contracargos, si no existe monto bruto (TRANSACTION_AMOUNT/GROSS_AMOUNT), no asumir SETTLEMENT_NET_AMOUNT como bruto
        if (in_array($category, ['buyer_refund', 'chargeback'], true) && $grossCents === null) {
            return $this->rejectedRow($rowNumber, $sourceId, $externalRef, 'Reembolso/contracargo sin TRANSACTION_AMOUNT/GROSS_AMOUNT bruto; no se asume SETTLEMENT_NET_AMOUNT como importe bruto.');
        }

        // 7. Identificador externo estable: nunca colapsar filas sin SOURCE_ID ni registros ambiguos dentro del mismo archivo
        if ($sourceId === '') {
            return [
                'report_type' => $reportType,
                'row_number' => $rowNumber,
                'row_status' => MpReportImportRow::STATUS_AMBIGUOUS,
                'movement_category' => $category,
                'recognition_scope' => $recognitionScope,
                'source_id' => null,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'order_id' => $orderIdRaw !== '' ? $orderIdRaw : null,
                'meli_order_id' => null,
                'idempotency_key' => null,
                'gross_amount_cents' => $grossCents,
                'net_amount_cents' => $netCents,
                'fee_amount_cents' => $feeCents,
                'shipping_amount_cents' => $shippingCents,
                'tax_amount_cents' => $taxCents,
                'currency_id' => $currency,
                'event_date' => $eventDate,
                'accounting_period' => $eventDate->format('Y-m'),
                'validation_error' => 'Sin SOURCE_ID estable: se marca pendiente de revisión para evitar colapso de operaciones legítimas.',
                'candidate_order_ids' => null,
                'payload' => ['record_type' => $recordType, 'transaction_type' => $txType, 'description' => $description],
            ];
        }

        // Clave canónica cross-reporte para evitar doble conteo entre mp_release_report y mp_settlement_report
        $canonicalCategory = $category === 'chargeback' ? 'buyer_refund' : $category;
        $canonicalOpKey = hash('sha256', implode('|', [
            'mp_op',
            (string) $account->id,
            $sourceId,
            $refundSubId !== '' ? $refundSubId : 'main',
            $canonicalCategory,
            (string) abs($grossCents ?? $netCents),
        ]));

        $idempotencyKey = hash('sha256', implode('|', [
            $reportType,
            (string) $account->id,
            $sourceId,
            $refundSubId !== '' ? $refundSubId : 'main',
            $recordType !== '' ? $recordType : $txType,
            $description,
            $eventDate->toIso8601String(),
            (string) $netCents,
            (string) ($grossCents ?? 0),
        ]));

        // Si en el MISMO archivo aparecen dos filas con igual SOURCE_ID, fecha e importe sin refund_id distinto,
        // marcar la segunda como AMBIGUOUS en lugar de colapsarla silenciosamente (Riesgo 1.6)
        if (isset($seenKeysInFile[$idempotencyKey])) {
            return [
                'report_type' => $reportType,
                'row_number' => $rowNumber,
                'row_status' => MpReportImportRow::STATUS_AMBIGUOUS,
                'movement_category' => $category,
                'recognition_scope' => $recognitionScope,
                'source_id' => $sourceId,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'order_id' => $orderIdRaw !== '' ? $orderIdRaw : null,
                'meli_order_id' => null,
                'idempotency_key' => null,
                'gross_amount_cents' => $grossCents,
                'net_amount_cents' => $netCents,
                'fee_amount_cents' => $feeCents,
                'shipping_amount_cents' => $shippingCents,
                'tax_amount_cents' => $taxCents,
                'currency_id' => $currency,
                'event_date' => $eventDate,
                'accounting_period' => $eventDate->format('Y-m'),
                'validation_error' => 'Registro repetido dentro del mismo archivo con igual SOURCE_ID, fecha e importe sin identificador de reembolso distinto; requiere revisión.',
                'candidate_order_ids' => null,
                'payload' => array_merge($safeMetadata, ['canonical_operation_key' => $canonicalOpKey]),
            ];
        }
        $seenKeysInFile[$idempotencyKey] = true;

        $existsByExactKey = Schema::hasTable('financial_source_events')
            && FinancialSourceEvent::query()->where('idempotency_key', $idempotencyKey)->exists();
        $existsCrossReport = ! $existsByExactKey
            && Schema::hasTable('financial_source_events')
            && FinancialSourceEvent::query()
                ->where('meli_account_id', $account->id)
                ->whereIn('source', [MpReportImport::TYPE_RELEASE_REPORT, MpReportImport::TYPE_SETTLEMENT_REPORT])
                ->where('payment_id', $sourceId)
                ->where('event_category', $canonicalCategory)
                ->get(['payload'])
                ->contains(fn (FinancialSourceEvent $e) => ($e->payload['canonical_operation_key'] ?? null) === $canonicalOpKey);

        $isDuplicate = $existsByExactKey || $existsCrossReport;

        if ($isDuplicate) {
            return [
                'report_type' => $reportType,
                'row_number' => $rowNumber,
                'row_status' => MpReportImportRow::STATUS_DUPLICATE,
                'movement_category' => $category,
                'recognition_scope' => $recognitionScope,
                'source_id' => $sourceId,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'order_id' => $orderIdRaw !== '' ? $orderIdRaw : null,
                'meli_order_id' => null,
                'idempotency_key' => $idempotencyKey,
                'gross_amount_cents' => $grossCents,
                'net_amount_cents' => $netCents,
                'fee_amount_cents' => $feeCents,
                'shipping_amount_cents' => $shippingCents,
                'tax_amount_cents' => $taxCents,
                'currency_id' => $currency,
                'event_date' => $eventDate,
                'accounting_period' => $eventDate->format('Y-m'),
                'validation_error' => null,
                'candidate_order_ids' => null,
                'payload' => ['record_type' => $recordType, 'transaction_type' => $txType, 'description' => $description],
            ];
        }

        // Transferencias entre saldos propios / retiros bancarios: solo movimiento de efectivo, no requieren orden ML
        if (in_array($category, ['internal_transfer', 'funds_withdrawal'], true)) {
            return [
                'report_type' => $reportType,
                'row_number' => $rowNumber,
                'row_status' => MpReportImportRow::STATUS_CASH_ONLY,
                'movement_category' => $category,
                'recognition_scope' => 'cash_only',
                'source_id' => $sourceId,
                'external_reference' => $externalRef !== '' ? $externalRef : null,
                'order_id' => null,
                'meli_order_id' => null,
                'idempotency_key' => $idempotencyKey,
                'gross_amount_cents' => $grossCents,
                'net_amount_cents' => $netCents,
                'fee_amount_cents' => $feeCents,
                'shipping_amount_cents' => $shippingCents,
                'tax_amount_cents' => $taxCents,
                'currency_id' => $currency,
                'event_date' => $eventDate,
                'accounting_period' => $eventDate->format('Y-m'),
                'validation_error' => null,
                'candidate_order_ids' => null,
                'payload' => ['record_type' => $recordType, 'transaction_type' => $txType, 'description' => $description],
            ];
        }

        // 8. Conciliación verificable con órdenes ML (NUNCA por importe + fecha)
        $match = $this->matchOrderForAccount($account, $orderIdRaw, $packIdRaw, $externalRef, $sourceId);

        $rowStatus = match ($match['status']) {
            'matched' => MpReportImportRow::STATUS_MATCHED,
            'ambiguous' => MpReportImportRow::STATUS_AMBIGUOUS,
            default => MpReportImportRow::STATUS_UNMATCHED,
        };

        return [
            'report_type' => $reportType,
            'row_number' => $rowNumber,
            'row_status' => $rowStatus,
            'movement_category' => $category,
            'recognition_scope' => $recognitionScope,
            'source_id' => $sourceId,
            'external_reference' => $externalRef !== '' ? $externalRef : null,
            'order_id' => $match['order_id'] ?? ($orderIdRaw !== '' ? $orderIdRaw : null),
            'meli_order_id' => $match['meli_order_id'],
            'idempotency_key' => $idempotencyKey,
            'gross_amount_cents' => $grossCents,
            'net_amount_cents' => $netCents,
            'fee_amount_cents' => $feeCents,
            'shipping_amount_cents' => $shippingCents,
            'tax_amount_cents' => $taxCents,
            'currency_id' => $currency,
            'event_date' => $eventDate,
            'accounting_period' => $eventDate->format('Y-m'),
            'validation_error' => $rowStatus === MpReportImportRow::STATUS_AMBIGUOUS
                ? 'Múltiples órdenes candidatas para esta referencia; requiere revisión manual.'
                : null,
            'candidate_order_ids' => $match['candidates'],
            'payload' => array_merge($safeMetadata, array_filter([
                'record_type' => $recordType !== '' ? $recordType : null,
                'transaction_type' => $txType !== '' ? $txType : null,
                'description' => $description !== '' ? $description : null,
                'match_method' => $match['method'],
                'canonical_operation_key' => $canonicalOpKey,
                'is_released' => $isReleased,
                'money_release_date' => $moneyReleaseDate?->toIso8601String(),
            ], static fn ($v) => $v !== null)),
        ];
    }

    /**
     * Extrae únicamente campos no-PII permitidos desde la columna METADATA (JSON).
     *
     * @return array<string, mixed>
     */
    private function extractSafeMetadata(string $rawJson): array
    {
        $clean = trim($rawJson);
        if ($clean === '' || ($clean[0] !== '{' && $clean[0] !== '[')) {
            return [];
        }

        $decoded = json_decode($clean, true);
        if (! is_array($decoded)) {
            return [];
        }

        $allowed = ['refund_id', 'partial_refund_id', 'return_id', 'claim_id', 'order_id', 'pack_id', 'reason'];
        $safe = [];
        foreach ($allowed as $key) {
            if (isset($decoded[$key]) && is_scalar($decoded[$key]) && trim((string) $decoded[$key]) !== '') {
                $safe[$key] = substr(trim((string) $decoded[$key]), 0, 100);
            }
        }

        return $safe;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyMovement(string $reportType, string $recordType, string $txType, string $description): array
    {
        if ($reportType === MpReportImport::TYPE_SETTLEMENT_REPORT) {
            return match ($txType) {
                'SETTLEMENT' => ['cash_release', 'cash_only'],
                'REFUND' => ['buyer_refund', 'economic_and_cash'],
                'CHARGEBACK' => ['chargeback', 'economic_and_cash'],
                'DISPUTE' => ['funds_retained', 'cash_only'],
                'WITHDRAWAL' => ['funds_withdrawal', 'cash_only'],
                'CASHBACK' => ['platform_bonus', 'economic_and_cash'],
                'SETTLEMENT_SHIPPING', 'REFUND_SHIPPING' => ['shipping_cash', 'cash_only'],
                default => ['unclassified', 'non_economic'],
            };
        }

        // Reporte de Liberaciones (RECORD_TYPE + DESCRIPTION)
        if ($recordType === 'block' || str_contains($description, 'reserve_for_dispute') || $description === 'mediation') {
            return ['funds_retained', 'cash_only'];
        }
        if ($recordType === 'unblock') {
            return ['funds_unblocked', 'cash_only'];
        }
        if (in_array($description, ['withdrawal', 'payout', 'reserve_for_payout'], true)) {
            return ['funds_withdrawal', 'cash_only'];
        }
        if (in_array($description, ['transfer', 'account_fund', 'money_transfer'], true)) {
            return ['internal_transfer', 'cash_only'];
        }
        if ($description === 'refund') {
            return ['buyer_refund', 'economic_and_cash'];
        }
        if ($description === 'chargeback') {
            return ['chargeback', 'economic_and_cash'];
        }
        if (in_array($description, ['cashback', 'bonus'], true)) {
            return ['platform_bonus', 'economic_and_cash'];
        }
        if (in_array($description, ['shipping', 'shipping_fee'], true)) {
            return ['shipping_cash', 'cash_only'];
        }
        if (str_contains($description, 'tax') || str_contains($description, 'withholding')) {
            return ['tax_cash', 'cash_only'];
        }
        if ($recordType === 'release' && in_array($description, ['payment', 'sale', ''], true)) {
            return ['cash_release', 'cash_only'];
        }

        return ['unclassified', 'non_economic'];
    }

    /**
     * Concilia estrictamente dentro de la cuenta seleccionada por identificadores verificables.
     *
     * @return array{status: string, meli_order_id: ?int, order_id: ?string, method: ?string, candidates: ?list<string>}
     */
    private function matchOrderForAccount(
        MeliAccount $account,
        string $orderIdRaw,
        string $packIdRaw,
        string $externalRef,
        string $sourceId,
    ): array {
        // 1. Order ID explícito
        if ($orderIdRaw !== '') {
            $found = MeliOrder::query()
                ->where('meli_account_id', $account->id)
                ->where('order_id', $orderIdRaw)
                ->get(['id', 'order_id']);
            if ($found->count() === 1) {
                return ['status' => 'matched', 'meli_order_id' => $found->first()->id, 'order_id' => $found->first()->order_id, 'method' => 'order_id', 'candidates' => null];
            }
        }

        // 2. External reference / Pack ID (si hay múltiples órdenes en el pack -> ambiguo)
        foreach ([$externalRef, $packIdRaw] as $refCandidate) {
            if ($refCandidate === '') {
                continue;
            }
            $byOrderOrPack = MeliOrder::query()
                ->where('meli_account_id', $account->id)
                ->where(function ($q) use ($refCandidate): void {
                    $q->where('order_id', $refCandidate)
                        ->orWhere('pack_id', $refCandidate);
                })
                ->get(['id', 'order_id']);

            if ($byOrderOrPack->count() === 1) {
                return ['status' => 'matched', 'meli_order_id' => $byOrderOrPack->first()->id, 'order_id' => $byOrderOrPack->first()->order_id, 'method' => 'external_reference_or_pack', 'candidates' => null];
            }
            if ($byOrderOrPack->count() > 1) {
                return ['status' => 'ambiguous', 'meli_order_id' => null, 'order_id' => null, 'method' => 'pack_multiple_candidates', 'candidates' => $byOrderOrPack->pluck('order_id')->map('strval')->values()->all()];
            }
        }

        // 3. Payment ID (SOURCE_ID) en financial_source_events o raw.payments de la misma cuenta
        if ($sourceId !== '') {
            if (Schema::hasTable('financial_source_events')) {
                $evOrderIds = FinancialSourceEvent::query()
                    ->where('meli_account_id', $account->id)
                    ->where('payment_id', $sourceId)
                    ->whereNotNull('meli_order_id')
                    ->pluck('meli_order_id')
                    ->unique()
                    ->values();

                if ($evOrderIds->count() === 1) {
                    $ord = MeliOrder::query()->where('meli_account_id', $account->id)->find($evOrderIds->first(), ['id', 'order_id']);
                    if ($ord !== null) {
                        return ['status' => 'matched', 'meli_order_id' => $ord->id, 'order_id' => $ord->order_id, 'method' => 'payment_id_ledger', 'candidates' => null];
                    }
                } elseif ($evOrderIds->count() > 1) {
                    $cands = MeliOrder::query()->whereIn('id', $evOrderIds)->pluck('order_id')->map('strval')->values()->all();

                    return ['status' => 'ambiguous', 'meli_order_id' => null, 'order_id' => null, 'method' => 'payment_id_multiple', 'candidates' => $cands];
                }
            }

            // Buscar en meli_orders.raw (solo de la misma cuenta) por payment id exacto
            $rawCandidates = MeliOrder::query()
                ->where('meli_account_id', $account->id)
                ->where('raw', 'like', '%'.$sourceId.'%')
                ->get(['id', 'order_id', 'raw'])
                ->filter(function (MeliOrder $o) use ($sourceId): bool {
                    $payments = is_array($o->raw['payments'] ?? null) ? $o->raw['payments'] : [];
                    foreach ($payments as $p) {
                        if (is_array($p) && (string) ($p['id'] ?? '') === $sourceId) {
                            return true;
                        }
                    }

                    return false;
                })
                ->values();

            if ($rawCandidates->count() === 1) {
                return ['status' => 'matched', 'meli_order_id' => $rawCandidates->first()->id, 'order_id' => $rawCandidates->first()->order_id, 'method' => 'payment_id_raw', 'candidates' => null];
            }
            if ($rawCandidates->count() > 1) {
                return ['status' => 'ambiguous', 'meli_order_id' => null, 'order_id' => null, 'method' => 'payment_id_raw_multiple', 'candidates' => $rawCandidates->pluck('order_id')->map('strval')->values()->all()];
            }
        }

        return ['status' => 'unmatched', 'meli_order_id' => null, 'order_id' => null, 'method' => null, 'candidates' => null];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{created: int, skipped: int, links_created: int, event_id: ?int, meli_order_id: ?int, reopened_case_ids: list<int>}
     */
    private function persistSingleNormalizedRow(array $row, MeliAccount $account, ?User $actor): array
    {
        $category = (string) ($row['movement_category'] ?? 'unclassified');
        $isAuthoritativeEconomic = in_array($category, ['buyer_refund', 'chargeback', 'platform_bonus'], true);
        $eventRole = $isAuthoritativeEconomic
            ? FinancialSourceEvent::ROLE_AUTHORITATIVE
            : FinancialSourceEvent::ROLE_INFORMATIVE;

        // Para buyer_refund/chargeback usar el monto de reembolso efectivo (abs de net o gross)
        $amountCents = (int) ($row['net_amount_cents'] ?? $row['gross_amount_cents'] ?? 0);
        if (in_array($category, ['buyer_refund', 'chargeback'], true)) {
            $refundMag = abs((int) ($row['gross_amount_cents'] ?? $row['net_amount_cents'] ?? 0));
            $amountCents = -$refundMag;
        }

        $eventDate = $row['event_date'] instanceof Carbon ? $row['event_date'] : Carbon::now();
        $source = (string) ($row['report_type'] ?? MpReportImport::TYPE_RELEASE_REPORT);

        $event = FinancialSourceEvent::query()->firstOrCreate(
            ['idempotency_key' => $row['idempotency_key']],
            [
                'meli_account_id' => $account->id,
                'meli_order_id' => $row['meli_order_id'] ?? null,
                'order_id' => $row['order_id'] ?? null,
                'payment_id' => $row['source_id'] ?? null,
                'source' => $source,
                'external_event_id' => 'mp:'.($row['source_id'] ?? 'unknown').':'.$category,
                'event_role' => $eventRole,
                'event_category' => $category === 'chargeback' ? 'buyer_refund' : $category,
                'movement_type' => strtoupper($category),
                'movement_subtype' => $category === 'chargeback' ? 'CHARGEBACK' : strtoupper($row['recognition_scope'] ?? 'CASH_ONLY'),
                'amount_cents' => $amountCents,
                'raw_amount_cents' => (int) ($row['gross_amount_cents'] ?? $amountCents),
                'currency_id' => $row['currency_id'] ?? 'MXN',
                'currency_source' => 'mp_official_report',
                'event_date' => $eventDate,
                'accounting_period' => $row['accounting_period'] ?? $eventDate->format('Y-m'),
                'observed_at' => Carbon::now(),
                'reconciliation_status' => $category === 'unclassified' ? 'unclassified' : 'reconciled',
                'revision_number' => 1,
                'payload' => array_merge(is_array($row['payload'] ?? null) ? $row['payload'] : [], array_filter([
                    'fee_amount_cents' => $row['fee_amount_cents'] ?? null,
                    'shipping_amount_cents' => $row['shipping_amount_cents'] ?? null,
                    'tax_amount_cents' => $row['tax_amount_cents'] ?? null,
                    'recognition_scope' => $row['recognition_scope'] ?? 'cash_only',
                ], static fn ($v) => $v !== null)),
            ]
        );

        if (! $event->wasRecentlyCreated) {
            return ['created' => 0, 'skipped' => 1, 'links_created' => 0, 'event_id' => $event->id, 'meli_order_id' => $event->meli_order_id, 'reopened_case_ids' => []];
        }

        $linksCreated = 0;
        $reopenedIds = [];
        $meliOrderId = $event->meli_order_id;

        if ($meliOrderId !== null) {
            // 1. Vincular con ML Billing para prevenir doble conteo de comisiones/envíos/retenciones
            $billingAuthEvents = FinancialSourceEvent::query()
                ->where('meli_account_id', $account->id)
                ->where('meli_order_id', $meliOrderId)
                ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                ->where('event_role', FinancialSourceEvent::ROLE_AUTHORITATIVE)
                ->get();

            if ($billingAuthEvents->isNotEmpty() && in_array($category, ['cash_release', 'shipping_cash', 'tax_cash', 'platform_bonus'], true)) {
                $primaryBilling = $billingAuthEvents->first();
                $link = FinancialReconciliationLink::query()->firstOrCreate(
                    [
                        'informative_event_id' => $event->id,
                        'authoritative_event_id' => $primaryBilling->id,
                        'link_type' => self::LINK_TYPE_MP_BILLING_CASH_MATCH,
                    ],
                    [
                        'meli_account_id' => $account->id,
                        'meli_order_id' => $meliOrderId,
                        'reconciled_amount_cents' => abs($amountCents),
                        'notes' => 'Movimiento de efectivo MP vinculado a ML Billing para evitar doble deducción económica.',
                        'reconciled_at' => Carbon::now(),
                    ]
                );
                if ($link->wasRecentlyCreated) {
                    $linksCreated++;
                }
            }

            // 2. Registrar trazabilidad de importación MP sin afirmar liquidación completa de efectivo
            // (Hallazgo H3: la cobertura monetaria completa se evalúa en OrderConsolidatedEconomicsService).
            if (in_array($category, ['cash_release', 'buyer_refund', 'chargeback', 'funds_retained', 'funds_unblocked'], true)) {
                $rec = MeliOrderFinancialReconciliation::query()->where('meli_order_id', $meliOrderId)->first();
                if ($rec !== null) {
                    $meta = is_array($rec->summary_meta) ? $rec->summary_meta : [];
                    $meta['mp_cash_events_imported'] = true;
                    $meta['cash_settlement_source'] = $source;
                    if (in_array($category, ['funds_retained', 'chargeback'], true)) {
                        $meta['cash_settlement_confirmed'] = false;
                    }
                    $rec->forceFill(['summary_meta' => $meta])->save();
                }
            }

            // 3. Evaluar reapertura auditada si un expediente de devolución ya estaba conciliado
            if ($actor !== null && in_array($category, ['buyer_refund', 'chargeback', 'platform_bonus'], true) && Schema::hasTable('return_cases')) {
                $conciliatedCases = ReturnCase::query()
                    ->where('meli_account_id', $account->id)
                    ->where('meli_order_id', $meliOrderId)
                    ->where('status', ReturnCase::STATUS_CONCILIADO)
                    ->get();

                foreach ($conciliatedCases as $rc) {
                    $this->returnCaseService->reopenForAdjustment(
                        $rc,
                        $actor,
                        "Ajuste posterior importado desde Mercado Pago ({$category}, SOURCE_ID={$event->payment_id})."
                    );
                    $reopenedIds[] = $rc->id;
                }
            }
        }

        return [
            'created' => 1,
            'skipped' => 0,
            'links_created' => $linksCreated,
            'event_id' => $event->id,
            'meli_order_id' => $meliOrderId,
            'reopened_case_ids' => $reopenedIds,
        ];
    }

    /**
     * Convierte un monto decimal en texto a centavos enteros exactos sin errores de punto flotante.
     */
    public function parseDecimalToCents(?string $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $clean = trim(str_replace(['$', ' '], '', $raw));
        if ($clean === '') {
            return null;
        }

        // Quitar separadores de miles si existen (ej. 1,234.56)
        if (preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $clean)) {
            $clean = str_replace(',', '', $clean);
        } elseif (preg_match('/^-?\d+,\d{1,2}$/', $clean)) {
            // Formato decimal con coma (ej. 123,45)
            $clean = str_replace(',', '.', $clean);
        }

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $clean, $m)) {
            return null;
        }

        $sign = $m[1] === '-' ? -1 : 1;
        $whole = (int) $m[2];
        $frac = $m[3] ?? '00';
        $fracPadded = str_pad(substr($frac, 0, 2), 2, '0', STR_PAD_RIGHT);
        $cents = ($whole * 100) + (int) $fracPadded;

        // Redondeo exacto si viene un 3er dígito decimal >= 5
        if (strlen($frac) >= 3 && (int) $frac[2] >= 5) {
            $cents++;
        }

        return $sign * $cents;
    }

    private function detectDelimiter(string $headerLine): string
    {
        $commas = substr_count($headerLine, ',');
        $semicolons = substr_count($headerLine, ';');

        return $semicolons > $commas ? ';' : ',';
    }

    private function parseDate(string $value): ?Carbon
    {
        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        try {
            return Carbon::parse($clean);
        } catch (\Throwable) {
            return null;
        }
    }

    private function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace(['\\', '/'], '/', $filename));
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? 'reporte_mp.csv';

        return substr($clean, 0, 180);
    }

    /**
     * @return array<string, mixed>
     */
    private function rejectedRow(int $rowNumber, string $sourceId, string $externalRef, string $error): array
    {
        return [
            'report_type' => null,
            'row_number' => $rowNumber,
            'row_status' => MpReportImportRow::STATUS_REJECTED,
            'movement_category' => null,
            'recognition_scope' => 'non_economic',
            'source_id' => $sourceId !== '' ? $sourceId : null,
            'external_reference' => $externalRef !== '' ? $externalRef : null,
            'order_id' => null,
            'meli_order_id' => null,
            'idempotency_key' => null,
            'gross_amount_cents' => null,
            'net_amount_cents' => null,
            'fee_amount_cents' => null,
            'shipping_amount_cents' => null,
            'tax_amount_cents' => null,
            'currency_id' => null,
            'event_date' => null,
            'accounting_period' => null,
            'validation_error' => $error,
            'candidate_order_ids' => null,
            'payload' => null,
        ];
    }

    private function assertMpImportEnabled(string $actionLabel): void
    {
        if (! (bool) config('profitability.mp_import_enabled', false)) {
            throw new ProfitabilityFeatureDisabledException(
                "{$actionLabel} está deshabilitada en modo de consulta y auditoría (PROFITABILITY_MP_IMPORT_ENABLED=false).",
                'mp_import_enabled',
            );
        }
    }
}
