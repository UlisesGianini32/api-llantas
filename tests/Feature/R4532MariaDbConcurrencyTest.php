<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\MeliPublication;
use App\Models\User;
use App\Services\SyscomOrderFromMeliService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Tests\TestCase;

class R4532MariaDbConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    private static bool $migratedOnce = false;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = DB::connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql' && ! self::$migratedOnce) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$migratedOnce = true;
        }
    }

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

    private function configureSyscomOrderTesting(): void
    {
        config()->set('cache.default', 'database');
        config()->set('services.syscom.access_token', 'fake-syscom-token');
        config()->set('services.syscom.base_url', 'https://developers.syscom.mx/api/v1');
        config()->set('syscom.orders_from_meli.enabled', true);
        config()->set('syscom.orders_from_meli.metodo_pago_id', '5');
        config()->set('syscom.orders_from_meli.uso_cfdi_id', 'G03');
        config()->set('syscom.orders_from_meli.sucursal_codigo', '26');
        config()->set('syscom.orders_from_meli.use_sync_lock', true);
        config()->set('syscom.orders_from_meli.require_meli_account', true);
        config()->set('syscom.orders_from_meli.allowed_meli_account_ids', []);
        config()->set('syscom.orders_from_meli.sync_after', '');
        config()->set('syscom.orders_from_meli.max_order_age_hours', 72);
        config()->set('syscom.orders_from_meli.verify_stock_before_retry', false);
        config()->set('syscom.orders_from_meli.verify_remote_meli_order_before_retry', false);
    }

    private function createPaidOrderFixture(string $orderId): array
    {
        $owner = User::factory()->create();
        $account = MeliAccount::create([
            'user_id' => $owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'MARKETMAX',
            'access_token' => 'tok-mariadb-1',
            'refresh_token' => 'ref-mariadb-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $order = MeliOrder::create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'raw' => ['id' => $orderId, 'date_created' => now()->subMinutes(5)->toIso8601String()],
        ]);

        MeliOrderItem::create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM6043523618',
            'sku' => 'SYSCOM-183737',
            'quantity' => 1,
            'unit_price' => 1363.45,
        ]);

        return [$owner, $account, $order->fresh(['items', 'meliAccount.user'])];
    }

    /**
     * V01.1: Confirmar MariaDB real (SELECT VERSION()), migraciones aditivas, índices y
     * compatibilidad con filas históricas (valores NULL).
     */
    public function test_v01_mariadb_version_additive_migrations_and_legacy_row_compatibility(): void
    {
        $this->requireMariaDb();

        $pdo = DB::connection()->getPdo();
        $this->assertSame('mysql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

        $row = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS ver');
        $this->assertStringContainsString('MariaDB', (string) $row->ver);
        $this->assertSame('sbs_r453_v01_test', (string) $row->db);

        // Confirmar índices aditivos creados en INFORMATION_SCHEMA
        $orderIndexes = collect(DB::select("SHOW INDEX FROM meli_orders"))
            ->pluck('Key_name')
            ->unique()
            ->all();
        $this->assertContains('meli_orders_syscom_error_code_idx', $orderIndexes);
        $this->assertContains('meli_orders_syscom_next_retry_idx', $orderIndexes);

        $pubIndexes = collect(DB::select("SHOW INDEX FROM meli_publications"))
            ->pluck('Key_name')
            ->unique()
            ->all();
        $this->assertContains('meli_pub_syscom_sync_pending_idx', $pubIndexes);

        // Compatibilidad con datos existentes (inserción sin nuevas columnas)
        $user = User::factory()->create();
        $legacyPubId = DB::table('meli_publications')->insertGetId([
            'user_id' => $user->id,
            'sku' => 'SYSCOM-183737',
            'mlm' => 'MLM-LEGACY-V01',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $legacyPub = MeliPublication::query()->find($legacyPubId);
        $this->assertNotNull($legacyPub);
        $this->assertSame(0, (int) $legacyPub->syscom_sync_version);
        $this->assertNull($legacyPub->syscom_sync_pending_at);
        $this->assertNull($legacyPub->syscom_stock_applied_at);
    }

    /**
     * V01.2: SELECT ... FOR UPDATE real entre dos conexiones PDO independientes + Cache locks compartidos en `database`.
     */
    public function test_v01_select_for_update_and_shared_database_cache_locks(): void
    {
        $this->requireMariaDb();
        $this->configureSyscomOrderTesting();

        [, , $order] = $this->createPaidOrderFixture('2000088800000001');

        // 1) SELECT ... FOR UPDATE entre 2 conexiones PDO independientes en MariaDB InnoDB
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

        // 2) Cache locks compartidos en tabla `cache_locks` (CACHE_STORE=database)
        $lockKey = 'syscom:ml-order:2000088800000001';
        $lock1 = Cache::store('database')->lock($lockKey, 60);
        $lock2 = Cache::store('database')->lock($lockKey, 60);

        $this->assertTrue($lock1->get());
        $this->assertFalse($lock2->get(), 'Un segundo proceso no debe adquirir el mismo database cache lock mientras está activo.');
        $this->assertGreaterThanOrEqual(1, DB::table('cache_locks')->where('key', 'like', '%2000088800000001%')->count());

        $lock1->release();
        $this->assertTrue($lock2->get(), 'Tras liberar el database cache lock, el siguiente proceso puede adquirirlo.');
        $lock2->release();
    }

    /**
     * V01.3: Persistencia de intención pre-POST visible desde conexión independiente +
     * expiración de cache lock en vuelo + bloqueo de segundo intento concurrente + asignación manual bloqueada.
     */
    public function test_v01_pre_post_intent_cache_lock_expiration_and_concurrent_purchase_prevention(): void
    {
        $this->requireMariaDb();
        $this->configureSyscomOrderTesting();

        [$owner, , $order] = $this->createPaidOrderFixture('2000088800000002');
        $service = app(SyscomOrderFromMeliService::class);
        $postCount = 0;

        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => function () use ($owner, $order, $service, &$postCount) {
                $postCount++;

                // Verificar desde conexión PDO independiente que la intención durable ya fue COMMITTED en MariaDB
                $observerPdo = $this->createIndependentPdo();
                $stmt = $observerPdo->prepare('SELECT syscom_order_error_code, syscom_order_error, syscom_order_attempt_count FROM meli_orders WHERE id = ?');
                $stmt->execute([$order->id]);
                $persisted = $stmt->fetch(PDO::FETCH_ASSOC);

                $this->assertSame(SyscomOrderFromMeliService::CODE_AMBIGUOUS, $persisted['syscom_order_error_code']);
                $this->assertStringStartsWith(SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX, (string) $persisted['syscom_order_error']);
                $this->assertSame(1, (int) $persisted['syscom_order_attempt_count']);

                // Asignación manual de folio mientras el database cache lock está activo -> 409
                $manualDuringFlight = $service->assignManualFolioSafely($owner, $order, '576-1111111/26-API');
                $this->assertFalse($manualDuringFlight['ok']);
                $this->assertSame(409, $manualDuringFlight['http_status']);

                // Simular expiración del database cache lock mientras el POST sigue en vuelo
                Cache::store('database')->lock('syscom:ml-order:2000088800000002')->forceRelease();

                // Segundo worker intenta comprar la misma orden -> bloqueado por intención durable en MariaDB
                $service->syncIfEligible($owner, MeliOrder::query()->find($order->id));

                // Reintento manual concurrente -> también bloqueado (409 AMBIGUOUS_MANUAL_VERIFY)
                $retryDuringFlight = $service->retryOrderSafely($owner, MeliOrder::query()->find($order->id));
                $this->assertFalse($retryDuringFlight['ok']);
                $this->assertSame(409, $retryDuringFlight['http_status']);

                return Http::response([
                    'resumen' => ['folio_pedido' => '576-3333333/26-API'],
                    'orden_compra' => 'ML-2000088800000002',
                ], 200);
            },
        ]);

        $service->syncIfEligible($owner, $order);

        $this->assertSame(1, $postCount, 'Nunca debe enviarse un segundo POST en MariaDB aunque expire el cache lock.');
        $order->refresh();
        $this->assertSame('576-3333333/26-API', $order->syscom_order_folio);
        $this->assertNotNull($order->syscom_order_synced_at);
        $this->assertNull($order->syscom_order_error);
    }

    /**
     * V01.4: Interrupción del proceso tras POST simulado, fallo al persistir folio y recuperación manual segura + MANUAL_HOLD.
     */
    public function test_v01_crash_after_post_db_persist_failure_and_manual_hold_in_mariadb(): void
    {
        $this->requireMariaDb();
        $this->configureSyscomOrderTesting();

        [$owner, , $orderCrash] = $this->createPaidOrderFixture('2000088800000003');
        [$owner2, , $orderHold] = $this->createPaidOrderFixture('2000088800000004');
        $service = app(SyscomOrderFromMeliService::class);

        // 1) Simular interrupción abrupta (crash / timeout fatal) después de iniciar POST
        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => static function (): never {
                throw new RuntimeException('Simulated worker crash / fatal socket reset mid-POST');
            },
        ]);

        $service->syncIfEligible($owner, $orderCrash);
        $orderCrash->refresh();

        $this->assertNull($orderCrash->syscom_order_folio);
        $this->assertNull($orderCrash->syscom_order_synced_at);
        $this->assertTrue($service->hasAmbiguousError($orderCrash));

        // Cualquier nuevo intento automático o manual queda bloqueado (cero duplicación)
        $retryBlocked = $service->retryOrderSafely($owner, $orderCrash);
        $this->assertFalse($retryBlocked['ok']);
        $this->assertSame(409, $retryBlocked['http_status']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_AMBIGUOUS, $retryBlocked['code']);

        // Tras verificación humana en portal SYSCOM, asignación manual de folio recupera la orden limpiamente
        $manualOk = $service->assignManualFolioSafely($owner, $orderCrash, '576-4444444/26-API');
        $this->assertTrue($manualOk['ok']);
        $this->assertSame('576-4444444/26-API', $orderCrash->fresh()->syscom_order_folio);

        // 2) MANUAL_HOLD en MariaDB bloquea sin falsificar attempt_count y preserva raw/historial
        $orderHold->update([
            'syscom_order_attempt_count' => 1,
            'syscom_order_raw' => ['error' => 'Productos sin existencia en la cotización'],
        ]);
        $service->applyManualHold($orderHold, 'Retención manual V01 verificada en MariaDB.', $owner2->id);
        $orderHold->refresh();

        $this->assertTrue($service->hasManualHold($orderHold));
        $this->assertSame(1, (int) $orderHold->syscom_order_attempt_count);
        $this->assertSame(['error' => 'Productos sin existencia en la cotización'], $orderHold->syscom_order_raw);
        $this->assertFalse($service->canAutoRetry($orderHold));

        $holdRetry = $service->retryOrderSafely($owner2, $orderHold);
        $this->assertFalse($holdRetry['ok']);
        $this->assertSame(409, $holdRetry['http_status']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_MANUAL_HOLD, $holdRetry['code']);
    }

    /**
     * V01.5: Fallo de base de datos al persistir el folio tras HTTP 200 válido en MariaDB —
     * la guardia durable pre-POST (`AMBIGUOUS_MANUAL_VERIFY`) permanece comprometida en MariaDB
     * e impide compras duplicadas.
     */
    public function test_v01_db_persist_failure_after_http_200_folio_preserves_pre_post_guard_in_mariadb(): void
    {
        $this->requireMariaDb();
        $this->configureSyscomOrderTesting();

        [$owner, , $order] = $this->createPaidOrderFixture('2000088800000005');
        $service = app(SyscomOrderFromMeliService::class);
        $failNextSave = false;

        MeliOrder::saving(static function (MeliOrder $m) use (&$failNextSave, $order): void {
            if ($failNextSave && (int) $m->id === (int) $order->id) {
                throw new RuntimeException('Simulated MariaDB connection lost while persisting folio');
            }
        });

        Http::fake([
            'https://developers.syscom.mx/api/v1/carrito/generar' => function () use (&$failNextSave) {
                // Activar fallo de BD justo después de recibir HTTP 200 con folio válido
                $failNextSave = true;

                return Http::response([
                    'resumen' => ['folio_pedido' => '576-5555555/26-API'],
                    'orden_compra' => 'ML-2000088800000005',
                ], 200);
            },
        ]);

        try {
            $service->syncIfEligible($owner, $order);
        } finally {
            $failNextSave = false;
        }

        // Verificar desde conexión PDO independiente que la guardia durable pre-POST sigue en MariaDB
        $observerPdo = $this->createIndependentPdo();
        $stmt = $observerPdo->prepare('SELECT syscom_order_folio, syscom_order_synced_at, syscom_order_error_code, syscom_order_error FROM meli_orders WHERE id = ?');
        $stmt->execute([$order->id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNull($row['syscom_order_folio']);
        $this->assertNull($row['syscom_order_synced_at']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_AMBIGUOUS, $row['syscom_order_error_code']);
        $this->assertStringStartsWith(SyscomOrderFromMeliService::AMBIGUOUS_ERROR_PREFIX, (string) $row['syscom_order_error']);

        // Un segundo intento posterior queda completamente bloqueado (cero duplicación)
        $retry = $service->retryOrderSafely($owner, $order->fresh());
        $this->assertFalse($retry['ok']);
        $this->assertSame(409, $retry['http_status']);
        $this->assertSame(SyscomOrderFromMeliService::CODE_AMBIGUOUS, $retry['code']);
    }
}
