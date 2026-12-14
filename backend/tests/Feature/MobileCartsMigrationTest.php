<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class MobileCartsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CREATED_AT = '2026-11-29 08:00:00+00:00';

    private const UPDATED_AT = '2026-11-29 08:00:00+00:00';

    private const STATUS_CHANGED_AT = '2026-11-29 08:00:00+00:00';

    private const MAINTENANCE_AT = '2026-11-29 08:30:00+00:00';

    private const RETURNED_TO_SERVICE_AT = '2026-11-29 09:00:00+00:00';

    private const RETIRED_AT = '2026-11-29 09:30:45+00:00';

    public function test_it_creates_mobile_carts_with_bigint_ids_and_timestamptz_columns(): void
    {
        $id = $this->insertMobileCart();

        $this->assertGreaterThan(0, (int) $id);
        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'asset_code' => 'CART-001',
            'status' => 'in_service',
            'status_changed_at' => self::STATUS_CHANGED_AT,
            'retired_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);

        $columns = DB::select(
            <<<'SQL'
                SELECT column_name, data_type
                FROM information_schema.columns
                WHERE table_schema = 'public'
                  AND table_name = 'mobile_carts'
                  AND column_name IN (
                      'id',
                      'status_changed_at',
                      'retired_at',
                      'created_at',
                      'updated_at'
                  )
                SQL
        );

        $types = collect($columns)->pluck('data_type', 'column_name');

        $this->assertSame('bigint', $types->get('id'));

        foreach ([
            'status_changed_at',
            'retired_at',
            'created_at',
            'updated_at',
        ] as $timestampColumn) {
            $this->assertSame(
                'timestamp with time zone',
                $types->get($timestampColumn)
            );
        }
    }

    public function test_a_new_mobile_cart_must_start_in_service(): void
    {
        $this->expectException(QueryException::class);

        $this->insertMobileCart([
            'status' => 'maintenance',
        ]);
    }

    public function test_a_new_mobile_cart_cannot_start_retired(): void
    {
        $this->expectException(QueryException::class);

        $this->insertMobileCart([
            'status' => 'retired',
            'retired_at' => self::RETIRED_AT,
            'status_changed_at' => self::RETIRED_AT,
        ]);
    }

    public function test_status_changed_at_must_equal_created_at_on_insert(): void
    {
        $this->expectException(QueryException::class);

        $this->insertMobileCart([
            'status_changed_at' => self::MAINTENANCE_AT,
        ]);
    }

    public function test_a_new_mobile_cart_cannot_have_retired_at(): void
    {
        $this->expectException(QueryException::class);

        $this->insertMobileCart([
            'retired_at' => self::RETIRED_AT,
        ]);
    }

    #[DataProvider('invalidAssetCodes')]
    public function test_it_rejects_invalid_asset_codes(string $assetCode): void
    {
        $this->expectException(QueryException::class);

        $this->insertMobileCart([
            'asset_code' => $assetCode,
        ]);
    }

    public static function invalidAssetCodes(): array
    {
        return [
            'lowercase' => ['cart-001'],
            'embedded space' => ['CART 001'],
            'leading whitespace' => [' CART-001'],
            'trailing whitespace' => ['CART-001 '],
            'leading hyphen' => ['-CART-001'],
            'trailing hyphen' => ['CART-001-'],
            'consecutive hyphens' => ['CART--001'],
            'unsupported punctuation' => ['CART_001'],
            'more than 64 characters' => [str_repeat('A', 65)],
        ];
    }

    public function test_a_64_character_asset_code_is_allowed(): void
    {
        $assetCode = str_repeat('A-', 31).'AA';

        $this->assertSame(64, strlen($assetCode));

        $id = $this->insertMobileCart([
            'asset_code' => $assetCode,
        ]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'asset_code' => $assetCode,
        ]);
    }

    public function test_asset_codes_must_be_unique(): void
    {
        $this->insertMobileCart();

        $this->expectException(QueryException::class);

        $this->insertMobileCart();
    }

    public function test_asset_code_cannot_be_changed(): void
    {
        $id = $this->insertMobileCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['asset_code' => 'CART-002']);
    }

    public function test_in_service_can_transition_to_maintenance(): void
    {
        $id = $this->insertMobileCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'maintenance',
                'status_changed_at' => self::MAINTENANCE_AT,
            ]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'status' => 'maintenance',
            'status_changed_at' => self::MAINTENANCE_AT,
            'retired_at' => null,
        ]);
    }

    public function test_maintenance_can_transition_back_to_in_service(): void
    {
        $id = $this->createMaintenanceCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'in_service',
                'status_changed_at' => self::RETURNED_TO_SERVICE_AT,
            ]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'status' => 'in_service',
            'status_changed_at' => self::RETURNED_TO_SERVICE_AT,
            'retired_at' => null,
        ]);
    }

    public function test_in_service_can_transition_to_retired_with_application_supplied_timestamps(): void
    {
        $id = $this->insertMobileCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'retired',
                'status_changed_at' => self::RETIRED_AT,
                'retired_at' => self::RETIRED_AT,
            ]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'status' => 'retired',
            'status_changed_at' => self::RETIRED_AT,
            'retired_at' => self::RETIRED_AT,
        ]);
    }

    public function test_maintenance_can_transition_to_retired(): void
    {
        $id = $this->createMaintenanceCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'retired',
                'status_changed_at' => self::RETIRED_AT,
                'retired_at' => self::RETIRED_AT,
            ]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'status' => 'retired',
            'status_changed_at' => self::RETIRED_AT,
            'retired_at' => self::RETIRED_AT,
        ]);
    }

    public function test_retiring_a_cart_requires_retired_at(): void
    {
        $id = $this->insertMobileCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'retired',
                'status_changed_at' => self::RETIRED_AT,
            ]);
    }

    public function test_status_changed_at_must_change_with_a_status_transition(): void
    {
        $id = $this->insertMobileCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['status' => 'maintenance']);
    }

    public function test_status_changed_at_cannot_change_without_a_status_transition(): void
    {
        $id = $this->insertMobileCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['status_changed_at' => self::MAINTENANCE_AT]);
    }

    #[DataProvider('statusesAfterRetirement')]
    public function test_a_retired_cart_cannot_transition_to_another_status(string $status): void
    {
        $id = $this->createRetiredCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => $status,
                'status_changed_at' => self::RETURNED_TO_SERVICE_AT,
            ]);
    }

    public static function statusesAfterRetirement(): array
    {
        return [
            'in service' => ['in_service'],
            'maintenance' => ['maintenance'],
        ];
    }

    public function test_retired_at_cannot_change_after_retirement(): void
    {
        $id = $this->createRetiredCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['retired_at' => '2026-11-29 10:00:00+00:00']);
    }

    public function test_non_retired_carts_cannot_have_retired_at(): void
    {
        $id = $this->insertMobileCart();

        $this->expectException(QueryException::class);

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['retired_at' => self::RETIRED_AT]);
    }

    public function test_regular_updates_do_not_change_status_changed_at(): void
    {
        $id = $this->insertMobileCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update(['updated_at' => self::MAINTENANCE_AT]);

        $this->assertDatabaseHas('mobile_carts', [
            'id' => $id,
            'status' => 'in_service',
            'status_changed_at' => self::STATUS_CHANGED_AT,
        ]);
    }

    public function test_timestamps_round_trip_as_instants_in_the_utc_session(): void
    {
        $id = $this->createRetiredCart();

        $timeZone = (string) DB::selectOne(
            "SELECT current_setting('TimeZone') AS timezone"
        )->timezone;

        $this->assertContains(
            strtoupper(str_replace(' ', '', $timeZone)),
            ['UTC', 'ETC/UTC', 'Z']
        );

        $roundTrip = DB::selectOne(
            <<<'SQL'
                SELECT CASE
                    WHEN status_changed_at = CAST(? AS timestamptz)
                     AND retired_at = CAST(? AS timestamptz)
                    THEN 1
                    ELSE 0
                END AS same_instant
                FROM public.mobile_carts
                WHERE id = ?
                SQL,
            [self::RETIRED_AT, self::RETIRED_AT, $id]
        );

        $this->assertSame(1, (int) $roundTrip->same_instant);
    }

    public function test_shawarma_app_has_only_the_required_mobile_cart_privileges(): void
    {
        $privileges = DB::selectOne(
            <<<'SQL'
                SELECT
                    has_table_privilege(
                        'shawarma_app',
                        'public.mobile_carts',
                        'SELECT'
                    ) AS table_select,
                    has_table_privilege(
                        'shawarma_app',
                        'public.mobile_carts',
                        'INSERT'
                    ) AS table_insert,
                    has_table_privilege(
                        'shawarma_app',
                        'public.mobile_carts',
                        'UPDATE'
                    ) AS table_update,
                    has_table_privilege(
                        'shawarma_app',
                        'public.mobile_carts',
                        'DELETE'
                    ) AS table_delete,
                    has_sequence_privilege(
                        'shawarma_app',
                        'public.mobile_carts_id_seq',
                        'USAGE'
                    ) AS sequence_usage,
                    has_sequence_privilege(
                        'shawarma_app',
                        'public.mobile_carts_id_seq',
                        'SELECT'
                    ) AS sequence_select
                SQL
        );

        $this->assertTrue((bool) $privileges->table_select);
        $this->assertTrue((bool) $privileges->table_insert);
        $this->assertTrue((bool) $privileges->table_update);
        $this->assertTrue((bool) $privileges->table_delete);
        $this->assertTrue((bool) $privileges->sequence_usage);
        $this->assertFalse((bool) $privileges->sequence_select);
    }

    private function createMaintenanceCart(): int|string
    {
        $id = $this->insertMobileCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'maintenance',
                'status_changed_at' => self::MAINTENANCE_AT,
            ]);

        return $id;
    }

    private function createRetiredCart(): int|string
    {
        $id = $this->insertMobileCart();

        DB::table('mobile_carts')
            ->where('id', $id)
            ->update([
                'status' => 'retired',
                'status_changed_at' => self::RETIRED_AT,
                'retired_at' => self::RETIRED_AT,
            ]);

        return $id;
    }

    private function insertMobileCart(array $overrides = []): int|string
    {
        return DB::table('mobile_carts')->insertGetId(array_replace([
            'asset_code' => 'CART-001',
            'status' => 'in_service',
            'status_changed_at' => self::STATUS_CHANGED_AT,
            'retired_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ], $overrides));
    }
}
