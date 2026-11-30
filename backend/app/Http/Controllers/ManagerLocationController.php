<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\ManagerLocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ManagerLocationController extends Controller
{
    public function __construct(
        private readonly ManagerLocationService $locations,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->manager($request);

        return response()->json($this->locations->index());
    }

    public function storeLocation(Request $request): JsonResponse
    {
        $this->manager($request);
        if (is_string($request->input('location_code'))) {
            $request->merge(['location_code' => mb_strtoupper(trim($request->input('location_code')))]);
        }
        $data = $request->validate([
            'location_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/', 'unique:locations,location_code'],
            'name' => ['required', 'string', 'max:150'],
            'location_type' => ['required', 'in:permanent_branch,temporary_event'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'coordinates_confirmed' => ['required_with:latitude,longitude', 'accepted'],
        ]);
        $this->requireConfirmedCoordinates($data);

        return response()->json([
            'location_id' => $this->locations->createLocation($data),
        ], 201);
    }

    public function updateLocation(Request $request, int $location): JsonResponse
    {
        $this->manager($request);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'status' => ['sometimes', 'required', 'in:active,closed'],
            'latitude' => ['sometimes', 'required', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'required', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'coordinates_confirmed' => ['required_with:latitude,longitude', 'accepted'],
        ]);
        $this->requireConfirmedCoordinates($data);
        $this->locations->updateLocation($location, $data);

        return response()->json(['updated' => true]);
    }

    public function storeMobileCart(Request $request): JsonResponse
    {
        $this->manager($request);
        if (is_string($request->input('asset_code'))) {
            $request->merge(['asset_code' => mb_strtoupper(trim($request->input('asset_code')))]);
        }
        $data = $request->validate([
            'asset_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/', 'unique:mobile_carts,asset_code'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'coordinates_confirmed' => ['required_with:latitude,longitude', 'accepted'],
        ]);
        $this->requireConfirmedCoordinates($data);

        return response()->json([
            'mobile_cart_id' => $this->locations->createMobileCart($data),
        ], 201);
    }

    public function updateMobileCart(Request $request, int $mobileCart): JsonResponse
    {
        $this->manager($request);
        $data = $request->validate([
            'status' => ['sometimes', 'required', 'in:in_service,maintenance,retired'],
            'latitude' => ['sometimes', 'required', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'required', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'coordinates_confirmed' => ['required_with:latitude,longitude', 'accepted'],
        ]);
        $this->requireConfirmedCoordinates($data);
        $this->locations->updateMobileCart($mobileCart, $data);

        return response()->json(['updated' => true]);
    }

    public function storeDeployment(Request $request): JsonResponse
    {
        $this->manager($request);
        $data = $request->validate([
            'mobile_cart_id' => ['required', 'integer', 'exists:mobile_carts,id'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'scheduled_start_at' => ['required', 'date'],
            'scheduled_end_at' => ['required', 'date', 'after:scheduled_start_at'],
        ]);

        return response()->json([
            'deployment_id' => $this->locations->createDeployment($data),
        ], 201);
    }

    public function updateDeployment(Request $request, int $deployment): JsonResponse
    {
        $this->manager($request);
        $data = $request->validate([
            'scheduled_start_at' => ['sometimes', 'date'],
            'scheduled_end_at' => ['required', 'date'],
        ]);
        $this->locations->updateDeploymentSchedule($deployment, $data);

        return response()->json(['updated' => true]);
    }

    public function changeDeploymentStatus(
        Request $request,
        int $deployment,
        string $action,
    ): JsonResponse {
        $this->manager($request);
        abort_unless(in_array($action, ['activate', 'cancel', 'close'], true), 404);
        $this->locations->changeDeploymentStatus($deployment, $action);

        return response()->json(['updated' => true]);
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

    private function requireConfirmedCoordinates(array $data): void
    {
        if (array_key_exists('latitude', $data) !== array_key_exists('longitude', $data)) {
            throw ValidationException::withMessages([
                'latitude' => 'Latitude and longitude must be provided together.',
            ]);
        }
        if (array_key_exists('latitude', $data) && ! ($data['coordinates_confirmed'] ?? false)) {
            throw ValidationException::withMessages([
                'coordinates_confirmed' => 'Confirm the location coordinates before saving them.',
            ]);
        }
    }
}
