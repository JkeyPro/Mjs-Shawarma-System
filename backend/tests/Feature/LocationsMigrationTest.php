<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class LocationsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const CREATED_AT = '2026-11-29 08:00:00+00:00';

    private const UPDATED_AT = '2026-11-29 08:00:00+00:00';

    private const CLOSED_AT = '2026-11-29 09:30:45+00:00';

    public function test_it_creates_permanent_and_temporary_locations_with_bigint_ids_and_timestamptz_columns(): void
    {
        $branchId = $this->insertLocation([
            'location_code' => 'BRANCH-001',
            'location_type' => 'permanent_branch',
        ]);

        $eventId = $this->insertLocation([
            'location_code' => 'EVENT-001',
            'location_type' => 'temporary_event',
        ]);

        $this->assertGreaterThan(0, (int) $branchId);
        $this->assertGreaterThan((int) $branchId, (int) $eventId);

        $this->assertDatabaseHas('locations', [
            'id' => $branchId,
            'location_code' => 'BRANCH-001',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ]);

        $this->assertDatabaseHas('locations', [
            'id' => $eventId,
            'location_code' => 'EVENT-001',
            'location_type' => 'temporary_event',
            'status' => 'active',
        ]);

        $columns = DB::select(
            <<<'SQL'
                SELECT column_name, data_type
                FROM information_schema.columns
                WHERE table_schema = 'public'
                  AND table_name = 'locations'
                  AND column_name IN (
                      'id',
                      'closed_at',
                      'created_at',
                      'updated_at'
                  )
                SQL
        );

        $types = collect($columns)->pluck('data_type', 'column_name');

        $this->assertSame('bigint', $types->get('id'));
        $this->assertSame('timestamp with time zone', $types->get('closed_at'));
        $this->assertSame('timestamp with time zone', $types->get('created_at'));
        $this->assertSame('timestamp with time zone', $types->get('updated_at'));
    }

    public function test_a_new_location_cannot_start_closed(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'status' => 'closed',
            'closed_at' => self::CLOSED_AT,
        ]);
    }

    public function test_a_new_location_cannot_have_a_closed_at_timestamp(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'closed_at' => self::CLOSED_AT,
        ]);
    }

    #[DataProvider('invalidLocationCodes')]
    public function test_it_rejects_invalid_location_codes(string $code): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'location_code' => $code,
        ]);
    }

    public static function invalidLocationCodes(): array
    {
        return [
            'lowercase' => ['branch-001'],
            'embedded space' => ['BRANCH 001'],
            'leading whitespace' => [' BRANCH-001'],
            'trailing whitespace' => ['BRANCH-001 '],
            'leading hyphen' => ['-BRANCH-001'],
            'trailing hyphen' => ['BRANCH-001-'],
            'consecutive hyphens' => ['BRANCH--001'],
            'unsupported punctuation' => ['BRANCH_001'],
            'more than 64 characters' => [str_repeat('A', 65)],
        ];
    }

    public function test_location_codes_must_be_unique(): void
    {
        $this->insertLocation([
            'location_code' => 'BRANCH-001',
        ]);

        $this->expectException(QueryException::class);

        $this->insertLocation([
            'location_code' => 'BRANCH-001',
        ]);
    }

    public function test_a_64_character_location_code_is_allowed(): void
    {
        $code = str_repeat('A-', 31).'AA';

        $this->assertSame(64, strlen($code));

        $id = $this->insertLocation([
            'location_code' => $code,
        ]);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'location_code' => $code,
        ]);
    }

    public function test_location_type_must_be_allowed(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'location_type' => 'mobile_cart',
        ]);
    }

    public function test_status_must_be_allowed(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'status' => 'maintenance',
        ]);
    }

    public function test_name_cannot_be_blank(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'name' => " \t\n ",
        ]);
    }

    public function test_a_150_character_name_is_allowed(): void
    {
        $name = str_repeat('N', 150);
        $id = $this->insertLocation([
            'name' => $name,
        ]);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'name' => $name,
        ]);
    }

    public function test_a_151_character_name_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        $this->insertLocation([
            'name' => str_repeat('N', 151),
        ]);
    }

    public function test_location_code_cannot_be_changed(): void
    {
        $id = $this->insertLocation();

        $this->expectException(QueryException::class);

        DB::table('locations')
            ->where('id', $id)
            ->update(['location_code' => 'BRANCH-002']);
    }

    public function test_location_type_cannot_be_changed(): void
    {
        $id = $this->insertLocation();

        $this->expectException(QueryException::class);

        DB::table('locations')
            ->where('id', $id)
            ->update(['location_type' => 'temporary_event']);
    }

    public function test_name_can_be_changed(): void
    {
        $id = $this->insertLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update(['name' => 'Updated Branch Name']);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'name' => 'Updated Branch Name',
        ]);
    }

    public function test_active_to_active_is_allowed(): void
    {
        $id = $this->insertLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'active',
                'closed_at' => null,
                'name' => 'Renamed Active Branch',
            ]);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'status' => 'active',
            'closed_at' => null,
            'name' => 'Renamed Active Branch',
        ]);
    }

    public function test_active_to_closed_is_allowed_with_an_application_supplied_timestamp(): void
    {
        $id = $this->insertLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
                'updated_at' => self::CLOSED_AT,
            ]);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'status' => 'closed',
            'closed_at' => self::CLOSED_AT,
        ]);
    }

    public function test_active_to_closed_requires_closed_at(): void
    {
        $id = $this->insertLocation();

        $this->expectException(QueryException::class);

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'closed',
                'updated_at' => self::CLOSED_AT,
            ]);
    }

    public function test_closed_to_active_is_prohibited(): void
    {
        $id = $this->createClosedLocation();

        $this->expectException(QueryException::class);

        DB::table('locations')
            ->where('id', $id)
            ->update(['status' => 'active']);
    }

    public function test_closed_at_cannot_change_after_closure(): void
    {
        $id = $this->createClosedLocation();

        $this->expectException(QueryException::class);

        DB::table('locations')
            ->where('id', $id)
            ->update(['closed_at' => '2026-11-29 10:00:00+00:00']);
    }

    public function test_name_can_change_after_closure_when_status_and_closed_at_remain_consistent(): void
    {
        $id = $this->createClosedLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
                'name' => 'Archived Branch Name',
            ]);

        $this->assertDatabaseHas('locations', [
            'id' => $id,
            'status' => 'closed',
            'closed_at' => self::CLOSED_AT,
            'name' => 'Archived Branch Name',
        ]);
    }

    public function test_timestamps_are_timestamptz_and_round_trip_in_the_utc_session(): void
    {
        $id = $this->insertLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
                'updated_at' => self::CLOSED_AT,
            ]);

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
                    WHEN closed_at = CAST(? AS timestamptz) THEN 1
                    ELSE 0
                END AS same_instant
                FROM public.locations
                WHERE id = ?
                SQL,
            [self::CLOSED_AT, $id]
        );

        $this->assertSame(1, (int) $roundTrip->same_instant);
    }

    private function createClosedLocation(): int|string
    {
        $id = $this->insertLocation();

        DB::table('locations')
            ->where('id', $id)
            ->update([
                'status' => 'closed',
                'closed_at' => self::CLOSED_AT,
                'updated_at' => self::CLOSED_AT,
            ]);

        return $id;
    }

    private function insertLocation(array $overrides = []): int|string
    {
        return DB::table('locations')->insertGetId(array_replace([
            'location_code' => 'BRANCH-001',
            'name' => 'Test Location',
            'location_type' => 'permanent_branch',
            'status' => 'active',
            'closed_at' => null,
            'created_at' => self::CREATED_AT,
            'updated_at' => self::UPDATED_AT,
        ], $overrides));
    }
}
