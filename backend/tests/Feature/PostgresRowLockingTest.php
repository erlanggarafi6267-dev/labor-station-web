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
             VALUES ('Concurrent Lock Test', 'gram', 5.000, 0.000, TRUE, NOW(), NOW())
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
}
