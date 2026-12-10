<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CartDeploymentLockCoordinator;
use App\Services\CartDeploymentLockPlan;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use LogicException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CartDeploymentLockCoordinatorTransactionTest extends TestCase
{
    public function test_acquisition_without_an_active_transaction_is_rejected_without_row_locks(): void
    {
        $connection = DB::connection();
        $this->assertSame(0, $connection->transactionLevel());

        $queries = $this->captureQueries(function (): void {
            $this->assertLogicException(
                fn () => (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan()),
                'active database transaction'
            );
        });

        $this->assertSame([], $this->rowLockQueries($queries));
    }

    public function test_nested_transaction_commit_keeps_acquisition_reserved_in_the_outer_transaction(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $connection->beginTransaction();
            (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
            $connection->commit();

            $connection->statement('RELEASE SAVEPOINT trans2');

            $this->assertLogicException(
                fn () => (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan()),
                'only be acquired once'
            );
        } finally {
            $this->rollbackAll($connection);
        }
    }

    public function test_outer_acquisition_remains_reserved_after_a_later_nested_rollback(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());

            $connection->beginTransaction();
            $connection->rollBack();

            $this->assertLogicException(
                fn () => (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan()),
                'only be acquired once'
            );
        } finally {
            $this->rollbackAll($connection);
        }
    }

    public function test_nested_rollback_removes_its_acquisition_marker_and_allows_outer_acquisition(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $connection->beginTransaction();
            (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
            $connection->rollBack();

            $records = (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());

            $this->assertSame([], $records->locations);
            $this->assertSame([], $records->mobileCarts);
            $this->assertSame([], $records->cartDeployments);
        } finally {
            $this->rollbackAll($connection);
        }
    }

    public function test_a_new_transaction_can_acquire_after_top_level_commit(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
            $connection->commit();
        } finally {
            $this->rollbackAll($connection);
        }

        $connection->beginTransaction();

        try {
            $records = (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
            $this->assertSame([], $records->locations);
        } finally {
            $this->rollbackAll($connection);
        }
    }

    public function test_a_new_transaction_can_acquire_after_top_level_rollback(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
        } finally {
            $this->rollbackAll($connection);
        }

        $connection->beginTransaction();

        try {
            $records = (new CartDeploymentLockCoordinator)->acquire($this->emptyPlan());
            $this->assertSame([], $records->locations);
        } finally {
            $this->rollbackAll($connection);
        }
    }

    private function emptyPlan(): CartDeploymentLockPlan
    {
        return new CartDeploymentLockPlan([], [], [], []);
    }

    private function captureQueries(callable $callback): array
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $callback();
        } finally {
            $queries = $connection->getQueryLog();
            $connection->disableQueryLog();
        }

        return $queries;
    }

    /**
     * @param  array<int, array{query: string, bindings: array}>  $queries
     * @return list<array{query: string, bindings: array}>
     */
    private function rowLockQueries(array $queries): array
    {
        return array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_contains(
                strtolower($query['query']),
                'for no key update'
            )
        ));
    }

    private function assertLogicException(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected a LogicException.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function rollbackAll(Connection $connection): void
    {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
}
