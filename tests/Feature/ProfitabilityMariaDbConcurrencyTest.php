<?php

namespace Tests\Feature;

use App\Models\CommissionPayment;
use App\Models\CommissionRule;
use App\Models\CommissionSettlement;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderFinancialReconciliation;
use App\Models\MeliOrderItem;
use App\Models\MonthlyClose;
use App\Models\User;
use App\Services\Profitability\CommissionRuleService;
use App\Services\Profitability\MonthlyCloseService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

class ProfitabilityMariaDbConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function requireMariaDb(): void
    {
        $driver = DB::connection()->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            $this->markTestSkipped("Prueba específica de MariaDB omitida bajo driver '{$driver}'.");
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

    public function test_mariadb_driver_version_select_for_update_lock_nullable_uniques_atomicity_and_concurrent_payments(): void
    {
        $this->requireMariaDb();

        // 1) Evidencia directa de PDO driver y SELECT VERSION() dentro de la ejecución PHPUnit
        $pdo = DB::connection()->getPdo();
        $this->assertSame('mysql', $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $row = DB::selectOne('SELECT DATABASE() AS db, VERSION() AS ver');
        $this->assertStringContainsString('MariaDB', (string) $row->ver);
        $this->assertNotSame('api_llantas', (string) $row->db);

        // Sembrar datos sintéticos en una transacción independiente ya confirmada para probar 2 conexiones PDO reales
        $conn1 = $this->createIndependentPdo();
        $conn2 = $this->createIndependentPdo();

        $uniqueEmail = 'mdb_'.uniqid().'@synth.test';
        $conn1->exec("INSERT INTO users (name, email, password, created_at, updated_at) VALUES ('MDB User', '{$uniqueEmail}', 'x', NOW(), NOW())");
        $uid = (int) $conn1->lastInsertId();

        $conn1->exec("INSERT INTO commission_rules (beneficiary_user_id, channel, meli_account_id, rate_bps, effective_from, calculation_base, status, version, created_at, updated_at) VALUES ({$uid}, 'syscom', NULL, 1000, '2026-10-01', 'operating_profit_reconciled', 'authorized', 1, NOW(), NOW())");
        $ruleId = (int) $conn1->lastInsertId();

        $closeKey = hash('sha256', 'mdb-test-close-'.uniqid());
        $conn1->exec("INSERT INTO monthly_closes (close_key, period_ym, accounting_timezone, meli_account_id, channel, commission_rule_id, rule_version, status, currency_id, eligible_base_cents, rate_bps, calculated_commission_cents, authorized_commission_cents, paid_commission_cents, created_at, updated_at) VALUES ('{$closeKey}', '2026-10', 'America/Hermosillo', NULL, 'syscom', {$ruleId}, 1, 'aprobado', 'MXN', 100000, 1000, 10000, 10000, 0, NOW(), NOW())");
        $closeId = (int) $conn1->lastInsertId();

        $conn1->exec("INSERT INTO commission_settlements (monthly_close_id, beneficiary_user_id, meli_account_id, channel, period_ym, status, authorized_amount_cents, paid_amount_cents, remaining_amount_cents, currency_id, created_at, updated_at) VALUES ({$closeId}, {$uid}, NULL, 'syscom', '2026-10', 'authorized', 10000, 0, 10000, 'MXN', NOW(), NOW())");
        $settlementId = (int) $conn1->lastInsertId();

        try {
            // 2) Clave única en close_key y monthly_close_id con columnas nullable (meli_account_id IS NULL)
            $duplicateBlocked = false;
            try {
                $conn1->exec("INSERT INTO monthly_closes (close_key, period_ym, accounting_timezone, meli_account_id, channel, commission_rule_id, rule_version, status, currency_id, created_at, updated_at) VALUES ('{$closeKey}', '2026-10', 'America/Hermosillo', NULL, 'syscom', {$ruleId}, 1, 'borrador', 'MXN', NOW(), NOW())");
            } catch (\PDOException $e) {
                $duplicateBlocked = str_contains($e->getMessage(), 'Duplicate entry');
            }
            $this->assertTrue($duplicateBlocked, 'MariaDB debe rechazar close_key duplicado incluso con meli_account_id NULL.');

            // 3) Concurrencia real con 2 conexiones independientes y SELECT ... FOR UPDATE (bloqueo InnoDB)
            $conn2->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $conn1->beginTransaction();
            $stmt1 = $conn1->prepare('SELECT remaining_amount_cents FROM commission_settlements WHERE id = ? FOR UPDATE');
            $stmt1->execute([$settlementId]);
            $this->assertSame(10000, (int) $stmt1->fetchColumn());

            // Mientras conn1 retiene el bloqueo FOR UPDATE, conn2 debe bloquearse y fallar por lock wait timeout (1205)
            $conn2->beginTransaction();
            $lockTimeoutHit = false;
            try {
                $stmt2 = $conn2->prepare('SELECT remaining_amount_cents FROM commission_settlements WHERE id = ? FOR UPDATE');
                $stmt2->execute([$settlementId]);
            } catch (\PDOException $e) {
                $lockTimeoutHit = str_contains($e->getMessage(), 'Lock wait timeout exceeded') || (int) ($e->errorInfo[1] ?? 0) === 1205;
            } finally {
                if ($conn2->inTransaction()) {
                    $conn2->rollBack();
                }
            }
            $this->assertTrue($lockTimeoutHit, 'La conexión 2 debe bloquearse con Lock wait timeout (1205) mientras la conexión 1 sostiene SELECT FOR UPDATE.');

            // 4) Pago parcial atómico en conn1 ($60) + commit -> ahora conn2 adquiere el lock y ve saldo actualizado ($40)
            $idem1 = hash('sha256', 'mdb-pay-1-'.uniqid());
            $conn1->exec("INSERT INTO commission_payments (commission_settlement_id, idempotency_key, amount_cents, currency_id, payment_date, reference, payment_method, created_at, updated_at) VALUES ({$settlementId}, '{$idem1}', 6000, 'MXN', '2026-11-05', 'SPEI-MDB-1', 'transferencia', NOW(), NOW())");
            $conn1->exec("UPDATE commission_settlements SET paid_amount_cents = 6000, remaining_amount_cents = 4000, status = 'partially_paid' WHERE id = {$settlementId}");
            $conn1->commit();

            // 5) Idempotencia de pago por clave única en MariaDB + rollback atómico ante error en conn2
            $conn2->beginTransaction();
            $stmt2b = $conn2->prepare('SELECT remaining_amount_cents FROM commission_settlements WHERE id = ? FOR UPDATE');
            $stmt2b->execute([$settlementId]);
            $this->assertSame(4000, (int) $stmt2b->fetchColumn());

            // Intentar insertar el mismo idempotency_key debe fallar por UNIQUE y rollback debe preservar integridad
            $idemDupBlocked = false;
            try {
                $conn2->exec("UPDATE commission_settlements SET paid_amount_cents = 10000, remaining_amount_cents = 0 WHERE id = {$settlementId}");
                $conn2->exec("INSERT INTO commission_payments (commission_settlement_id, idempotency_key, amount_cents, currency_id, payment_date, reference, payment_method, created_at, updated_at) VALUES ({$settlementId}, '{$idem1}', 4000, 'MXN', '2026-11-06', 'SPEI-MDB-DUP', 'transferencia', NOW(), NOW())");
                $conn2->commit();
            } catch (\PDOException $e) {
                $idemDupBlocked = str_contains($e->getMessage(), 'Duplicate entry');
                if ($conn2->inTransaction()) {
                    $conn2->rollBack();
                }
            }
            $this->assertTrue($idemDupBlocked, 'MariaDB debe rechazar idempotency_key duplicado en commission_payments.');

            // Verificar que el rollback revirtió el UPDATE previo en commission_settlements (atomicidad InnoDB)
            $afterRollback = (int) $conn1->query("SELECT remaining_amount_cents FROM commission_settlements WHERE id = {$settlementId}")->fetchColumn();
            $this->assertSame(4000, $afterRollback, 'Rollback en InnoDB debe revertir el UPDATE de saldo al fallar el INSERT de pago.');
        } finally {
            // Limpieza de filas fuera de la transacción de RefreshDatabase
            $conn1->exec("DELETE FROM commission_payments WHERE commission_settlement_id = {$settlementId}");
            $conn1->exec("DELETE FROM commission_settlements WHERE id = {$settlementId}");
            $conn1->exec("DELETE FROM monthly_closes WHERE id = {$closeId}");
            $conn1->exec("DELETE FROM commission_rules WHERE id = {$ruleId}");
            $conn1->exec("DELETE FROM users WHERE id = {$uid}");
        }
    }
}
