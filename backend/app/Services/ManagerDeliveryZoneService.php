<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManagerDeliveryZoneService
{
    public function saveZone(array $data, Employee $manager, ?int $zoneId = null): array
    {
        try {
            return DB::transaction(function () use ($data, $manager, $zoneId): array {
                $now = now();
                $zone = $zoneId === null
                    ? null
                    : DB::table('delivery_zones')->where('id', $zoneId)->lockForUpdate()->first();

                if ($zoneId !== null && $zone === null) {
                    abort(404);
                }

                $existingBarangayIds = $zone === null
                    ? collect()
                    : DB::table('delivery_zone_barangays')
                        ->where('delivery_zone_id', $zoneId)
                        ->orderBy('barangay_id')
                        ->pluck('barangay_id')
                        ->map(static fn ($id): int => (int) $id);
                $desiredBarangayIds = collect($data['barangay_ids'])
                    ->map(static fn ($id): int => (int) $id)
                    ->sort()
                    ->values();
                $removedBarangayIds = $existingBarangayIds->diff($desiredBarangayIds);
                $addedBarangayIds = $desiredBarangayIds->diff($existingBarangayIds);

                if ($zone !== null && $removedBarangayIds->isNotEmpty()) {
                    DB::table('delivery_zone_barangays')
                        ->where('delivery_zone_id', $zoneId)
                        ->whereIn('barangay_id', $removedBarangayIds)
                        ->delete();
                }

                $attributes = [
                    'name' => trim($data['name']),
                    'fixed_delivery_fee' => $data['fixed_delivery_fee'],
                    'is_active' => $data['is_active'],
                    'updated_by_employee_id' => $manager->id,
                    'updated_at' => $now,
                ];

                if ($zone === null) {
                    $attributes['created_by_employee_id'] = $manager->id;
                    $attributes['created_at'] = $now;
                    $zoneId = (int) DB::table('delivery_zones')->insertGetId($attributes);
                } else {
                    DB::table('delivery_zones')->where('id', $zoneId)->update($attributes);
                }

                foreach ($addedBarangayIds as $barangayId) {
                    DB::table('delivery_zone_barangays')->insert([
                        'delivery_zone_id' => $zoneId,
                        'barangay_id' => $barangayId,
                        'assigned_by_employee_id' => $manager->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                return (array) DB::table('delivery_zones')->where('id', $zoneId)->first();
            });
        } catch (QueryException $exception) {
            $this->rethrowKnownConflict($exception, 'barangay_ids');
            $this->rethrowKnownConflict($exception, 'name');
            throw $exception;
        }
    }

    public function saveBarangay(array $data, ?int $barangayId = null): array
    {
        try {
            return DB::transaction(function () use ($data, $barangayId): array {
                $attributes = [
                    'name' => trim($data['name']),
                    'code' => isset($data['code']) && trim($data['code']) !== ''
                        ? trim($data['code'])
                        : null,
                    'city' => 'Tagum City',
                    'is_active' => $data['is_active'],
                    'updated_at' => now(),
                ];

                if ($barangayId === null) {
                    $attributes['created_at'] = now();
                    $barangayId = (int) DB::table('barangays')->insertGetId($attributes);
                } else {
                    $updated = DB::table('barangays')
                        ->where('id', $barangayId)
                        ->update($attributes);
                    if ($updated === 0 && ! DB::table('barangays')->where('id', $barangayId)->exists()) {
                        abort(404);
                    }
                }

                return (array) DB::table('barangays')->where('id', $barangayId)->first();
            });
        } catch (QueryException $exception) {
            $this->rethrowKnownConflict($exception, 'name');
            $this->rethrowKnownConflict($exception, 'code');
            throw $exception;
        }
    }

    private function rethrowKnownConflict(QueryException $exception, string $field): void
    {
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());
        $constraint = match ($field) {
            'barangay_ids' => 'delivery_zone_active_coverage_unique',
            'name' => 'normalized_name_unique',
            'code' => 'barangays_code_unique',
        };

        if (($exception->errorInfo[0] ?? null) === '23505'
            && str_contains($message, $constraint)) {
            $message = $field === 'barangay_ids'
                ? 'A barangay can belong to only one active delivery zone.'
                : 'This value is already in use.';

            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
