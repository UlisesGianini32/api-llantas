<?php

namespace Tests\Feature;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveInventoryBalance;
use App\Models\AutomotiveLocation;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotiveMeliQuotaLocation;
use App\Models\AutomotivePart;
use App\Models\MeliAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Real multiprocess concurrency tests against an isolated MariaDB 10.5.29 instance.
 *
 * Strictly skipped when AUTOPARTES_MARIADB_TEST_ENABLED is not true or when the
 * autopartes connection is not mysql/mariadb — SQLite sequential execution must
 * never be reported as proof of real row-lock / deadlock safety.
 */
class AutopartesMeliMariaDbConcurrencyTest extends TestCase
{
    private function requireIsolatedMariaDb(): void
    {
        $enabled = filter_var(env('AUTOPARTES_MARIADB_TEST_ENABLED', false), FILTER_VALIDATE_BOOLEAN);
        if (! $enabled) {
            $this->markTestSkipped(
                'Requiere MariaDB 10.5.29 aislada (AUTOPARTES_MARIADB_TEST_ENABLED=true). SQLite secuencial no demuestra concurrencia real.'
            );
        }

        $driver = DB::connection('autopartes')->getDriverName();
        if ($driver !== 'mysql') {
            $this->markTestSkipped("Conexión autopartes actual usa driver '{$driver}'; se requiere MariaDB/MySQL.");
        }

        $coreDb = (string) DB::connection()->getDatabaseName();
        $autoDb = (string) DB::connection('autopartes')->getDatabaseName();

        if (! str_contains(strtolower($coreDb), 'test') || ! str_contains(strtolower($autoDb), 'test')) {
            $this->fail("Bloqueo de seguridad: bases conectadas ({$coreDb} / {$autoDb}) no contienen 'test' en el nombre.");
        }
    }

    /**
     * Spawn independent PHP child processes that each open their own MariaDB connection
     * and execute the given inline script concurrently.
     *
     * @param  array<int, string>  $scripts
     * @return array<int, array{exit_code: int, stdout: string, stderr: string}>
     */
    private function runConcurrentPhpWorkers(array $scripts): array
    {
        $basePath = base_path();
        $procs = [];
        $pipesList = [];

        foreach ($scripts as $idx => $phpCode) {
            $bootstrap = <<<PHP
require '{$basePath}/vendor/autoload.php';
\$app = require '{$basePath}/bootstrap/app.php';
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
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

        return $results;
    }

    public function test_mariadb_version_and_isolated_schemas(): void
    {
        $this->requireIsolatedMariaDb();

        $versionRow = DB::connection('autopartes')->selectOne('SELECT VERSION() AS v');
        $version = (string) ($versionRow->v ?? '');
        $this->assertNotEmpty($version);
        $this->assertStringContainsString('MariaDB', $version);
    }

    public function test_multiprocess_concurrent_quota_allocation_on_last_unit_prevents_oversell(): void
    {
        $this->requireIsolatedMariaDb();

        $suffix = Str::lower(Str::random(6));
        $branch = AutomotiveBranch::query()->create([
            'code' => 'T'.strtoupper($suffix),
            'name' => 'Sucursal Test '.$suffix,
            'is_active' => true,
        ]);
        $user = User::query()->create([
            'name' => 'Op Concurrencia',
            'email' => "conc-{$suffix}@test.local",
            'password' => bcrypt('secret123'),
        ]);
        $accA = MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => '991'.rand(10000, 99999),
            'nickname' => 'ACC_A_'.$suffix,
            'access_token' => 'tok-a',
            'expires_at' => now()->addHours(4),
        ]);
        $accB = MeliAccount::query()->create([
            'user_id' => $user->id,
            'meli_user_id' => '992'.rand(10000, 99999),
            'nickname' => 'ACC_B_'.$suffix,
            'access_token' => 'tok-b',
            'expires_at' => now()->addHours(4),
        ]);

