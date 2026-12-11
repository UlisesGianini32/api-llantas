<?php

namespace Tests\Feature;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveBranchCapability;
use App\Models\AutomotiveBranchMembership;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveInventoryMovement;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliChannelQuota;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliOrder;
use App\Models\AutomotiveMeliOrderReturnReceipt;
use App\Models\AutomotiveMeliOrderSyncFailure;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotiveMeliQuotaLocation;
use App\Models\AutomotivePart;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\BranchCatalogAccess;
use App\Services\Autopartes\Meli\AutomotiveMeliReservationService;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * P0-03 & P0-04: Suite real de concurrencia multiproceso sobre MariaDB 10.5.29 aislada.
 *
 * - Usa procesos PHP independientes (proc_open) con conexiones MariaDB separadas.
 * - Usa una barrera de sincronización en disco para garantizar contienda real simultánea.
 * - Si AUTOPARTES_MARIADB_TEST_ENABLED=true y el entorno no es MariaDB 10.5.29 válido, FALLA el gate (nunca omite silenciosamente).
 * - Si AUTOPARTES_MARIADB_TEST_ENABLED=false (ej. ejecución local SQLite), omite honestamente las pruebas.
 */
class AutopartesMeliMariaDbConcurrencyTest extends TestCase
{
    private function requireIsolatedMariaDb10529(): void
    {
        $enabled = filter_var(env('AUTOPARTES_MARIADB_TEST_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
        if (! $enabled) {
            $this->markTestSkipped(
                'Requiere MariaDB 10.5.29 aislada (AUTOPARTES_MARIADB_TEST_ENABLED=true). SQLite secuencial no demuestra concurrencia real.'
            );
        }

        $coreDriver = DB::connection()->getDriverName();
        $autoDriver = DB::connection('autopartes')->getDriverName();
        if (! in_array($coreDriver, ['mysql', 'mariadb'], true) || ! in_array($autoDriver, ['mysql', 'mariadb'], true)) {
            $this->fail("Gate MariaDB fallido: drivers efectivos core={$coreDriver}, autopartes={$autoDriver} (se requiere mysql/mariadb).");
        }

        $coreDb = (string) DB::connection()->getDatabaseName();
        $autoDb = (string) DB::connection('autopartes')->getDatabaseName();
        if (! str_contains(strtolower($coreDb), 'test') || ! str_contains(strtolower($autoDb), 'test') || strcasecmp($coreDb, $autoDb) === 0) {
            $this->fail("Gate MariaDB fallido: bases inválidas o compartidas (core={$coreDb}, autopartes={$autoDb}).");
        }

        $coreUser = (string) config('database.connections.'.config('database.default').'.username', '');
        $autoUser = (string) config('database.connections.autopartes.username', '');
        if ($coreUser === '' || $autoUser === '' || strcasecmp($coreUser, $autoUser) === 0) {
            $this->fail("Gate MariaDB fallido: se requieren usuarios SQL distintos para core ({$coreUser}) y autopartes ({$autoUser}).");
        }

        $versionRow = DB::connection('autopartes')->selectOne('SELECT VERSION() AS v');
        $version = (string) ($versionRow->v ?? '');
        if (! str_contains($version, '10.5.29')) {
            $this->fail("Gate MariaDB fallido: se requiere MariaDB 10.5.29 exacta, detectada '{$version}'.");
        }

        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
    }

    /**
     * Lanza procesos PHP independientes sincronizados por barrera de archivo para forzar colisión real.
     *
     * @param  array<int, string>  $scripts
     * @return array<int, array{exit_code: int, stdout: string, stderr: string}>
     */
    private function runSynchronizedPhpWorkers(array $scripts): array
    {
        $basePath = base_path();
        $barrierDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'auto_barrier_'.Str::random(10);
        mkdir($barrierDir, 0777, true);
        $goFile = $barrierDir.DIRECTORY_SEPARATOR.'GO';
        $total = count($scripts);

        $procs = [];
        $pipesList = [];

        foreach ($scripts as $idx => $phpCode) {
            $readyFile = $barrierDir.DIRECTORY_SEPARATOR."ready_{$idx}";
            $readyEsc = addslashes($readyFile);
            $goEsc = addslashes($goFile);
            $baseEsc = addslashes($basePath);

            $bootstrap = <<<PHP
require '{$baseEsc}/vendor/autoload.php';
\$app = require '{$baseEsc}/bootstrap/app.php';
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
file_put_contents('{$readyEsc}', '1');
\$deadline = microtime(true) + 10.0;
while (!file_exists('{$goEsc}') && microtime(true) < \$deadline) {
    usleep(5000);
}
{$phpCode}
PHP;
            $cmd = [PHP_BINARY, '-r', $bootstrap];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, $basePath);
            $this->assertIsResource($proc, "No se pudo lanzar proceso hijo {$idx}");
            fclose($pipes[0]);
            $procs[$idx] = $proc;
            $pipesList[$idx] = $pipes;
        }

        // Esperar hasta que todos los workers estén bootstrapped y en la barrera
        $waitDeadline = microtime(true) + 12.0;
        while (microtime(true) < $waitDeadline) {
            $readyCount = 0;
            for ($i = 0; $i < $total; $i++) {
                if (file_exists($barrierDir.DIRECTORY_SEPARATOR."ready_{$i}")) {
                    $readyCount++;
                }
            }
            if ($readyCount === $total) {
                break;
            }
            usleep(10000);
        }

        // Liberar la barrera simultáneamente para todos los procesos
        file_put_contents($goFile, 'GO');

        $results = [];
        foreach ($procs as $idx => $proc) {
            $stdout = stream_get_contents($pipesList[$idx][1]) ?: '';
            $stderr = stream_get_contents($pipesList[$idx][2]) ?: '';
            fclose($pipesList[$idx][1]);
            fclose($pipesList[$idx][2]);
            $exitCode = proc_close($proc);
            $results[$idx] = [
                'exit_code' => $exitCode,
                'stdout' => trim($stdout),
                'stderr' => trim($stderr),
            ];
        }

        // Limpiar archivos de barrera
        foreach (glob($barrierDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($barrierDir);

        return $results;
    }

    /** @return array{branch: AutomotiveBranch, loc: AutomotiveLocation, user: User, accA: MeliAccount, accB: MeliAccount, part: AutomotivePart} */
    private function seedScenarioContext(int $physicalQty = 1): array
    {
        $suffix = Str::lower(Str::random(6));
        $branch = AutomotiveBranch::query()->create([
            'code' => 'C'.strtoupper($suffix),
            'name' => 'Sucursal Conc '.$suffix,
            'is_active' => true,
        ]);
        $loc = AutomotiveLocation::query()->create([
            'branch_id' => $branch->id,
            'code' => 'LOC-'.$suffix,
            'name' => 'Ubicacion '.$suffix,
            'type' => 'reception',
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'name' => 'Op Conc '.$suffix,
            'email' => "conc-{$suffix}@test.local",
            'password' => bcrypt('secret123'),
            'role' => User::ROLE_BRANCH_RESTRICTED,
        ]);
        $membership = AutomotiveBranchMembership::create([
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
        foreach ([
            BranchCatalogAccess::MELI_VIEW,
            BranchCatalogAccess::MELI_EDIT,
            BranchCatalogAccess::MELI_APPROVE,
            BranchCatalogAccess::MELI_PUBLISH,
            BranchCatalogAccess::MELI_QUOTA_MANAGE,
            BranchCatalogAccess::MELI_PUBLICATIONS_MANAGE,
            BranchCatalogAccess::MELI_RECONCILE,
            BranchCatalogAccess::POS_SELL,
        ] as $cap) {
            AutomotiveBranchCapability::create([
                'branch_user_id' => $membership->id,
                'capability' => $cap,
            ]);
        }

        $accA = MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => '91'.rand(100000, 999999),
            'nickname' => 'ACC_A_'.$suffix,
            'access_token' => 'tok-a',
            'expires_at' => now()->addHours(4),
        ]);
        $accB = MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => '92'.rand(100000, 999999),
            'nickname' => 'ACC_B_'.$suffix,
            'access_token' => 'tok-b',
            'expires_at' => now()->addHours(4),
        ]);

        $part = AutomotivePart::query()->create([
            'code' => 'PART-'.$suffix,
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => 'PART-'.$suffix,
            'manufacturer_part_number' => 'PART-'.$suffix,
            'description' => 'Autoparte concurrencia '.$suffix,
            'allow_receipt' => true,
            'is_active' => true,
        ]);

        AutomotiveInventoryBalance::query()->create([
            'branch_id' => $branch->id,
            'automotive_part_id' => $part->id,
            'automotive_location_id' => $loc->id,
            'physical_quantity' => $physicalQty,
            'reserved_quantity' => 0,
        ]);

        return compact('branch', 'loc', 'user', 'accA', 'accB', 'part');
    }

    public function test_00_mariadb_10_5_29_exact_version_and_isolated_users(): void
    {
        $this->requireIsolatedMariaDb10529();

        $versionRow = DB::connection('autopartes')->selectOne('SELECT VERSION() AS v');
        $this->assertStringContainsString('10.5.29', (string) ($versionRow->v ?? ''));
    }

    public function test_01_concurrent_publications_same_sku_prevent_duplicates(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(5);
        $sku = 'HMO-DUP-'.Str::upper(Str::random(6));

        $worker = static function (int $branchId, int $partId, int $accId, string $sellerId, string $sku, string $idem): string {
            return <<<PHP
try {
    App\\Models\\AutomotiveMeliPublication::create([
        'branch_id' => {$branchId},
        'automotive_part_id' => {$partId},
        'meli_account_id' => {$accId},
        'seller_id' => '{$sellerId}',
        'stable_sku' => '{$sku}',
        'published_price_mxn' => '299.00',
        'local_status' => App\\Models\\AutomotiveMeliPublication::STATUS_VALIDATED,
        'idempotency_key' => '{$idem}',
    ]);
    echo 'CREATED';
    exit(0);
} catch (Illuminate\\Database\\UniqueConstraintViolationException \$e) {
    echo 'DUPLICATE_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER_ERROR:' . get_class(\$e) . ':' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($ctx['branch']->id, $ctx['part']->id, $ctx['accA']->id, $ctx['accA']->meli_user_id, $sku, Str::uuid()->toString()),
            $worker($ctx['branch']->id, $ctx['part']->id, $ctx['accA']->id, $ctx['accA']->meli_user_id, $sku, Str::uuid()->toString()),
        ]);

        $created = count(array_filter($results, fn ($r) => $r['stdout'] === 'CREATED'));
        $blocked = count(array_filter($results, fn ($r) => $r['stdout'] === 'DUPLICATE_BLOCKED'));
        $this->assertSame(1, $created, json_encode($results));
        $this->assertSame(1, $blocked, json_encode($results));
        $this->assertSame(1, AutomotiveMeliPublication::where('stable_sku', $sku)->count());
    }

    public function test_02_concurrent_allocations_two_accounts_on_last_unit(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(1);

        $pubA = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'stable_sku' => 'SKU-A-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);
        $pubB = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accB']->id,
            'seller_id' => $ctx['accB']->meli_user_id,
            'stable_sku' => 'SKU-B-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $worker = static function (int $branchId, int $partId, int $accId, int $pubId, int $userId): string {
            return <<<PHP
try {
    \$svc = app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class);
    \$svc->allocateChannelQuota(
        App\\Models\\AutomotiveBranch::findOrFail({$branchId}),
        App\\Models\\AutomotivePart::findOrFail({$partId}),
        {$accId},
        1,
        App\\Models\\User::findOrFail({$userId}),
        App\\Models\\AutomotiveMeliPublication::findOrFail({$pubId})
    );
    echo 'ALLOCATED';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'STOCK_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . get_class(\$e) . ':' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($ctx['branch']->id, $ctx['part']->id, $ctx['accA']->id, $pubA->id, $ctx['user']->id),
            $worker($ctx['branch']->id, $ctx['part']->id, $ctx['accB']->id, $pubB->id, $ctx['user']->id),
        ]);

        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'ALLOCATED')), json_encode($results));
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'STOCK_BLOCKED')), json_encode($results));

        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $this->assertSame(1, (int) $bal->physical_quantity);
        $this->assertSame(1, (int) $bal->reserved_quantity);
        $this->assertSame(1, (int) AutomotiveMeliQuotaLocation::where('automotive_part_id', $ctx['part']->id)->sum('allocated_quantity'));
    }

    public function test_03_concurrent_pos_sale_and_meli_allocation_on_last_unit(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(1);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'stable_sku' => 'SKU-POS-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $meliWorker = <<<PHP
try {
    \$svc = app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class);
    \$svc->allocateChannelQuota(
        App\\Models\\AutomotiveBranch::findOrFail({$ctx['branch']->id}),
        App\\Models\\AutomotivePart::findOrFail({$ctx['part']->id}),
        {$ctx['accA']->id},
        1,
        App\\Models\\User::findOrFail({$ctx['user']->id}),
        App\\Models\\AutomotiveMeliPublication::findOrFail({$pub->id})
    );
    echo 'MELI_OK';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'MELI_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . \$e->getMessage();
    exit(3);
}
PHP;

        // Simula descuento transaccional POS con lockForUpdate sobre la misma fila de balance
        $posWorker = <<<PHP
