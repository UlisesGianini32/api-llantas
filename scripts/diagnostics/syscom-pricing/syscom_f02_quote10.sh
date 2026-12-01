#!/usr/bin/env bash
set -euo pipefail
umask 077

if [ "$#" -lt 1 ]; then
    echo "Uso: $0 <ruta_csv_muestra_bloque_A>" >&2
    exit 1
fi

SAMPLE_FILE="$1"
WEB_USER="mrpoolhmo.com_ht1jk7cwxsn"
PHP_BIN="/opt/plesk/php/8.4/bin/php"

if ! sudo -u "$WEB_USER" test -r "$SAMPLE_FILE"; then
    echo "ERROR: No se puede leer $SAMPLE_FILE como $WEB_USER" >&2
    exit 1
fi

TMP_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_quote10_tmp_XXXXXX.csv')
OUT_FILE=$(sudo -u "$WEB_USER" bash -c 'umask 077 && mktemp /tmp/syscom_f02_quote10_XXXXXX.csv')
trap 'sudo -u "$WEB_USER" rm -f "$TMP_FILE" 2>/dev/null || true' EXIT

if ! sudo -u "$WEB_USER" env SAMPLE_FILE="$SAMPLE_FILE" "$PHP_BIN" -d memory_limit=128M <<'PHP' | sudo -u "$WEB_USER" tee "$TMP_FILE" > /dev/null
<?php
declare(strict_types=1);

