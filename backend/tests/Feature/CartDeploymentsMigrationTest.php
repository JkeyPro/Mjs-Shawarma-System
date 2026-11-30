<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CartDeploymentsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CREATED_AT = '2026-11-29 07:00:00+00:00';

    private const UPDATED_AT = '2026-11-29 07:00:00+00:00';

    private const SCHEDULED_START_AT = '2026-11-29 10:00:00+00:00';

    private const SCHEDULED_END_AT = '2026-11-29 11:00:00+00:00';

    private const ADJACENT_END_AT = '2026-11-29 12:00:00+00:00';

    private const EARLY_STARTED_AT = '2026-11-29 09:30:00+00:00';

    private const CLOSED_AT = '2026-11-29 10:30:00+00:00';

    private const CANCELLED_AT = '2026-11-29 08:30:00+00:00';

    private const EXCLUSION_CONSTRAINT =
        'cart_deployments_mobile_cart_effective_period_excl';

    public function test_it_creates_deployments_with_bigint_foreign_keys_and_timestamptz_columns(): void
    {
        $locationId = $this->createLocation('permanent_branch');
        $mobileCartId = $this->createMobileCart();
        $deploymentId = $this->insertDeployment($mobileCartId, $locationId);

        $this->assertGreaterThan(0, (int) $deploymentId);
        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'mobile_cart_id' => $mobileCartId,
            'location_id' => $locationId,
            'status' => 'planned',
            'started_at' => null,
            'closed_at' => null,
            'cancelled_at' => null,
            'scheduled_start_at' => self::SCHEDULED_START_AT,
            'scheduled_end_at' => self::SCHEDULED_END_AT,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);

        $columns = DB::select(
            <<<'SQL'
                SELECT column_name, data_type, udt_name, is_nullable, is_generated
                FROM information_schema.columns
                WHERE table_schema = 'public'
                  AND table_name = 'cart_deployments'
                SQL
        );

        $definitions = collect($columns)->keyBy('column_name');

        foreach (['id', 'mobile_cart_id', 'location_id'] as $bigintColumn) {
            $this->assertSame('bigint', $definitions->get($bigintColumn)->data_type);
            $this->assertSame('NO', $definitions->get($bigintColumn)->is_nullable);
        }

        foreach ([
            'scheduled_start_at',
            'scheduled_end_at',
            'started_at',
            'closed_at',
            'cancelled_at',
            'created_at',
            'updated_at',
        ] as $timestampColumn) {
            $this->assertSame(
                'timestamp with time zone',
                $definitions->get($timestampColumn)->data_type
            );
        }

        $this->assertSame('NO', $definitions->get('scheduled_start_at')->is_nullable);
        $this->assertSame('NO', $definitions->get('scheduled_end_at')->is_nullable);
        $this->assertSame('YES', $definitions->get('started_at')->is_nullable);
        $this->assertSame('YES', $definitions->get('closed_at')->is_nullable);
        $this->assertSame('YES', $definitions->get('cancelled_at')->is_nullable);
        $this->assertSame('tstzrange', $definitions->get('effective_period')->udt_name);
        $this->assertSame('NO', $definitions->get('effective_period')->is_nullable);
        $this->assertSame('ALWAYS', $definitions->get('effective_period')->is_generated);

        $period = DB::selectOne(
            <<<'SQL'
                SELECT
                    lower(effective_period) = CAST(? AS timestamptz) AS starts_at_expected_time,
                    upper(effective_period) = CAST(? AS timestamptz) AS ends_at_expected_time,
                    lower_inc(effective_period) AS includes_start,
                    upper_inc(effective_period) AS includes_end
                FROM public.cart_deployments
                WHERE id = ?
                SQL,
            [self::SCHEDULED_START_AT, self::SCHEDULED_END_AT, $deploymentId]
        );

        $this->assertTrue((bool) $period->starts_at_expected_time);
        $this->assertTrue((bool) $period->ends_at_expected_time);
        $this->assertTrue((bool) $period->includes_start);
        $this->assertFalse((bool) $period->includes_end);
    }

    public function test_it_accepts_deployments_at_permanent_and_temporary_locations(): void
    {
        $cartOne = $this->createMobileCart('CART-001');
        $cartTwo = $this->createMobileCart('CART-002');
        $branchId = $this->createLocation('permanent_branch');
        $eventId = $this->createLocation('temporary_event', 'EVENT-001');

        $branchDeploymentId = $this->insertDeployment($cartOne, $branchId);
        $eventDeploymentId = $this->insertDeployment($cartTwo, $eventId);

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $branchDeploymentId,
            'location_id' => $branchId,
        ]);
        $this->assertDatabaseHas('cart_deployments', [
            'id' => $eventDeploymentId,
            'location_id' => $eventId,
        ]);
    }

    public function test_new_deployments_must_start_as_planned(): void
    {
        $this->expectException(QueryException::class);

        $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch'),
            [
                'status' => 'active',
                'started_at' => self::EARLY_STARTED_AT,
            ]
        );
    }

    public function test_scheduled_period_must_have_a_positive_duration(): void
    {
        $this->expectException(QueryException::class);

        $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch'),
            [
                'scheduled_end_at' => self::SCHEDULED_START_AT,
            ]
        );
    }

    public function test_deployment_foreign_key_restricts_mobile_cart_deletion(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $this->insertDeployment($mobileCartId, $locationId);

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')->where('id', $mobileCartId)->delete();
    }

    public function test_deployment_foreign_key_restricts_location_deletion(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $this->insertDeployment($mobileCartId, $locationId);

        $this->expectException(QueryException::class);

        DB::table('locations')->where('id', $locationId)->delete();
    }

    public function test_planned_deployment_can_be_activated_early_when_there_is_no_conflict(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );

        $this->activateDeployment($deploymentId, self::EARLY_STARTED_AT);

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'status' => 'active',
            'started_at' => self::EARLY_STARTED_AT,
        ]);

        $period = DB::selectOne(
            'SELECT lower(effective_period) = CAST(? AS timestamptz) AS uses_actual_start FROM public.cart_deployments WHERE id = ?',
            [self::EARLY_STARTED_AT, $deploymentId]
        );

        $this->assertTrue((bool) $period->uses_actual_start);
    }

    public function test_early_activation_is_rejected_when_the_actual_period_conflicts(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $this->insertDeployment($mobileCartId, $locationId);
        $laterDeploymentId = $this->insertDeployment(
            $mobileCartId,
            $locationId,
            [
                'scheduled_start_at' => self::SCHEDULED_END_AT,
                'scheduled_end_at' => self::ADJACENT_END_AT,
            ]
        );

        $this->activateDeployment($laterDeploymentId, '2026-11-29 10:30:00+00:00');

        $this->expectException(QueryException::class);

        $this->assertExclusionConstraintNow();
    }

    public function test_activation_requires_an_in_service_mobile_cart(): void
    {
        $mobileCartId = $this->createMobileCart();
        $this->setMobileCartStatus($mobileCartId, 'maintenance');
        $deploymentId = $this->insertDeployment(
            $mobileCartId,
            $this->createLocation('permanent_branch')
        );

        $this->expectException(QueryException::class);

        $this->activateDeployment($deploymentId, self::EARLY_STARTED_AT);
    }

    public function test_activation_requires_an_active_location(): void
    {
        $locationId = $this->createLocation('permanent_branch');
        $this->closeLocation($locationId);
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $locationId
        );

        $this->expectException(QueryException::class);

        $this->activateDeployment($deploymentId, self::EARLY_STARTED_AT);
    }

    public function test_a_planned_deployment_can_be_cancelled_with_an_application_supplied_timestamp(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'cancelled',
                'cancelled_at' => self::CANCELLED_AT,
                'updated_at' => self::UPDATED_AT,
            ]);

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'status' => 'cancelled',
            'cancelled_at' => self::CANCELLED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);

        $period = DB::selectOne(
            'SELECT isempty(effective_period) AS is_empty FROM public.cart_deployments WHERE id = ?',
            [$deploymentId]
        );

        $this->assertTrue((bool) $period->is_empty);
    }

    public function test_cancelled_deployments_are_terminal(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->cancelDeployment($deploymentId);

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['status' => 'planned']);
    }

    public function test_cancelled_deployment_cancelled_at_cannot_be_changed(): void
    {
        $deploymentId = $this->createCancelledDeployment();

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['cancelled_at' => self::CLOSED_AT]);
    }

    public function test_cancelled_deployment_mobile_cart_cannot_be_changed(): void
    {
        $deploymentId = $this->createCancelledDeployment();
        $otherMobileCartId = $this->createMobileCart('CART-002');

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['mobile_cart_id' => $otherMobileCartId]);
    }

    public function test_cancelled_deployment_location_cannot_be_changed(): void
    {
        $deploymentId = $this->createCancelledDeployment();
        $otherLocationId = $this->createLocation('permanent_branch', 'BRANCH-002');

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['location_id' => $otherLocationId]);
    }

    public function test_active_deployment_can_be_closed_and_uses_its_actual_period(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
            ]);

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'status' => 'closed',
            'closed_at' => self::CLOSED_AT,
        ]);

        $period = DB::selectOne(
            'SELECT upper(effective_period) = CAST(? AS timestamptz) AS ends_at_actual_close FROM public.cart_deployments WHERE id = ?',
            [self::CLOSED_AT, $deploymentId]
        );

        $this->assertTrue((bool) $period->ends_at_actual_close);
    }

    public function test_closed_deployments_are_terminal(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
            ]);

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['status' => 'active']);
    }

    public function test_closed_deployment_started_at_cannot_be_changed(): void
    {
        $deploymentId = $this->createClosedDeployment();

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['started_at' => self::EARLY_STARTED_AT]);
    }

    public function test_closed_deployment_closed_at_cannot_be_changed(): void
    {
        $deploymentId = $this->createClosedDeployment();

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['closed_at' => self::SCHEDULED_END_AT]);
    }

    public function test_closed_deployment_mobile_cart_cannot_be_changed(): void
    {
        $deploymentId = $this->createClosedDeployment();
        $otherMobileCartId = $this->createMobileCart('CART-002');

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['mobile_cart_id' => $otherMobileCartId]);
    }

    public function test_closed_deployment_location_cannot_be_changed(): void
    {
        $deploymentId = $this->createClosedDeployment();
        $otherLocationId = $this->createLocation('permanent_branch', 'BRANCH-002');

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['location_id' => $otherLocationId]);
    }

    public function test_a_closed_deployment_releases_the_cart_at_actual_closure(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $deploymentId = $this->insertDeployment($mobileCartId, $locationId);
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
            ]);

        $nextDeploymentId = $this->insertDeployment(
            $mobileCartId,
            $locationId,
            [
                'scheduled_start_at' => self::CLOSED_AT,
                'scheduled_end_at' => self::ADJACENT_END_AT,
            ]
        );
        $this->assertExclusionConstraintNow();

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $nextDeploymentId,
            'status' => 'planned',
        ]);
    }

    public function test_active_deployments_cannot_be_shortened(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        $this->expectException(QueryException::class);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['scheduled_end_at' => '2026-11-29 10:30:00+00:00']);
    }

    public function test_active_deployment_can_be_extended_when_there_is_no_conflict(): void
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update(['scheduled_end_at' => self::ADJACENT_END_AT]);

        $this->assertExclusionConstraintNow();

        $this->assertDatabaseHas('cart_deployments', [
            'id' => $deploymentId,
            'status' => 'active',
            'scheduled_end_at' => self::ADJACENT_END_AT,
        ]);
    }

    public function test_active_deployment_extension_is_rejected_when_it_overlaps_another_deployment(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $activeId = $this->insertDeployment($mobileCartId, $locationId);
        $this->activateDeployment($activeId, self::SCHEDULED_START_AT);
        $this->insertDeployment(
            $mobileCartId,
            $locationId,
            [
                'scheduled_start_at' => self::SCHEDULED_END_AT,
                'scheduled_end_at' => self::ADJACENT_END_AT,
            ]
        );

        DB::table('cart_deployments')
            ->where('id', $activeId)
            ->update(['scheduled_end_at' => '2026-11-29 11:30:00+00:00']);

        $this->expectException(QueryException::class);

        $this->assertExclusionConstraintNow();
    }

    public function test_half_open_adjacent_planned_periods_are_allowed(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $firstId = $this->insertDeployment($mobileCartId, $locationId);
        $secondId = $this->insertDeployment(
            $mobileCartId,
            $locationId,
            [
                'scheduled_start_at' => self::SCHEDULED_END_AT,
                'scheduled_end_at' => self::ADJACENT_END_AT,
            ]
        );

        $this->assertExclusionConstraintNow();

        $this->assertDatabaseHas('cart_deployments', ['id' => $firstId]);
        $this->assertDatabaseHas('cart_deployments', ['id' => $secondId]);
    }

    public function test_overlapping_periods_for_different_carts_are_allowed(): void
    {
        $locationId = $this->createLocation('permanent_branch');
        $firstId = $this->insertDeployment(
            $this->createMobileCart('CART-001'),
            $locationId
        );
        $secondId = $this->insertDeployment(
            $this->createMobileCart('CART-002'),
            $locationId
        );

        $this->assertExclusionConstraintNow();

        $this->assertDatabaseHas('cart_deployments', ['id' => $firstId]);
        $this->assertDatabaseHas('cart_deployments', ['id' => $secondId]);
    }

    public function test_overlapping_periods_for_the_same_cart_are_rejected(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $this->insertDeployment($mobileCartId, $locationId);
        $this->insertDeployment(
            $mobileCartId,
            $locationId,
            [
                'scheduled_start_at' => '2026-11-29 10:30:00+00:00',
                'scheduled_end_at' => '2026-11-29 11:30:00+00:00',
            ]
        );

        $this->expectException(QueryException::class);

        $this->assertExclusionConstraintNow();
    }

    public function test_cancelled_deployments_do_not_reserve_their_period(): void
    {
        $mobileCartId = $this->createMobileCart();
        $locationId = $this->createLocation('permanent_branch');
        $cancelledId = $this->insertDeployment($mobileCartId, $locationId);
        $this->cancelDeployment($cancelledId);

        $replacementId = $this->insertDeployment($mobileCartId, $locationId);
        $this->assertExclusionConstraintNow();

        $this->assertDatabaseHas('cart_deployments', ['id' => $replacementId]);
    }

    public function test_mobile_cart_cannot_enter_maintenance_while_a_planned_deployment_exists(): void
    {
        $mobileCartId = $this->createMobileCart();
        $this->insertDeployment(
            $mobileCartId,
            $this->createLocation('permanent_branch')
        );

        $this->expectException(QueryException::class);

        $this->setMobileCartStatus($mobileCartId, 'maintenance');
    }

    public function test_mobile_cart_cannot_enter_maintenance_while_an_active_deployment_exists(): void
    {
        $mobileCartId = $this->createMobileCart();
        $deploymentId = $this->insertDeployment(
            $mobileCartId,
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        $this->expectException(QueryException::class);

        $this->setMobileCartStatus($mobileCartId, 'maintenance');
    }

    public function test_mobile_cart_cannot_be_retired_while_a_planned_deployment_exists(): void
    {
        $mobileCartId = $this->createMobileCart();
        $this->insertDeployment(
            $mobileCartId,
            $this->createLocation('permanent_branch')
        );

        $this->expectException(QueryException::class);

        $this->setMobileCartStatus($mobileCartId, 'retired');
    }

    public function test_mobile_cart_cannot_be_retired_while_an_active_deployment_exists(): void
    {
        $mobileCartId = $this->createMobileCart();
        $deploymentId = $this->insertDeployment(
            $mobileCartId,
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        $this->expectException(QueryException::class);

        $this->setMobileCartStatus($mobileCartId, 'retired');
    }

    public function test_location_cannot_be_closed_while_a_planned_deployment_exists(): void
    {
        $locationId = $this->createLocation('permanent_branch');
        $this->insertDeployment($this->createMobileCart(), $locationId);

        $this->expectException(QueryException::class);

        $this->closeLocation($locationId);
    }

    public function test_location_cannot_be_closed_while_an_active_deployment_exists(): void
    {
        $locationId = $this->createLocation('permanent_branch');
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $locationId
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        $this->expectException(QueryException::class);

        $this->closeLocation($locationId);
    }

    public function test_btree_gist_is_available_in_the_postgresql_test_database(): void
    {
        $extension = DB::selectOne(
            "SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'btree_gist') AS installed"
        );

        $this->assertTrue((bool) $extension->installed);
    }

    public function test_shawarma_app_has_only_the_approved_cart_deployment_privileges(): void
    {
        $privileges = DB::selectOne(
            <<<'SQL'
                SELECT
                    has_table_privilege(
                        'shawarma_app',
                        'public.cart_deployments',
                        'SELECT'
                    ) AS table_select,
                    has_table_privilege(
                        'shawarma_app',
                        'public.cart_deployments',
                        'INSERT'
                    ) AS table_insert,
                    has_table_privilege(
                        'shawarma_app',
                        'public.cart_deployments',
                        'UPDATE'
                    ) AS table_update,
                    has_table_privilege(
                        'shawarma_app',
                        'public.cart_deployments',
                        'DELETE'
                    ) AS table_delete,
                    has_sequence_privilege(
                        'shawarma_app',
                        'public.cart_deployments_id_seq',
                        'USAGE'
                    ) AS sequence_usage,
                    has_sequence_privilege(
                        'shawarma_app',
                        'public.cart_deployments_id_seq',
                        'SELECT'
                    ) AS sequence_select
                SQL
        );

        $this->assertTrue((bool) $privileges->table_select);
        $this->assertTrue((bool) $privileges->table_insert);
        $this->assertTrue((bool) $privileges->table_update);
        $this->assertFalse((bool) $privileges->table_delete);
        $this->assertTrue((bool) $privileges->sequence_usage);
        $this->assertFalse((bool) $privileges->sequence_select);
    }

    private function createLocation(
        string $locationType,
        string $locationCode = 'BRANCH-001'
    ): int|string {
        return DB::table('locations')->insertGetId([
            'location_code' => $locationCode,
            'name' => 'Test Location',
            'location_type' => $locationType,
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);
    }

    private function createMobileCart(string $assetCode = 'CART-001'): int|string
    {
        return DB::table('mobile_carts')->insertGetId([
            'asset_code' => $assetCode,
            'status' => 'in_service',
            'status_changed_at' => self::CREATED_AT,
            'retired_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);
    }

    private function insertDeployment(
        int|string $mobileCartId,
        int|string $locationId,
        array $overrides = []
    ): int|string {
        return DB::table('cart_deployments')->insertGetId(array_replace([
            'mobile_cart_id' => $mobileCartId,
            'location_id' => $locationId,
            'status' => 'planned',
            'scheduled_start_at' => self::SCHEDULED_START_AT,
            'scheduled_end_at' => self::SCHEDULED_END_AT,
            'started_at' => null,
            'closed_at' => null,
            'cancelled_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ], $overrides));
    }

    private function activateDeployment(
        int|string $deploymentId,
        string $startedAt
    ): void {
        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'active',
                'started_at' => $startedAt,
            ]);
    }

    private function cancelDeployment(int|string $deploymentId): void
    {
        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'cancelled',
                'cancelled_at' => self::CANCELLED_AT,
            ]);
    }

    private function createCancelledDeployment(): int|string
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->cancelDeployment($deploymentId);

        return $deploymentId;
    }

    private function createClosedDeployment(): int|string
    {
        $deploymentId = $this->insertDeployment(
            $this->createMobileCart(),
            $this->createLocation('permanent_branch')
        );
        $this->activateDeployment($deploymentId, self::SCHEDULED_START_AT);

        DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
            ]);

        return $deploymentId;
    }

    private function closeLocation(int|string $locationId): void
    {
        DB::table('locations')
            ->where('id', $locationId)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
            ]);
    }

    private function setMobileCartStatus(
        int|string $mobileCartId,
        string $status
    ): void {
        DB::table('mobile_carts')
            ->where('id', $mobileCartId)
            ->update([
                'status' => $status,
                'status_changed_at' => self::CANCELLED_AT,
                'retired_at' => $status === 'retired' ? self::CANCELLED_AT : null,
            ]);
    }

    private function assertExclusionConstraintNow(): void
    {
        DB::statement(
            'SET CONSTRAINTS '.self::EXCLUSION_CONSTRAINT.' IMMEDIATE'
        );
    }
}