try {
    App\\Models\\AutopartesModel::transaction(function () {
        \$bal = App\\Models\\AutomotiveInventoryBalance::query()
            ->where('branch_id', {$ctx['branch']->id})
            ->where('automotive_part_id', {$ctx['part']->id})
            ->where('automotive_location_id', {$ctx['loc']->id})
            ->lockForUpdate()
            ->firstOrFail();
        \$available = (int) \$bal->physical_quantity - (int) \$bal->reserved_quantity;
        if (\$available < 1) {
            throw Illuminate\\Validation\\ValidationException::withMessages(['pos' => 'Sin stock disponible']);
        }
        \$bal->physical_quantity = (int) \$bal->physical_quantity - 1;
        \$bal->save();
    });
    echo 'POS_OK';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'POS_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . \$e->getMessage();
    exit(3);
}
PHP;

        $results = $this->runSynchronizedPhpWorkers([$meliWorker, $posWorker]);
        $winners = count(array_filter($results, fn ($r) => in_array($r['stdout'], ['MELI_OK', 'POS_OK'], true)));
        $blocked = count(array_filter($results, fn ($r) => in_array($r['stdout'], ['MELI_BLOCKED', 'POS_BLOCKED'], true)));

        $this->assertSame(1, $winners, json_encode($results));
        $this->assertSame(1, $blocked, json_encode($results));

        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $this->assertGreaterThanOrEqual(0, (int) $bal->physical_quantity);
        $this->assertLessThanOrEqual((int) $bal->physical_quantity, (int) $bal->reserved_quantity);
    }

    public function test_03b_real_pos_sale_service_and_meli_allocation_on_last_unit(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(1);
        $suffix = Str::lower(Str::random(6));

        // Configurar política comercial POS, precio aprobado, vendedor, caja y turno abierto reales
        $policy = $ctx['branch']->ensureDefaultCommercialPolicy();
        $policy->update([
            'pos_sales_enabled' => true,
            'fiscal_policy_validated' => true,
        ]);

        \App\Models\AutomotivePartBranchSetting::create([
            'automotive_part_id' => $ctx['part']->id,
            'branch_id' => $ctx['branch']->id,
            'primary_location_id' => $ctx['loc']->id,
            'is_sellable' => true,
            'sale_price_mxn' => '250.00',
            'price_status' => \App\Models\AutomotivePartBranchSetting::PRICE_STATUS_APPROVED,
            'sale_blocked' => false,
        ]);

        $seller = \App\Models\AutomotiveSeller::create([
            'branch_id' => $ctx['branch']->id,
            'code' => 'VEND-'.$suffix,
            'full_name' => 'Vendedor POS '.$suffix,
            'is_active' => true,
        ]);

        $register = \App\Models\AutomotiveCashRegister::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_location_id' => $ctx['loc']->id,
            'code' => 'CAJA-'.$suffix,
            'name' => 'Caja POS '.$suffix,
            'is_active' => true,
        ]);

        $shift = \App\Models\AutomotivePosShift::create([
            'folio' => 'SHF-'.strtoupper($suffix),
            'branch_id' => $ctx['branch']->id,
            'cash_register_id' => $register->id,
            'automotive_location_id' => $ctx['loc']->id,
            'cashier_id' => $ctx['user']->id,
            'status' => \App\Models\AutomotivePosShift::STATUS_OPEN,
            'opening_cash' => '500.00',
            'opened_at' => now(),
        ]);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'stable_sku' => 'SKU-REALPOS-'.$suffix,
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $meliWorker = <<<PHP
try {
    \$svc = app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class);
    \$svc->allocateChannelQuota(
        App\\Models\\AutomotiveBranch::findOrFail({$ctx['branch']->id}),
        App\\Models\\AutomotivePart::findOrFail({$ctx['part']->id}),
        {$ctx['accA']->id},
        1,
        App\\Models\\User::findOrFail({$ctx['user']->id}),
        App\\Models\\AutomotiveMeliPublication::findOrFail({$pub->id})
    );
    echo 'MELI_OK';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'MELI_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . get_class(\$e) . ':' . \$e->getMessage();
    exit(3);
}
PHP;

        $idemPos = 'pos-conc-'.Str::random(12);
        $realPosWorker = <<<PHP
