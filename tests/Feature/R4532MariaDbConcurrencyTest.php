<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use App\Services\SyscomOrderFromMeliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\TestCase;

class R4532MariaDbConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function requireMariaDb(): void
    {
        $driver = DB::connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            $this->markTestSkipped("V01 MariaDB concurrency test skipped under '{$driver}' driver; run with MariaDB dev instance.");
        }
    }

    private function createIndependentPdo(): PDO
    {
        $cfg = config('database.connections.'.config('database.default'));
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $cfg['host'],
            $cfg['port'],
            $cfg['database'],
        );

        return new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_AUTOCOMMIT => true,
        ]);
    }

    public function test_mariadb_version_lock_for_update_database_cache_lock_and_pre_post_claim(): void
    {
        $this->requireMariaDb();

        $pdo = DB::connection()->getPdo();
        $this->assertSame('mysql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $ver = (string) DB::selectOne('SELECT VERSION() AS ver')->ver;
        $this->assertStringContainsString('MariaDB', $ver);

        config()->set('cache.default', 'database');
        config()->set('services.syscom.access_token', 'fake-syscom-token');
        config()->set('syscom.orders_from_meli.enabled', true);
        config()->set('syscom.orders_from_meli.metodo_pago_id', '5');
        config()->set('syscom.orders_from_meli.uso_cfdi_id', 'G03');
        config()->set('syscom.orders_from_meli.sucursal_codigo', '26');
        config()->set('syscom.orders_from_meli.use_sync_lock', true);

        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-1',
            'refresh_token' => 'ref-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $order = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => '2000088800000001',
            'status' => 'paid',
            'raw' => ['id' => '2000088800000001', 'date_created' => now()->subMinutes(5)->toIso8601String()],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        // Verificar SELECT ... FOR UPDATE real entre dos conexiones PDO independientes en MariaDB
        $connA = $this->createIndependentPdo();
        $connB = $this->createIndependentPdo();
        $connB->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $connA->beginTransaction();
        $stmtA = $connA->prepare('SELECT id FROM meli_orders WHERE id = ? FOR UPDATE');
        $stmtA->execute([$order->id]);
        $this->assertNotFalse($stmtA->fetch());

        $lockWaitTriggered = false;
        try {
            $connB->beginTransaction();
            $stmtB = $connB->prepare('SELECT id FROM meli_orders WHERE id = ? FOR UPDATE');
            $stmtB->execute([$order->id]);
        } catch (\PDOException $e) {
            $lockWaitTriggered = str_contains($e->getMessage(), 'Lock wait timeout') || (int) $e->getCode() === 1205;
        } finally {
            if ($connB->inTransaction()) {
                $connB->rollBack();
            }
            if ($connA->inTransaction()) {
                $connA->rollBack();
            }
        }
        $this->assertTrue($lockWaitTriggered, 'MariaDB InnoDB debe bloquear SELECT ... FOR UPDATE desde una segunda conexión independiente.');

        // Verificar pre-POST claim + expiración de database cache lock en MariaDB
        $service = app(SyscomOrderFromMeliService::class);
        $postCount = 0;

        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => function () use ($owner, $order, $service, &$postCount) {
                $postCount++;
                Cache::store('database')->lock('syscom:ml-order:2000088800000001')->forceRelease();
                $service->syncIfEligible($owner, MeliOrder::query()->find($order->id));

                return Http::response([
                    'resumen' => ['folio_pedido' => '576-3333333/26-API'],
                    'orden_compra' => 'ML-2000088800000001',
                ], 200);
            },
        ]);

        $service->syncIfEligible($owner, $order);
        $this->assertSame(1, $postCount);
        $this->assertSame('576-3333333/26-API', $order->fresh()->syscom_order_folio);
    }
}
