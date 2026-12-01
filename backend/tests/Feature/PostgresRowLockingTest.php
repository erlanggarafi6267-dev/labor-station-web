<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\TestCase;

class PostgresRowLockingTest extends TestCase
{
    use DatabaseMigrations;

    public function test_competing_postgres_connection_observes_completed_order_after_transaction_lock_releases(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('This integration test requires PostgreSQL.');
        }

        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'] ?? 5432,
            $config['database']
        );

        $second = new PDO(
            $dsn,
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $first = DB::connection()->getPdo();

        $roleSuffix = bin2hex(random_bytes(6));
        $roleInsert = $first->prepare(
            'INSERT INTO roles (name, slug, created_at, updated_at)
             VALUES (:name, :slug, NOW(), NOW())
             RETURNING id'
        );
        $roleInsert->execute([
            'name' => 'Lock Test ' . $roleSuffix,
            'slug' => 'lock-test-' . $roleSuffix,
        ]);
        $roleId = (int) $roleInsert->fetchColumn();

        $userInsert = $first->prepare(
            'INSERT INTO users (name, email, password, role_id, created_at, updated_at)
             VALUES (:name, :email, :password, :role_id, NOW(), NOW())
             RETURNING id'
        );
        $userInsert->execute([
            'name' => 'Lock Test User',
            'email' => 'postgres-lock-' . bin2hex(random_bytes(6)) . '@example.com',
            'password' => password_hash('TestPassword2026!', PASSWORD_BCRYPT),
            'role_id' => $roleId,
        ]);
        $userId = (int) $userInsert->fetchColumn();

        $transactionInsert = $first->prepare(
            "INSERT INTO transactions (
                invoice_number, user_id, sales_channel, order_status, payment_status,
                subtotal, discount, total, created_at, updated_at
             ) VALUES (
                :invoice, :user_id, 'OFFLINE', 'READY', 'PAID',
                15000, 0, 15000, NOW(), NOW()
             ) RETURNING id"
        );
        $transactionInsert->execute([
            'invoice' => 'LS-PG-LOCK-' . bin2hex(random_bytes(6)),
            'user_id' => $userId,
        ]);
        $transactionId = (int) $transactionInsert->fetchColumn();

        try {
            $first->beginTransaction();
            $firstLock = $first->prepare(
                'SELECT order_status FROM transactions WHERE id = :id FOR UPDATE'
            );
            $firstLock->execute(['id' => $transactionId]);
            $this->assertSame('READY', $firstLock->fetchColumn());

            $second->exec("SET lock_timeout TO '250ms'");
            $second->beginTransaction();

            try {
                $competingLock = $second->prepare(
                    'SELECT order_status FROM transactions WHERE id = :id FOR UPDATE'
                );
                $competingLock->execute(['id' => $transactionId]);
                $this->fail('A second PostgreSQL connection unexpectedly acquired the transaction lock.');
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $this->assertSame('55P03', $sqlState);
            } finally {
                if ($second->inTransaction()) {
                    $second->rollBack();
                }
            }

            $complete = $first->prepare(
                "UPDATE transactions SET order_status = 'COMPLETED' WHERE id = :id"
            );
            $complete->execute(['id' => $transactionId]);
            $first->commit();

            $second->beginTransaction();
            $readAfterCommit = $second->prepare(
                'SELECT order_status FROM transactions WHERE id = :id FOR UPDATE'
            );
            $readAfterCommit->execute(['id' => $transactionId]);
            $this->assertSame('COMPLETED', $readAfterCommit->fetchColumn());
            $second->commit();
        } finally {
            if ($first->inTransaction()) {
                $first->rollBack();
            }

            if ($second->inTransaction()) {
                $second->rollBack();
            }

            $second = null;
        }
    }

    public function test_competing_postgres_connection_cannot_lock_an_ingredient_until_first_transaction_commits(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('This integration test requires PostgreSQL.');
        }

        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'] ?? 5432,
            $config['database']
        );

        $second = new PDO(
            $dsn,
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        $first = DB::connection()->getPdo();
        $ingredientId = (int) $first->query(
            "INSERT INTO ingredients (name, unit, current_stock, minimum_stock, is_active, created_at, updated_at)
             VALUES ('Concurrent Lock ' || md5(random()::text), 'gram', 5.000, 0.000, TRUE, NOW(), NOW())
             RETURNING id"
        )->fetchColumn();

        try {
            $first->beginTransaction();
            $lock = $first->prepare(
                'SELECT id FROM ingredients WHERE id = :id FOR UPDATE'
            );
            $lock->execute(['id' => $ingredientId]);
            $this->assertSame($ingredientId, (int) $lock->fetchColumn());

            $second->exec("SET lock_timeout TO '250ms'");
            $second->beginTransaction();

            try {
                $competingLock = $second->prepare(
                    'SELECT id FROM ingredients WHERE id = :id FOR UPDATE'
                );
                $competingLock->execute(['id' => $ingredientId]);
                $this->fail('A second PostgreSQL connection unexpectedly acquired the row lock.');
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $this->assertSame('55P03', $sqlState);
            } finally {
                if ($second->inTransaction()) {
                    $second->rollBack();
                }
            }

            $update = $first->prepare(
                'UPDATE ingredients SET current_stock = 4.000 WHERE id = :id'
            );
            $update->execute(['id' => $ingredientId]);
            $first->commit();

            $second->beginTransaction();
            $readAfterCommit = $second->prepare(
                'SELECT current_stock FROM ingredients WHERE id = :id FOR UPDATE'
            );
            $readAfterCommit->execute(['id' => $ingredientId]);
            $this->assertSame('4.000', $readAfterCommit->fetchColumn());
            $second->commit();
        } finally {
            if ($first->inTransaction()) {
                $first->rollBack();
            }

            if ($second->inTransaction()) {
                $second->rollBack();
            }

            $second = null;
        }
    }

    public function test_competing_payment_writes_are_serialized_and_unique_constraint_prevents_duplicate_payment(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('This integration test requires PostgreSQL.');
        }

        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'] ?? 5432,
            $config['database']
        );

        $second = new PDO(
            $dsn,
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $first = DB::connection()->getPdo();

        $suffix = bin2hex(random_bytes(6));
        $roleInsert = $first->prepare(
            'INSERT INTO roles (name, slug, created_at, updated_at)
             VALUES (:name, :slug, NOW(), NOW())
             RETURNING id'
        );
        $roleInsert->execute([
            'name' => 'Payment Race ' . $suffix,
            'slug' => 'payment-race-' . $suffix,
        ]);
        $roleId = (int) $roleInsert->fetchColumn();

        $userInsert = $first->prepare(
            'INSERT INTO users (name, email, password, role_id, created_at, updated_at)
             VALUES (:name, :email, :password, :role_id, NOW(), NOW())
             RETURNING id'
        );
        $userInsert->execute([
            'name' => 'Payment Race User',
            'email' => 'payment-race-' . $suffix . '@example.com',
            'password' => password_hash('TestPassword2026!', PASSWORD_BCRYPT),
            'role_id' => $roleId,
        ]);
        $userId = (int) $userInsert->fetchColumn();

        $transactionInsert = $first->prepare(
            "INSERT INTO transactions (
                invoice_number, user_id, sales_channel, order_status, payment_status,
                subtotal, discount, total, created_at, updated_at
             ) VALUES (
                :invoice, :user_id, 'OFFLINE', 'NEW', 'UNPAID',
                15000, 0, 15000, NOW(), NOW()
             ) RETURNING id"
        );
        $transactionInsert->execute([
            'invoice' => 'LS-PG-PAYMENT-RACE-' . $suffix,
            'user_id' => $userId,
        ]);
        $transactionId = (int) $transactionInsert->fetchColumn();

        try {
            $first->beginTransaction();
            $lock = $first->prepare(
                'SELECT payment_status FROM transactions WHERE id = :id FOR UPDATE'
            );
            $lock->execute(['id' => $transactionId]);
            $this->assertSame('UNPAID', $lock->fetchColumn());

            $second->exec("SET lock_timeout TO '250ms'");
            $second->beginTransaction();

            try {
                $competingLock = $second->prepare(
                    'SELECT payment_status FROM transactions WHERE id = :id FOR UPDATE'
                );
                $competingLock->execute(['id' => $transactionId]);
                $this->fail('A competing payment writer unexpectedly acquired the transaction lock.');
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $this->assertSame('55P03', $sqlState);
            } finally {
                if ($second->inTransaction()) {
                    $second->rollBack();
                }
            }

            $paymentInsert = $first->prepare(
                'INSERT INTO payments (
                    transaction_id, verified_by, method, amount, paid_at, created_at, updated_at
                 ) VALUES (:transaction_id, :verified_by, :method, :amount, NOW(), NOW(), NOW())'
            );
            $paymentInsert->execute([
                'transaction_id' => $transactionId,
                'verified_by' => $userId,
                'method' => 'QRIS',
                'amount' => 15000,
            ]);
            $first->prepare(
                "UPDATE transactions SET payment_status = 'PAID', updated_at = NOW() WHERE id = :id"
            )->execute(['id' => $transactionId]);
            $first->commit();

            $second->beginTransaction();
            $readAfterCommit = $second->prepare(
                'SELECT payment_status FROM transactions WHERE id = :id FOR UPDATE'
            );
            $readAfterCommit->execute(['id' => $transactionId]);
            $this->assertSame('PAID', $readAfterCommit->fetchColumn());

            try {
                $duplicatePayment = $second->prepare(
                    'INSERT INTO payments (
                        transaction_id, verified_by, method, amount, paid_at, created_at, updated_at
                     ) VALUES (:transaction_id, :verified_by, :method, :amount, NOW(), NOW(), NOW())'
                );
                $duplicatePayment->execute([
                    'transaction_id' => $transactionId,
                    'verified_by' => $userId,
                    'method' => 'QRIS',
                    'amount' => 15000,
                ]);
                $this->fail('The payment transaction uniqueness constraint allowed a duplicate payment.');
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $this->assertSame('23505', $sqlState);
            } finally {
                if ($second->inTransaction()) {
                    $second->rollBack();
                }
            }
        } finally {
            if ($first->inTransaction()) {
                $first->rollBack();
            }

            if ($second->inTransaction()) {
                $second->rollBack();
            }

            $second = null;
        }
    }

    public function test_postgres_unique_keys_prevent_duplicate_refund_consumption_and_restoration_headers(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('This integration test requires PostgreSQL.');
        }

        $config = config('database.connections.pgsql');
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $config['host'],
            $config['port'] ?? 5432,
            $config['database']
        );
        $second = new PDO(
            $dsn,
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $first = DB::connection()->getPdo();
        $suffix = bin2hex(random_bytes(6));

        $roleInsert = $first->prepare(
            'INSERT INTO roles (name, slug, created_at, updated_at)
             VALUES (:name, :slug, NOW(), NOW()) RETURNING id'
        );
        $roleInsert->execute([
            'name' => 'Idempotency ' . $suffix,
            'slug' => 'idempotency-' . $suffix,
        ]);
        $roleId = (int) $roleInsert->fetchColumn();

        $userInsert = $first->prepare(
            'INSERT INTO users (name, email, password, role_id, created_at, updated_at)
             VALUES (:name, :email, :password, :role_id, NOW(), NOW()) RETURNING id'
        );
        $userInsert->execute([
            'name' => 'Idempotency User',
            'email' => 'idempotency-' . $suffix . '@example.com',
            'password' => password_hash('TestPassword2026!', PASSWORD_BCRYPT),
            'role_id' => $roleId,
        ]);
        $userId = (int) $userInsert->fetchColumn();

        $transactionInsert = $first->prepare(
            "INSERT INTO transactions (
                invoice_number, user_id, sales_channel, order_status, payment_status,
                subtotal, discount, total, created_at, updated_at
             ) VALUES (
                :invoice, :user_id, 'OFFLINE', 'COMPLETED', 'PAID',
                15000, 0, 15000, NOW(), NOW()
             ) RETURNING id"
        );
        $transactionInsert->execute([
            'invoice' => 'LS-PG-IDEMPOTENCY-' . $suffix,
            'user_id' => $userId,
        ]);
        $transactionId = (int) $transactionInsert->fetchColumn();

        $refundInsert = $first->prepare(
            'INSERT INTO refunds (
                transaction_id, processed_by, amount, method, reason, refunded_at, created_at, updated_at
             ) VALUES (:transaction_id, :processed_by, 15000, \'CASH\', \'Uji idempotensi\', NOW(), NOW(), NOW())
             RETURNING id'
        );
        $refundInsert->execute([
            'transaction_id' => $transactionId,
            'processed_by' => $userId,
        ]);
        $refundId = (int) $refundInsert->fetchColumn();

        $consumptionInsert = $first->prepare(
            'INSERT INTO transaction_inventory_consumptions (
                transaction_id, recorded_by, recorded_at, created_at, updated_at
             ) VALUES (:transaction_id, :recorded_by, NOW(), NOW(), NOW())
             RETURNING id'
        );
        $consumptionInsert->execute([
            'transaction_id' => $transactionId,
            'recorded_by' => $userId,
        ]);

        $restorationInsert = $first->prepare(
            'INSERT INTO transaction_inventory_restorations (
                transaction_id, refund_id, restored_by, restored_at, created_at, updated_at
             ) VALUES (:transaction_id, :refund_id, :restored_by, NOW(), NOW(), NOW())'
        );
        $restorationInsert->execute([
            'transaction_id' => $transactionId,
            'refund_id' => $refundId,
            'restored_by' => $userId,
        ]);

        $duplicateStatements = [
            [
                'sql' => 'INSERT INTO refunds (
                    transaction_id, processed_by, amount, method, reason, refunded_at, created_at, updated_at
                 ) VALUES (:transaction_id, :processed_by, 15000, \'CASH\', \'Duplicate\', NOW(), NOW(), NOW())',
                'bindings' => [
                    'transaction_id' => $transactionId,
                    'processed_by' => $userId,
                ],
                'message' => 'The refund unique key allowed a second refund for the same transaction.',
            ],
            [
                'sql' => 'INSERT INTO transaction_inventory_consumptions (
                    transaction_id, recorded_by, recorded_at, created_at, updated_at
                 ) VALUES (:transaction_id, :recorded_by, NOW(), NOW(), NOW())',
                'bindings' => [
                    'transaction_id' => $transactionId,
                    'recorded_by' => $userId,
                ],
                'message' => 'The consumption unique key allowed a second inventory decision.',
            ],
            [
                'sql' => 'INSERT INTO transaction_inventory_restorations (
                    transaction_id, refund_id, restored_by, restored_at, created_at, updated_at
                 ) VALUES (:transaction_id, :refund_id, :restored_by, NOW(), NOW(), NOW())',
                'bindings' => [
                    'transaction_id' => $transactionId,
                    'refund_id' => $refundId,
                    'restored_by' => $userId,
                ],
                'message' => 'The restoration unique keys allowed duplicate stock restoration.',
            ],
        ];

        foreach ($duplicateStatements as $statement) {
            try {
                $query = $second->prepare($statement['sql']);
                $query->execute($statement['bindings']);
                $this->fail($statement['message']);
            } catch (PDOException $exception) {
                $sqlState = $exception->errorInfo[0] ?? (string) $exception->getCode();
                $this->assertSame('23505', $sqlState);
                if ($second->inTransaction()) {
                    $second->rollBack();
                }
            }
        }

        $this->assertSame(
            1,
            (int) $first->query(
                'SELECT COUNT(*) FROM refunds WHERE transaction_id = ' . $transactionId
            )->fetchColumn()
        );
        $this->assertSame(
            1,
            (int) $first->query(
                'SELECT COUNT(*) FROM transaction_inventory_consumptions WHERE transaction_id = ' . $transactionId
            )->fetchColumn()
        );
        $this->assertSame(
            1,
            (int) $first->query(
                'SELECT COUNT(*) FROM transaction_inventory_restorations WHERE transaction_id = ' . $transactionId
            )->fetchColumn()
        );

        $second = null;
    }
}