try {
    chdir('/var/www/vhosts/mrpoolhmo.com/httpdocs');
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

    Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION READ ONLY');

    $sampleFile = getenv('SAMPLE_FILE');
    if (!$sampleFile || !is_readable($sampleFile)) {
        fwrite(STDERR, "ERROR: SAMPLE_FILE no legible\n");
        exit(1);
    }

    $lines = file($sampleFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines || count($lines) < 3) {
        fwrite(STDERR, "ERROR: CSV de muestra vacio o incompleto\n");
        exit(1);
    }
    $metaLine = (string) array_shift($lines);
    if (!str_starts_with($metaLine, 'META:')) {
        fwrite(STDERR, "ERROR: CSV de muestra sin linea META valida\n");
        exit(1);
    }
    $header = str_getcsv((string) array_shift($lines));

    // Seleccionar hasta 10 productos economicos (costo_total <= 250) con identidad unica, estado activo y moneda MXN
    $candidates = [];
    foreach ($lines as $line) {
        $row = array_combine($header, str_getcsv($line));
        if (!$row) {
            continue;
        }
        if (($row['pub_match'] ?? '') !== 'UNIQUE') {
            continue;
        }
        if ((float) ($row['costo_total_mxn'] ?? 0) > 250.0) {
            continue;
        }
        if (($row['ml_status'] ?? '') !== 'active') {
            continue;
        }
        if (strcasecmp((string) ($row['currency_id'] ?? ''), 'MXN') !== 0) {
            continue;
        }
        if (
            ($row['meli_account_id'] ?? 'MISSING') === 'MISSING'
            || ($row['meli_user_id'] ?? 'MISSING') === 'MISSING'
            || ($row['category_id'] ?? 'MISSING') === 'MISSING'
            || ($row['listing_type'] ?? 'MISSING') === 'MISSING'
            || !is_numeric($row['ml_price'] ?? null)
        ) {
            continue;
        }
        $candidates[] = $row;
        if (count($candidates) >= 10) {
            break;
        }
    }

    $accIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['meli_account_id'], $candidates)));
    $accounts = $accIds !== []
        ? App\Models\MeliAccount::query()
            ->select(['id', 'meli_user_id', 'access_token', 'expires_at'])
            ->whereIn('id', $accIds)
            ->get()
            ->keyBy('id')
        : collect();

    $consecutiveErrors = 0;
    $expiredAccounts   = [];

    $safeGet = static function (string $token, string $path, array $params) use (&$consecutiveErrors): array {
        $url = 'https://api.mercadolibre.com/' . ltrim($path, '/');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            usleep(600000); // ~1.6 req/s conservador
            try {
                $resp   = Illuminate\Support\Facades\Http::withToken($token)->acceptJson()->timeout(15)->get($url, $params);
                $status = $resp->status();
                if ($status === 429 && $attempt < 3) {
                    $retryAfter = (int) ($resp->header('Retry-After') ?: ($attempt * 3));
                    sleep(min(15, max(2, $retryAfter)));
                    continue;
                }
                if ($status >= 200 && $status < 300) {
                    $consecutiveErrors = 0;
                    return ['ok' => true, 'status' => $status, 'json' => $resp->json()];
                }
                $consecutiveErrors++;
                return ['ok' => false, 'status' => $status, 'json' => null];
            } catch (\Throwable) {
                $consecutiveErrors++;
                if ($attempt < 3) {
                    sleep(2);
                    continue;
                }
                return ['ok' => false, 'status' => -1, 'json' => null];
            }
        }
        return ['ok' => false, 'status' => -1, 'json' => null];
    };

    echo "mlm,meli_account_id,meli_user_id,rango,scope,ml_status,currency_id,costo_total_mxn,logistic_type,req_scenario,req_price,req_fs,ship_http,ship_currency,ship_cost,billable_weight,lp_http,lp_currency,lp_listing_type,sale_fee,pct_fee,fixed_fee,financing_addon,verification_status,verification_notes\n";

    foreach ($candidates as $row) {
        if ($consecutiveErrors >= 3) {
            fwrite(STDERR, "ABORTED: 3 errores HTTP consecutivos\n");
            break;
        }
        $accId = (int) $row['meli_account_id'];
        if (isset($expiredAccounts[$accId])) {
            continue;
        }

        $account = $accounts->get($accId);
        $token   = (string) ($account?->access_token ?? '');
        if ($token === '' || (string) $account->meli_user_id !== (string) $row['meli_user_id']) {
            continue;
        }

        $actualPrice = round((float) $row['ml_price'], 2);
        $actualFs    = ($row['free_shipping'] === 'true');
        $candPrice   = min(289.0, max(98.0, round((float) $row['costo_total_mxn'] * 1.50 + (float) $row['min_profit_prop'] + 37.0, 2)));

        $scenarios = [
            ['actual',    $actualPrice, $actualFs],
            ['candidato', $candPrice,   false],
        ];

        foreach ($scenarios as [$label, $reqPrice, $reqFs]) {
            if ($consecutiveErrors >= 3) {
                break;
            }

            $shipRes = $safeGet($token, '/users/' . rawurlencode((string) $row['meli_user_id']) . '/shipping_options/free', array_filter([
                'item_id'         => $row['mlm'],
                'item_price'      => $reqPrice,
                'listing_type_id' => $row['listing_type'],
                'mode'            => $row['shipping_mode'] !== 'MISSING' ? $row['shipping_mode'] : null,
                'condition'       => 'new',
                'logistic_type'   => $row['logistic_type'] !== 'MISSING' ? $row['logistic_type'] : null,
                'free_shipping'   => $reqFs ? 'true' : 'false',
                'verbose'         => 'true',
            ], static fn ($v) => $v !== null && $v !== ''));

            if ($shipRes['status'] === 401) {
                $expiredAccounts[$accId] = true;
                fwrite(STDERR, "SKIP_ACCOUNT_{$accId}: HTTP 401 (no se renueva token en diagnostico)\n");
                break;
            }

            $shipCur  = (string) data_get($shipRes['json'], 'coverage.all_country.currency_id', 'null');
            $shipCost = data_get($shipRes['json'], 'coverage.all_country.list_cost', null);
            $bw       = data_get($shipRes['json'], 'coverage.all_country.billable_weight', null);

            // quantity=1 siempre (1 unidad vendida de la publicacion)
            $lpRes = $safeGet($token, '/sites/MLM/listing_prices', array_filter([
                'price'           => $reqPrice,
                'category_id'     => $row['category_id'],
                'currency_id'     => 'MXN',
                'listing_type_id' => $row['listing_type'],
                'logistic_type'   => $row['logistic_type'] !== 'MISSING' ? $row['logistic_type'] : null,
                'shipping_modes'  => $row['shipping_mode'] !== 'MISSING' ? $row['shipping_mode'] : null,
                'billable_weight' => (is_numeric($bw) && (float) $bw > 0) ? $bw : null,
                'quantity'        => 1,
            ], static fn ($v) => $v !== null && $v !== ''));

            if ($lpRes['status'] === 401) {
                $expiredAccounts[$accId] = true;
                fwrite(STDERR, "SKIP_ACCOUNT_{$accId}: HTTP 401 (no se renueva token en diagnostico)\n");
                break;
            }

            $lpJson = $lpRes['json'];
            $entry  = [];
            if (is_array($lpJson)) {
                if (array_key_exists('sale_fee_amount', $lpJson)) {
                    $entry = $lpJson;
                } else {
                    foreach (($lpJson['listing_prices'] ?? $lpJson) as $e) {
                        if (is_array($e) && (string) ($e['listing_type_id'] ?? '') === $row['listing_type']) {
                            $entry = $e;
                            break;
                        }
                    }
                }
            }

            $lpCur = (string) ($entry['currency_id'] ?? 'null');
            $lpLt  = (string) ($entry['listing_type_id'] ?? 'null');

            $reasons = [];
            if (!$shipRes['ok']) {
                $reasons[] = 'ship_http_' . $shipRes['status'];
            }
            if (strcasecmp($shipCur, 'MXN') !== 0) {
                $reasons[] = 'ship_currency_mismatch';
            }
            if (!is_numeric($shipCost)) {
                $reasons[] = 'ship_cost_missing';
            }
            if (!is_numeric($bw) || (float) $bw <= 0) {
                $reasons[] = 'billable_weight_missing';
            }
            if (!$lpRes['ok']) {
                $reasons[] = 'lp_http_' . $lpRes['status'];
            }
            if (!isset($entry['sale_fee_amount']) || !is_numeric($entry['sale_fee_amount'])) {
                $reasons[] = 'sale_fee_missing';
            }
            if ($lpLt !== 'null' && $lpLt !== $row['listing_type']) {
                $reasons[] = 'listing_type_mismatch';
            }
            if ($lpCur !== 'null' && strcasecmp($lpCur, 'MXN') !== 0) {
                $reasons[] = 'lp_currency_mismatch';
            }
            if ($label === 'candidato' && !$reqFs) {
                $reasons[] = 'buyer_paid_shipping_endpoint_requires_manual_check';
            }

            $verStatus = $reasons === [] ? 'VERIFIED' : 'UNVERIFIED';
            $verNotes  = $reasons === [] ? 'all_checks_passed' : implode(';', $reasons);

            echo implode(',', [
                $row['mlm'], $accId, $row['meli_user_id'], $row['rango'], $row['scope'],
                $row['ml_status'], $row['currency_id'], $row['costo_total_mxn'], $row['logistic_type'],
                $label, $reqPrice, $reqFs ? 'true' : 'false',
                $shipRes['status'], $shipCur, is_numeric($shipCost) ? $shipCost : 'null',
                is_numeric($bw) ? $bw : 'null',
                $lpRes['status'], $lpCur, $lpLt,
                isset($entry['sale_fee_amount']) && is_numeric($entry['sale_fee_amount']) ? $entry['sale_fee_amount'] : 'null',
                data_get($entry, 'sale_fee_details.percentage_fee', 'null'),
                data_get($entry, 'sale_fee_details.fixed_fee', 'null'),
                data_get($entry, 'sale_fee_details.financing_add_on_fee', 'null'),
                $verStatus, $verNotes
            ]) . "\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
}
PHP
then
    echo "ERROR: Bloque B fallo durante la ejecucion PHP. No se publico CSV." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

LINE1=$(sudo -u "$WEB_USER" sed -n '1p' "$TMP_FILE")
TOTAL_LINES=$(sudo -u "$WEB_USER" wc -l < "$TMP_FILE")

if [[ "$LINE1" != mlm,meli_account_id,meli_user_id,* ]] || [ "$TOTAL_LINES" -lt 2 ]; then
    echo "ERROR: CSV de Bloque B invalido o sin filas (lines=$TOTAL_LINES). No se publico resultado." >&2
    sudo -u "$WEB_USER" rm -f "$OUT_FILE"
    exit 1
fi

sudo -u "$WEB_USER" mv -f "$TMP_FILE" "$OUT_FILE"
DATA_ROWS=$((TOTAL_LINES - 1))

echo "ARCHIVO_B=$OUT_FILE"
echo "DATA_ROWS=$DATA_ROWS"
sudo -u "$WEB_USER" cat "$OUT_FILE"
