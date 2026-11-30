<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartDeployment;
use App\Models\Location;
use App\Models\MobileCart;
use App\Services\CartDeploymentLockCoordinator;
use App\Services\CartDeploymentLockedRecords;
use App\Services\CartDeploymentLockPlan;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CartDeploymentLockCoordinatorTest extends TestCase
{
    use RefreshDatabase;

    private const CREATED_AT = '2026-11-29 07:00:00+00:00';

    private const SCHEDULED_START_AT = '2026-11-29 10:00:00+00:00';

    private const SCHEDULED_END_AT = '2026-11-29 11:00:00+00:00';

    private const MISSING_ID = '9223372036854775807';

    public function test_lock_plan_is_an_immutable_complete_lock_set(): void
    {
        $plan = new CartDeploymentLockPlan(
            locationIds: [10, 20],
            mobileCartIds: [30],
            cartDeploymentIds: [40],
            expectedDeploymentParents: [
                40 => ['location_id' => 20, 'mobile_cart_id' => 30],
            ],
        );

        $this->assertSame([10, 20], $plan->locationIds);
        $this->assertSame([30], $plan->mobileCartIds);
        $this->assertSame([40], $plan->cartDeploymentIds);
        $this->assertSame(
            [40 => ['location_id' => 20, 'mobile_cart_id' => 30]],
            $plan->expectedDeploymentParents
        );

        $this->expectException(\Error::class);
        $plan->locationIds = [];
    }

    public function test_locked_records_preserve_the_id_keyed_model_arrays_and_are_immutable(): void
    {
        $location = new Location;
        $mobileCart = new MobileCart;
        $deployment = new CartDeployment;

        $records = new CartDeploymentLockedRecords(
            locations: [10 => $location],
            mobileCarts: [20 => $mobileCart],
            cartDeployments: [30 => $deployment],
        );

        $this->assertSame([10 => $location], $records->locations);
        $this->assertSame([20 => $mobileCart], $records->mobileCarts);
        $this->assertSame([30 => $deployment], $records->cartDeployments);

        $this->expectException(\Error::class);
        $records->locations = [];
    }

    public function test_it_acquires_existing_records_and_returns_them_keyed_by_id(): void
    {
        $locationId = $this->createLocation();
        $mobileCartId = $this->createMobileCart();
        $deploymentId = $this->createDeployment($mobileCartId, $locationId);

        $records = (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [$locationId],
                mobileCartIds: [$mobileCartId],
                cartDeploymentIds: [$deploymentId],
                expectedDeploymentParents: [
                    $deploymentId => [
                        'location_id' => $locationId,
                        'mobile_cart_id' => $mobileCartId,
                    ],
                ],
            )
        );

        $this->assertSame([(int) $locationId], array_map('intval', array_keys($records->locations)));
        $this->assertSame([(int) $mobileCartId], array_map('intval', array_keys($records->mobileCarts)));
        $this->assertSame([(int) $deploymentId], array_map('intval', array_keys($records->cartDeployments)));
        $this->assertInstanceOf(Location::class, $records->locations[$locationId]);
        $this->assertInstanceOf(MobileCart::class, $records->mobileCarts[$mobileCartId]);
        $this->assertInstanceOf(CartDeployment::class, $records->cartDeployments[$deploymentId]);
    }

    public function test_an_empty_plan_returns_empty_groups_and_reserves_the_transaction(): void
    {
        $coordinator = new CartDeploymentLockCoordinator;
        $records = null;

        $queries = $this->captureQueries(function () use ($coordinator, &$records): void {
            $records = $coordinator->acquire($this->emptyPlan());

            $this->assertLogicException(
                fn () => $coordinator->acquire($this->emptyPlan()),
                'only be acquired once'
            );
        });

        $this->assertInstanceOf(CartDeploymentLockedRecords::class, $records);
        $this->assertSame([], $records->locations);
        $this->assertSame([], $records->mobileCarts);
        $this->assertSame([], $records->cartDeployments);
        $this->assertSame([], $this->rowLockQueries($queries));
    }

    public function test_it_normalizes_duplicate_unsorted_and_leading_zero_ids_and_locks_in_order(): void
    {
        $locationOne = $this->createLocation();
        $locationTwo = $this->createLocation();
        $mobileCartOne = $this->createMobileCart();
        $mobileCartTwo = $this->createMobileCart();
        $deploymentOne = $this->createDeployment($mobileCartOne, $locationOne);
        $deploymentTwo = $this->createDeployment($mobileCartTwo, $locationTwo);

        $locationIds = [$locationTwo, '000'.$locationOne, $locationOne, '000'.$locationTwo];
        $mobileCartIds = [$mobileCartTwo, $mobileCartOne, '000'.$mobileCartTwo];
        $deploymentIds = [$deploymentTwo, $deploymentOne, $deploymentTwo];

        $queries = $this->captureQueries(function () use (
            $locationIds,
            $mobileCartIds,
            $deploymentIds,
            $locationOne,
            $locationTwo,
            $mobileCartOne,
            $mobileCartTwo,
            $deploymentOne,
            $deploymentTwo
        ): void {
            $records = (new CartDeploymentLockCoordinator)->acquire(
                new CartDeploymentLockPlan(
                    locationIds: $locationIds,
                    mobileCartIds: $mobileCartIds,
                    cartDeploymentIds: $deploymentIds,
                    expectedDeploymentParents: [
                        $deploymentOne => [
                            'location_id' => $locationOne,
                            'mobile_cart_id' => $mobileCartOne,
                        ],
                        $deploymentTwo => [
                            'location_id' => $locationTwo,
                            'mobile_cart_id' => $mobileCartTwo,
                        ],
                    ],
                )
            );

            foreach ([
                [$records->locations, [$locationOne, $locationTwo]],
                [$records->mobileCarts, [$mobileCartOne, $mobileCartTwo]],
                [$records->cartDeployments, [$deploymentOne, $deploymentTwo]],
            ] as [$group, $expectedIds]) {
                $expectedIds = array_map('strval', $expectedIds);
                sort($expectedIds, SORT_NUMERIC);
                $actualIds = array_map('strval', array_keys($group));

                $this->assertSame($expectedIds, $actualIds);
            }
        });

        $lockQueries = $this->rowLockQueries($queries);
        $this->assertCount(3, $lockQueries);

        $expectedTables = ['locations', 'mobile_carts', 'cart_deployments'];
        $expectedIds = [
            [$locationOne, $locationTwo],
            [$mobileCartOne, $mobileCartTwo],
            [$deploymentOne, $deploymentTwo],
        ];

        foreach ($lockQueries as $index => $query) {
            $sql = strtolower($query['query']);
            $this->assertStringContainsString('for no key update', $sql);
            $this->assertStringContainsString('from "'.$expectedTables[$index].'"', $sql);
            $this->assertStringContainsString('order by "id" asc', $sql);

            $sortedIds = array_map('strval', $expectedIds[$index]);
            sort($sortedIds, SORT_NUMERIC);
            $whereInFound = preg_match(
                '/"id"\s+in\s+\(([0-9]+(?:\s*,\s*[0-9]+)*)\)/',
                $sql,
                $matches
            );

            $this->assertSame(
                1,
                $whereInFound,
                'Expected the row-lock SQL to contain a quoted ID IN clause with integer IDs.'
            );

            $actualSqlIds = array_map('trim', explode(',', $matches[1]));
            $this->assertSame($sortedIds, $actualSqlIds);
        }
    }

    public function test_invalid_ids_fail_before_reservation_and_allow_a_corrected_retry(): void
    {
        $invalidIds = [
            -1,
            1.5,
            true,
            null,
            'not-a-number',
            '9223372036854775808',
        ];

        $queries = $this->captureQueries(function () use ($invalidIds): void {
            $coordinator = new CartDeploymentLockCoordinator;

            foreach ($invalidIds as $invalidId) {
                try {
                    $coordinator->acquire(
                        new CartDeploymentLockPlan(
                            locationIds: [$invalidId],
                            mobileCartIds: [],
                            cartDeploymentIds: [],
                            expectedDeploymentParents: [],
                        )
                    );
                } catch (InvalidArgumentException) {
                    continue;
                }

                $this->fail('Expected invalid ID '.var_export($invalidId, true).' to be rejected.');
            }

            $records = $coordinator->acquire($this->emptyPlan());

            $this->assertSame([], $records->locations);
            $this->assertSame([], $records->mobileCarts);
            $this->assertSame([], $records->cartDeployments);
        });

        $this->assertSame([], $this->rowLockQueries($queries));
    }

    public function test_missing_location_ids_are_reported(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage(self::MISSING_ID);

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [self::MISSING_ID],
                mobileCartIds: [],
                cartDeploymentIds: [],
                expectedDeploymentParents: [],
            )
        );
    }

    public function test_missing_mobile_cart_ids_are_reported(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage(self::MISSING_ID);

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [],
                mobileCartIds: [self::MISSING_ID],
                cartDeploymentIds: [],
                expectedDeploymentParents: [],
            )
        );
    }

    public function test_missing_cart_deployment_ids_are_reported(): void
    {
        $locationId = $this->createLocation();
        $mobileCartId = $this->createMobileCart();

        $this->expectException(ModelNotFoundException::class);
        $this->expectExceptionMessage(self::MISSING_ID);

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [$locationId],
                mobileCartIds: [$mobileCartId],
                cartDeploymentIds: [self::MISSING_ID],
                expectedDeploymentParents: [
                    self::MISSING_ID => [
                        'location_id' => $locationId,
                        'mobile_cart_id' => $mobileCartId,
                    ],
                ],
            )
        );
    }

    public function test_each_requested_deployment_requires_an_expected_parent_mapping(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected parent relationships are required');

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [1],
                mobileCartIds: [2],
                cartDeploymentIds: [3],
                expectedDeploymentParents: [],
            )
        );
    }

    public function test_expected_location_must_be_included_in_the_lock_plan(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not included in the lock plan');

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [],
                mobileCartIds: [2],
                cartDeploymentIds: [3],
                expectedDeploymentParents: [
                    3 => ['location_id' => 1, 'mobile_cart_id' => 2],
                ],
            )
        );
    }

    public function test_expected_mobile_cart_must_be_included_in_the_lock_plan(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not included in the lock plan');

        (new CartDeploymentLockCoordinator)->acquire(
            new CartDeploymentLockPlan(
                locationIds: [1],
                mobileCartIds: [],
                cartDeploymentIds: [3],
                expectedDeploymentParents: [
                    3 => ['location_id' => 1, 'mobile_cart_id' => 2],
                ],
            )
        );
    }

    public function test_stale_deployment_parents_fail_and_consume_the_acquisition(): void
    {
        $actualLocationId = $this->createLocation();
        $plannedLocationId = $this->createLocation();
        $mobileCartId = $this->createMobileCart();
        $deploymentId = $this->createDeployment($mobileCartId, $actualLocationId);
        $coordinator = new CartDeploymentLockCoordinator;

        $queries = $this->captureQueries(function () use (
            $coordinator,
            $plannedLocationId,
            $mobileCartId,
            $deploymentId
        ): void {
            try {
                $coordinator->acquire(
                    new CartDeploymentLockPlan(
                        locationIds: [$plannedLocationId],
                        mobileCartIds: [$mobileCartId],
                        cartDeploymentIds: [$deploymentId],
                        expectedDeploymentParents: [
                            $deploymentId => [
                                'location_id' => $plannedLocationId,
                                'mobile_cart_id' => $mobileCartId,
                            ],
                        ],
                    )
                );
                $this->fail('Expected stale deployment parents to be rejected.');
            } catch (UnexpectedValueException $exception) {
                $this->assertStringContainsString('Lock plan is stale', $exception->getMessage());
            }

            $this->assertLogicException(
                fn () => $coordinator->acquire($this->emptyPlan()),
                'only be acquired once'
            );
        });

        $this->assertCount(3, $this->rowLockQueries($queries));
    }

    public function test_a_second_acquisition_on_the_same_instance_issues_no_more_row_locks(): void
    {
        $locationId = $this->createLocation();
        $plan = new CartDeploymentLockPlan(
            locationIds: [$locationId],
            mobileCartIds: [],
            cartDeploymentIds: [],
            expectedDeploymentParents: [],
        );
        $coordinator = new CartDeploymentLockCoordinator;

        $queries = $this->captureQueries(function () use ($coordinator, $plan): void {
            $coordinator->acquire($plan);
            $this->assertLogicException(
                fn () => $coordinator->acquire($plan),
                'only be acquired once'
            );
        });

        $this->assertCount(1, $this->rowLockQueries($queries));
    }

    public function test_a_second_acquisition_on_another_instance_issues_no_more_row_locks(): void
    {
        $locationId = $this->createLocation();
        $plan = new CartDeploymentLockPlan(
            locationIds: [$locationId],
            mobileCartIds: [],
            cartDeploymentIds: [],
            expectedDeploymentParents: [],
        );

        $queries = $this->captureQueries(function () use ($plan): void {
            (new CartDeploymentLockCoordinator)->acquire($plan);
            $this->assertLogicException(
                fn () => (new CartDeploymentLockCoordinator)->acquire($plan),
                'only be acquired once'
            );
        });

        $this->assertCount(1, $this->rowLockQueries($queries));
    }

    private function emptyPlan(): CartDeploymentLockPlan
    {
        return new CartDeploymentLockPlan([], [], [], []);
    }

    private function createLocation(): int|string
    {
        return DB::table('locations')->insertGetId([
            'location_code' => 'BRANCH-'.strtoupper(bin2hex(random_bytes(6))),
            'name' => 'Lock Coordinator Test Location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::CREATED_AT,
        ]);
    }

    private function createMobileCart(): int|string
    {
        return DB::table('mobile_carts')->insertGetId([
            'asset_code' => 'CART-'.strtoupper(bin2hex(random_bytes(6))),
            'status' => 'in_service',
            'status_changed_at' => self::CREATED_AT,
            'retired_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::CREATED_AT,
        ]);
    }

    private function createDeployment(
        int|string $mobileCartId,
        int|string $locationId
    ): int|string {
        return DB::table('cart_deployments')->insertGetId([
            'mobile_cart_id' => $mobileCartId,
            'location_id' => $locationId,
            'status' => 'planned',
            'scheduled_start_at' => self::SCHEDULED_START_AT,
            'scheduled_end_at' => self::SCHEDULED_END_AT,
            'started_at' => null,
            'closed_at' => null,
            'cancelled_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::CREATED_AT,
        ]);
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
}