        $part = AutomotivePart::query()->create([
            'code' => 'CONC-'.$suffix,
            'identity_status' => AutomotivePart::STATUS_VERIFIED,
            'item_number' => 'CONC-'.$suffix,
            'manufacturer_part_number' => 'CONC-'.$suffix,
            'description' => 'Filtro prueba concurrencia',
            'allow_receipt' => true,
            'is_active' => true,
        ]);
        $loc = AutomotiveLocation::query()->create([
            'branch_id' => $branch->id,
            'code' => 'LOC-'.$suffix,
            'name' => 'Ubicacion Concurrencia',
            'is_active' => true,
        ]);
        AutomotiveInventoryBalance::query()->create([
            'branch_id' => $branch->id,
            'automotive_part_id' => $part->id,
            'automotive_location_id' => $loc->id,
            'physical_quantity' => 1,
            'reserved_quantity' => 0,
        ]);

        $pubA = AutomotiveMeliPublication::query()->create([
            'branch_id' => $branch->id,
            'automotive_part_id' => $part->id,
            'meli_account_id' => $accA->id,
            'seller_id' => $accA->meli_user_id,
            'stable_sku' => 'AUTO-CONC-A-'.$suffix,
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);
        $pubB = AutomotiveMeliPublication::query()->create([
            'branch_id' => $branch->id,
            'automotive_part_id' => $part->id,
            'meli_account_id' => $accB->id,
            'seller_id' => $accB->meli_user_id,
            'stable_sku' => 'AUTO-CONC-B-'.$suffix,
            'published_price_mxn' => '289.00',
            'local_status' => AutomotiveMeliPublication::STATUS_DRAFT,
            'idempotency_key' => Str::uuid()->toString(),
        ]);

        $workerTemplate = static function (int $branchId, int $partId, int $accountId, int $pubId, int $userId): string {
            return <<<PHP
try {
    \$svc = app(App\\Services\\Autopartes\\Meli\\AutomotiveMeliReservationService::class);
    \$branch = App\\Models\\AutomotiveBranch::findOrFail({$branchId});
    \$part = App\\Models\\AutomotivePart::findOrFail({$partId});
    \$pub = App\\Models\\AutomotiveMeliPublication::findOrFail({$pubId});
    \$user = App\\Models\\User::findOrFail({$userId});
    \$svc->allocateChannelQuota(\$branch, \$part, {$accountId}, 1, \$user, \$pub);
    echo 'ALLOCATED';
    exit(0);
} catch (Throwable \$e) {
    echo 'REJECTED:' . \$e->getMessage();
    exit(2);
}
PHP;
        };

        $results = $this->runConcurrentPhpWorkers([
            $workerTemplate($branch->id, $part->id, $accA->id, $pubA->id, $user->id),
            $workerTemplate($branch->id, $part->id, $accB->id, $pubB->id, $user->id),
        ]);

        $allocatedCount = count(array_filter($results, fn ($r) => $r['exit_code'] === 0 && $r['stdout'] === 'ALLOCATED'));
        $rejectedCount = count(array_filter($results, fn ($r) => $r['exit_code'] !== 0));

        $this->assertSame(1, $allocatedCount, 'Exactamente 1 proceso debe obtener la última unidad física.');
        $this->assertSame(1, $rejectedCount, 'El segundo proceso concurrente debe fallar sin sobrevender.');

        $bal = AutomotiveInventoryBalance::query()
            ->where('automotive_part_id', $part->id)
            ->where('automotive_location_id', $loc->id)
            ->firstOrFail();

        $this->assertSame(1, (int) $bal->physical_quantity);
        $this->assertSame(1, (int) $bal->reserved_quantity);
        $this->assertLessThanOrEqual((int) $bal->physical_quantity, (int) $bal->reserved_quantity);

        $sumAlloc = (int) AutomotiveMeliQuotaLocation::query()
            ->where('automotive_part_id', $part->id)
            ->sum('allocated_quantity');
        $this->assertSame(1, $sumAlloc);
    }
}
