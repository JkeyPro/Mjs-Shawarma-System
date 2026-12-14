<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\ManagerDeliveryZoneService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManagerCoverageController extends Controller
{
    public function __construct(
        private readonly ManagerDeliveryZoneService $deliveryZones,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->manager($request);

        $zones = DB::table('delivery_zones')
            ->leftJoin('employees as creators', 'creators.id', '=', 'delivery_zones.created_by_employee_id')
            ->leftJoin('employees as updaters', 'updaters.id', '=', 'delivery_zones.updated_by_employee_id')
            ->orderBy('delivery_zones.name')
            ->get([
                'delivery_zones.id',
                'delivery_zones.name',
                'delivery_zones.fixed_delivery_fee',
                'delivery_zones.is_active',
                'delivery_zones.created_at',
                'delivery_zones.updated_at',
                'creators.full_name as created_by',
                'updaters.full_name as updated_by',
            ]);
        $zoneBarangays = DB::table('delivery_zone_barangays')
            ->join('delivery_zones', 'delivery_zones.id', '=', 'delivery_zone_barangays.delivery_zone_id')
            ->join('barangays', 'barangays.id', '=', 'delivery_zone_barangays.barangay_id')
            ->leftJoin('employees', 'employees.id', '=', 'delivery_zone_barangays.assigned_by_employee_id')
            ->orderBy('barangays.name')
            ->get([
                'delivery_zone_barangays.delivery_zone_id',
                'delivery_zones.name as delivery_zone_name',
                'delivery_zones.is_active as delivery_zone_active',
                'delivery_zone_barangays.barangay_id',
                'barangays.name as barangay_name',
                'barangays.is_active as barangay_active',
                'employees.full_name as assigned_by',
            ]);
        $barangays = DB::table('barangays')
            ->where('barangays.city', 'Tagum City')
            ->leftJoin(
                'active_delivery_zone_barangays',
                'active_delivery_zone_barangays.barangay_id',
                '=',
                'barangays.id',
            )
            ->leftJoin(
                'delivery_zones as active_zones',
                'active_zones.id',
                '=',
                'active_delivery_zone_barangays.delivery_zone_id',
            )
            ->orderBy('barangays.name')
            ->get([
                'barangays.id',
                'barangays.name',
                'barangays.code',
                'barangays.is_active',
                'active_delivery_zone_barangays.delivery_zone_id as active_delivery_zone_id',
                'active_zones.name as active_delivery_zone_name',
            ]);
        $overlapIds = $zoneBarangays
            ->where('delivery_zone_active', true)
            ->where('barangay_active', true)
            ->groupBy('barangay_id')
            ->filter(fn ($rows) => $rows->count() > 1)
            ->keys()
            ->map(static fn ($id): int => (int) $id)
            ->values();

        return response()->json([
            'zones' => $zones,
            'zone_barangays' => $zoneBarangays,
            'barangays' => $barangays,
            'overlapping_active_barangay_ids' => $overlapIds,
        ]);
    }

    public function storeZone(Request $request): JsonResponse
    {
        $manager = $this->manager($request);

        return response()->json([
            'zone' => $this->deliveryZones->saveZone(
                $this->validatedZone($request),
                $manager,
            ),
        ], 201);
    }

    public function updateZone(Request $request, int $zone): JsonResponse
    {
        return response()->json([
            'zone' => $this->deliveryZones->saveZone(
                $this->validatedZone($request),
                $this->manager($request),
                $zone,
            ),
        ]);
    }

    public function storeBarangay(Request $request): JsonResponse
    {
        $this->manager($request);

        return response()->json([
            'barangay' => $this->deliveryZones->saveBarangay($this->validatedBarangay($request)),
        ], 201);
    }

    public function updateBarangay(Request $request, int $barangay): JsonResponse
    {
        $this->manager($request);

        return response()->json([
            'barangay' => $this->deliveryZones->saveBarangay(
                $this->validatedBarangay($request),
                $barangay,
            ),
        ]);
    }

    private function validatedZone(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'fixed_delivery_fee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'is_active' => ['required', 'boolean'],
            'barangay_ids' => ['present', 'array'],
            'barangay_ids.*' => ['integer', 'distinct', 'exists:barangays,id'],
        ]);
    }

    private function validatedBarangay(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:64'],
            'is_active' => ['required', 'boolean'],
        ]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }
}