try {
    \$posSvc = app(App\\Services\\Autopartes\\AutomotivePosSaleService::class);
    \$posSvc->confirmSale(
        App\\Models\\AutomotiveBranch::findOrFail({$ctx['branch']->id}),
        [
            'idempotency_key' => '{$idemPos}',
            'automotive_pos_shift_id' => {$shift->id},
            'seller_id' => {$seller->id},
            'payment_method' => 'cash',
            'amount_tendered' => '250.00',
            'items' => [
                [
                    'automotive_part_id' => {$ctx['part']->id},
                    'location_id' => {$ctx['loc']->id},
                    'quantity' => 1,
                ],
            ],
        ],
        App\\Models\\User::findOrFail({$ctx['user']->id})
    );
    echo 'POS_REAL_OK';
    exit(0);
} catch (App\\Exceptions\\InventoryInsufficientStockException|Illuminate\\Validation\\ValidationException \$e) {
    echo 'POS_REAL_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . get_class(\$e) . ':' . \$e->getMessage();
    exit(3);
}
PHP;

        $results = $this->runSynchronizedPhpWorkers([$meliWorker, $realPosWorker]);
        $winners = count(array_filter($results, fn ($r) => in_array($r['stdout'], ['MELI_OK', 'POS_REAL_OK'], true)));
        $blocked = count(array_filter($results, fn ($r) => in_array($r['stdout'], ['MELI_BLOCKED', 'POS_REAL_BLOCKED'], true)));

        $this->assertSame(1, $winners, json_encode($results));
        $this->assertSame(1, $blocked, json_encode($results));

        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $this->assertGreaterThanOrEqual(0, (int) $bal->physical_quantity);
        $this->assertLessThanOrEqual((int) $bal->physical_quantity, (int) $bal->reserved_quantity);
    }

    public function test_04_concurrent_two_meli_orders_on_last_quota_unit(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(3);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'mlm_id' => 'MLM-LAST-'.Str::random(6),
            'stable_sku' => 'SKU-ORD-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        app(AutomotiveMeliReservationService::class)
            ->allocateChannelQuota($ctx['branch'], $ctx['part'], $ctx['accA']->id, 1, $ctx['user'], $pub);

        $ord1 = AutomotiveMeliOrder::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-C1-'.Str::random(6),
            'order_item_key' => $pub->mlm_id.':0:sku:A',
            'mlm_id' => $pub->mlm_id,
            'quantity' => 1,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);
        $ord2 = AutomotiveMeliOrder::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-C2-'.Str::random(6),
            'order_item_key' => $pub->mlm_id.':0:sku:B',
            'mlm_id' => $pub->mlm_id,
            'quantity' => 1,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);

        $worker = static function (int $orderId): string {
            return <<<PHP
try {
    \$svc = app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class);
    \$svc->commitOrderPaymentAtomically(App\\Models\\AutomotiveMeliOrder::findOrFail({$orderId}));
    echo 'COMMITTED';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'QUOTA_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([$worker($ord1->id), $worker($ord2->id)]);
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'COMMITTED')), json_encode($results));
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'QUOTA_BLOCKED')), json_encode($results));

        $quota = AutomotiveMeliChannelQuota::where('publication_id', $pub->id)->firstOrFail();
        $this->assertSame(1, (int) $quota->order_committed_quantity);
        $this->assertLessThanOrEqual((int) $quota->allocated_quantity, (int) $quota->order_committed_quantity);
    }

    public function test_05_concurrent_payment_and_cancellation_keep_atomic_consistency(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(3);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'mlm_id' => 'MLM-PC-'.Str::random(6),
            'stable_sku' => 'SKU-PC-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        app(AutomotiveMeliReservationService::class)
            ->allocateChannelQuota($ctx['branch'], $ctx['part'], $ctx['accA']->id, 1, $ctx['user'], $pub);

        $ord = AutomotiveMeliOrder::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-PC-'.Str::random(6),
            'order_item_key' => $pub->mlm_id.':0:sku:PC',
            'mlm_id' => $pub->mlm_id,
            'quantity' => 1,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);

        $payWorker = <<<PHP
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->commitOrderPaymentAtomically(App\\Models\\AutomotiveMeliOrder::findOrFail({$ord->id}));
    echo 'PAID_DONE';
    exit(0);
} catch (Throwable \$e) {
    echo 'ERR:' . \$e->getMessage();
    exit(2);
}
PHP;

        $cancelWorker = <<<PHP
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->releaseOrderCommitment(App\\Models\\AutomotiveMeliOrder::findOrFail({$ord->id}), false);
    echo 'CANCEL_DONE';
    exit(0);
} catch (Throwable \$e) {
    echo 'ERR:' . \$e->getMessage();
    exit(2);
}
PHP;

        $results = $this->runSynchronizedPhpWorkers([$payWorker, $cancelWorker]);
        $this->assertSame(2, count(array_filter($results, fn ($r) => $r['exit_code'] === 0)), json_encode($results));

        $finalOrder = $ord->fresh();
        $quota = AutomotiveMeliChannelQuota::where('publication_id', $pub->id)->firstOrFail();

        // Independientemente de qué transacción ganó primero, el estado final DEBE ser cancelado y con 0 comprometido
        $this->assertSame(AutomotiveMeliOrder::STATUS_CANCELLED, $finalOrder->order_status);
        $this->assertFalse($finalOrder->reserved_from_quota);
        $this->assertSame(0, (int) $quota->order_committed_quantity);
    }

    public function test_06_concurrent_dispatch_and_quota_release_preserve_invariants(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(3);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'mlm_id' => 'MLM-DR-'.Str::random(6),
            'stable_sku' => 'SKU-DR-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PAUSED,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($ctx['branch'], $ctx['part'], $ctx['accA']->id, 2, $ctx['user'], $pub);

        $ord = AutomotiveMeliOrder::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-DR-'.Str::random(6),
            'order_item_key' => $pub->mlm_id.':0:sku:DR',
            'mlm_id' => $pub->mlm_id,
            'quantity' => 1,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);
        $resSvc->commitOrderPaymentAtomically($ord);

        $dispatchWorker = <<<PHP
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->dispatchOrderPhysicalOut(
            App\\Models\\AutomotiveMeliOrder::findOrFail({$ord->id}),
            App\\Models\\User::findOrFail({$ctx['user']->id}),
            true
        );
    echo 'DISPATCH_OK';
    exit(0);
} catch (Throwable \$e) {
    echo 'DISPATCH_ERR:' . \$e->getMessage();
    exit(2);
}
PHP;

        $releaseWorker = <<<PHP
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->allocateChannelQuota(
            App\\Models\\AutomotiveBranch::findOrFail({$ctx['branch']->id}),
            App\\Models\\AutomotivePart::findOrFail({$ctx['part']->id}),
            {$ctx['accA']->id},
            1,
            App\\Models\\User::findOrFail({$ctx['user']->id}),
            App\\Models\\AutomotiveMeliPublication::findOrFail({$pub->id})
        );
    echo 'RELEASE_OK';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'RELEASE_BLOCKED';
    exit(2);
} catch (Throwable \$e) {
    echo 'RELEASE_ERR:' . \$e->getMessage();
    exit(3);
}
PHP;

        $results = $this->runSynchronizedPhpWorkers([$dispatchWorker, $releaseWorker]);
        $this->assertSame('DISPATCH_OK', $results[0]['stdout'], json_encode($results));

        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $quota = AutomotiveMeliChannelQuota::where('publication_id', $pub->id)->firstOrFail();
        $this->assertSame(2, (int) $bal->physical_quantity);
        $this->assertGreaterThanOrEqual(0, (int) $bal->reserved_quantity);
        $this->assertLessThanOrEqual((int) $bal->physical_quantity, (int) $bal->reserved_quantity);
        $this->assertSame(0, (int) $quota->order_committed_quantity);
    }

    public function test_07_concurrent_duplicate_partial_returns_are_strictly_idempotent(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(5);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'mlm_id' => 'MLM-RET-'.Str::random(6),
            'stable_sku' => 'SKU-RET-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $resSvc = app(AutomotiveMeliReservationService::class);
        $resSvc->allocateChannelQuota($ctx['branch'], $ctx['part'], $ctx['accA']->id, 3, $ctx['user'], $pub);

        $ord = AutomotiveMeliOrder::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'publication_id' => $pub->id,
            'meli_order_id' => 'ORD-RET-'.Str::random(6),
            'order_item_key' => $pub->mlm_id.':0:sku:RET',
            'mlm_id' => $pub->mlm_id,
            'quantity' => 3,
            'order_status' => AutomotiveMeliOrder::STATUS_RECEIVED,
            'reserved_from_quota' => false,
        ]);
        $resSvc->commitOrderPaymentAtomically($ord);
        $resSvc->dispatchOrderPhysicalOut($ord->fresh(), $ctx['user'], true);
        // Stock físico ahora es 2 (5 - 3)

        $receiptKey = 'REC-PARCIAL-'.Str::random(6);
        $worker = static function (int $orderId, int $userId, int $locId, string $receiptKey): string {
            return <<<PHP
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->confirmPhysicalReturnRestock(
            App\\Models\\AutomotiveMeliOrder::findOrFail({$orderId}),
            true,
            true,
            App\\Models\\User::findOrFail({$userId}),
            1,
            {$locId},
            'CASE-DUP-01',
            '{$receiptKey}'
        );
    echo 'OK';
    exit(0);
} catch (Throwable \$e) {
    echo 'ERR:' . get_class(\$e) . ':' . \$e->getMessage();
    exit(2);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($ord->id, $ctx['user']->id, $ctx['loc']->id, $receiptKey),
            $worker($ord->id, $ctx['user']->id, $ctx['loc']->id, $receiptKey),
        ]);

        // Aunque ambos corran a la vez con la misma receipt_key (y aún queden 2 unidades pendientes de devolver),
        // solo debe sumarse 1 unidad (stock físico 2 -> 3, nunca 4) y existir 1 solo recibo/movimiento!
        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $this->assertSame(3, (int) $bal->physical_quantity, json_encode($results));
        $this->assertSame(1, (int) $ord->fresh()->returned_quantity);
        $this->assertSame(1, AutomotiveMeliOrderReturnReceipt::where('order_id', $ord->id)->where('receipt_key', $receiptKey)->count());
        $this->assertSame(1, AutomotiveInventoryMovement::where('reference_id', $ord->id)->where('type', AutomotiveInventoryMovement::RETURN)->count());
    }

    public function test_08_concurrent_ai_runs_across_branches_respect_global_groq_concurrency_limit(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctxA = $this->seedScenarioContext(1);
        $ctxB = $this->seedScenarioContext(1);
        $scopeKey = 'conc_scope_'.Str::lower(Str::random(6));

        $worker = static function (int $branchId, int $partId, int $accId, int $userId, string $scopeKey, string $hash): string {
            return <<<PHP
config()->set('autopartes.meli.ai_quota_scope_key', '{$scopeKey}');
config()->set('autopartes.meli.ai_kill_switch', false);
try {
    \$svc = app(App\\Services\\Autopartes\\Ai\\AutomotiveAiQuotaService::class);
    \$res = \$svc->acquireSlot(
        App\\Models\\AutomotiveBranch::findOrFail({$branchId}),
        {$partId},
        {$accId},
        'groq',
        'openai/gpt-oss-120b',
        'v1',
        '{$hash}',
        App\\Models\\User::findOrFail({$userId})
    );
    if (\$res['allowed'] === true) {
        usleep(250000);
        echo 'ACQUIRED';
        exit(0);
    }
    echo 'QUOTA_BUSY:' . (\$res['reason'] ?? 'blocked');
    exit(2);
} catch (Throwable \$e) {
    echo 'ERR:' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($ctxA['branch']->id, $ctxA['part']->id, $ctxA['accA']->id, $ctxA['user']->id, $scopeKey, hash('sha256', 'a-'.$scopeKey)),
            $worker($ctxB['branch']->id, $ctxB['part']->id, $ctxB['accA']->id, $ctxB['user']->id, $scopeKey, hash('sha256', 'b-'.$scopeKey)),
        ]);

        $acquired = count(array_filter($results, fn ($r) => $r['stdout'] === 'ACQUIRED'));
        $busy = count(array_filter($results, fn ($r) => str_starts_with($r['stdout'], 'QUOTA_BUSY:')));
        $this->assertSame(1, $acquired, json_encode($results));
        $this->assertSame(1, $busy, json_encode($results));
    }

    public function test_09_concurrent_edits_on_approved_draft_detect_stale_version(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(5);

        $draft = AutomotiveMeliDraft::create([
            'automotive_part_id' => $ctx['part']->id,
            'branch_id' => $ctx['branch']->id,
            'meli_account_id' => $ctx['accA']->id,
            'meli_account_scope' => $ctx['accA']->id,
            'commercial_title' => 'Título Original Aprobado',
            'verified_brand' => 'MARCA_ORIG',
            'draft_version' => 1,
            'approved_by' => $ctx['user']->id,
            'approved_at' => now(),
            'approval_status' => AutomotiveMeliDraft::APPROVAL_APPROVED,
        ]);

        $worker = static function (int $draftId, string $newTitle): string {
            return <<<PHP
try {
    App\\Models\\AutopartesModel::transaction(function () {
        \$d = App\\Models\\AutomotiveMeliDraft::query()->lockForUpdate()->findOrFail({$draftId});
        if ((int) \$d->draft_version !== 1) {
            throw Illuminate\\Validation\\ValidationException::withMessages(['draft_version' => 'Conflicto de versión']);
        }
        \$d->commercial_title = '{$newTitle}';
        \$d->draft_version = (int) \$d->draft_version + 1;
        \$d->save();
    });
    echo 'UPDATED';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'STALE_CONFLICT';
    exit(2);
} catch (Throwable \$e) {
    echo 'ERR:' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($draft->id, 'Edición Operador A'),
            $worker($draft->id, 'Edición Operador B'),
        ]);

        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'UPDATED')), json_encode($results));
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['stdout'] === 'STALE_CONFLICT')), json_encode($results));
        $this->assertSame(2, (int) $draft->fresh()->draft_version);
    }

    public function test_10_concurrent_remote_quota_reduction_blocked_with_pending_orders(): void
    {
        $this->requireIsolatedMariaDb10529();
        $ctx = $this->seedScenarioContext(5);

        $pub = AutomotiveMeliPublication::create([
            'branch_id' => $ctx['branch']->id,
            'automotive_part_id' => $ctx['part']->id,
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'mlm_id' => 'MLM-RED-'.Str::random(6),
            'stable_sku' => 'SKU-RED-'.Str::random(6),
            'published_price_mxn' => '289.00',
            'published_quantity' => 3,
            'allocated_quota' => 3,
            'local_status' => AutomotiveMeliPublication::STATUS_PUBLISHED,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        app(AutomotiveMeliReservationService::class)
            ->allocateChannelQuota($ctx['branch'], $ctx['part'], $ctx['accA']->id, 3, $ctx['user'], $pub);

        // Existe un pedido fallido pendiente de recuperación en la cuenta (P0-07 + P0-09)
        AutomotiveMeliOrderSyncFailure::create([
            'meli_account_id' => $ctx['accA']->id,
            'seller_id' => $ctx['accA']->meli_user_id,
            'meli_order_id' => 'ORD-PEND-'.Str::random(6),
            'status' => AutomotiveMeliOrderSyncFailure::STATUS_PENDING_RECOVERY,
            'attempts' => 1,
            'max_attempts' => 5,
            'last_error' => 'Timeout previo',
            'last_attempted_at' => now(),
            'has_unreserved_paid_alert' => true,
        ]);

        $worker = static function (int $branchId, int $partId, int $pubId, int $accId, int $userId): string {
            return <<<PHP
config()->set('autopartes.meli.meli_writes_enabled', true);
config()->set('autopartes.meli.active_quota_reduction_enabled', true);
config()->set('autopartes.meli.orders_processing_enabled', true);
try {
    app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class)
        ->reduceActivePublicationQuotaSafely(
            App\\Models\\AutomotiveBranch::findOrFail({$branchId}),
            App\\Models\\AutomotivePart::findOrFail({$partId}),
            App\\Models\\AutomotiveMeliPublication::findOrFail({$pubId}),
            App\\Models\\MeliAccount::findOrFail({$accId}),
            1,
            App\\Models\\User::findOrFail({$userId})
        );
    echo 'REDUCED';
    exit(0);
} catch (Illuminate\\Validation\\ValidationException \$e) {
    echo 'BLOCKED_PENDING';
    exit(2);
} catch (Throwable \$e) {
    echo 'OTHER:' . \$e->getMessage();
    exit(3);
}
PHP;
        };

        $results = $this->runSynchronizedPhpWorkers([
            $worker($ctx['branch']->id, $ctx['part']->id, $pub->id, $ctx['accA']->id, $ctx['user']->id),
            $worker($ctx['branch']->id, $ctx['part']->id, $pub->id, $ctx['accA']->id, $ctx['user']->id),
        ]);

        // Ambos procesos deben ser bloqueados (por pedido pendiente o por lock de serialización) conservando reserva intacta en 3
        $this->assertSame(0, count(array_filter($results, fn ($r) => $r['stdout'] === 'REDUCED')), json_encode($results));
        $this->assertSame(2, count(array_filter($results, fn ($r) => $r['stdout'] === 'BLOCKED_PENDING')), json_encode($results));

        $bal = AutomotiveInventoryBalance::where('automotive_part_id', $ctx['part']->id)->firstOrFail();
        $this->assertSame(3, (int) $bal->reserved_quantity);
    }
}
