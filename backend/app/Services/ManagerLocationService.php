<?php

namespace App\Services;

use App\Models\CartDeployment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManagerLocationService
{
    public function __construct(
        private readonly CartDeploymentLockCoordinator $deploymentLocks,
    ) {}

    public function index(
        bool $includeMobileCarts = true,
        bool $includeDeployments = true,
        bool $activeDeploymentsOnly = false,
    ): array
    {
        $locations = DB::table('locations')
            ->leftJoin('inventory_accounts', function ($join): void {
                $join->on('inventory_accounts.location_id', '=', 'locations.id')
                    ->whereNull('inventory_accounts.mobile_cart_id');
            })
            ->orderBy('locations.id')
            ->get([
                'locations.id',
                'locations.location_code',
                'locations.name',
                'locations.location_type',
                'locations.status',
                'locations.closed_at',
                'locations.latitude',
                'locations.longitude',
                'locations.routing_coordinates_confirmed_at',
                'inventory_accounts.id as inventory_account_id',
                'inventory_accounts.is_active as inventory_account_active',
            ]);

        $mobileCarts = collect();
        if ($includeMobileCarts) {
            $mobileCarts = DB::table('mobile_carts')
                ->leftJoin('inventory_accounts', function ($join): void {
                    $join->on('inventory_accounts.mobile_cart_id', '=', 'mobile_carts.id')
                        ->whereNull('inventory_accounts.location_id');
                })
                ->orderBy('mobile_carts.id')
                ->get([
                    'mobile_carts.id',
                    'mobile_carts.asset_code',
                    'mobile_carts.name',
                    'mobile_carts.details',
                    'mobile_carts.status',
                    'mobile_carts.status_changed_at',
                    'mobile_carts.retired_at',
                    'mobile_carts.latitude',
                    'mobile_carts.longitude',
                    'mobile_carts.routing_coordinates_confirmed_at',
                    'inventory_accounts.id as inventory_account_id',
                    'inventory_accounts.is_active as inventory_account_active',
                ]);
        }

        $deployments = collect();
        if ($includeDeployments) {
            $deploymentQuery = DB::table('cart_deployments')
                ->join('mobile_carts', 'mobile_carts.id', '=', 'cart_deployments.mobile_cart_id')
                ->join('locations', 'locations.id', '=', 'cart_deployments.location_id');
            if ($activeDeploymentsOnly) {
                $deploymentQuery->where('cart_deployments.status', 'active');
            }
            $deployments = $deploymentQuery
                ->orderByDesc('cart_deployments.scheduled_start_at')
                ->orderByDesc('cart_deployments.id')
                ->get([
                    'cart_deployments.id',
                    'cart_deployments.mobile_cart_id',
                    'mobile_carts.asset_code',
                    'mobile_carts.name as mobile_cart_name',
                    'cart_deployments.location_id',
                    'locations.name as location_name',
                    'locations.latitude as location_latitude',
                    'locations.longitude as location_longitude',
                    'cart_deployments.status',
                    'cart_deployments.scheduled_start_at',
                    'cart_deployments.scheduled_end_at',
                    'cart_deployments.started_at',
                    'cart_deployments.closed_at',
                    'cart_deployments.cancelled_at',
                ]);
        }

        return [
            'locations' => $locations,
            'mobile_carts' => $mobileCarts,
            'deployments' => $deployments,
        ];
    }

    public function createLocation(array $data): int
    {
        return DB::transaction(function () use ($data): int {
            $now = now();
            $locationId = DB::table('locations')->insertGetId([
                'location_code' => mb_strtoupper(trim($data['location_code'])),
                'name' => trim($data['name']),
                'location_type' => $data['location_type'],
                'status' => 'active',
                'closed_at' => null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'routing_coordinates_confirmed_at' => isset($data['latitude']) ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('inventory_accounts')->insert([
                'location_id' => $locationId,
                'mobile_cart_id' => null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return (int) $locationId;
        });
    }

    public function updateLocation(int $locationId, array $data): void
    {
        DB::transaction(function () use ($locationId, $data): void {
            $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
                locationIds: [$locationId],
                mobileCartIds: [],
                cartDeploymentIds: [],
                expectedDeploymentParents: [],
            ));

            $location = DB::table('locations')->where('id', $locationId)->first();
            if (! $location) {
                abort(404);
            }

            $attributes = ['updated_at' => now()];
            if (array_key_exists('name', $data)) {
                $attributes['name'] = trim($data['name']);
            }
            if (array_key_exists('status', $data) && $data['status'] !== $location->status) {
                if ($location->status !== 'active' || $data['status'] !== 'closed') {
                    throw ValidationException::withMessages([
                        'status' => 'Closed locations cannot be reopened.',
                    ]);
                }
                if (DB::table('cart_deployments')
                    ->where('location_id', $locationId)
                    ->whereIn('status', ['planned', 'active'])
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'Locations with planned or active cart deployments cannot be closed.',
                    ]);
                }
                $attributes['status'] = 'closed';
                $attributes['closed_at'] = now();
            }
            if (array_key_exists('latitude', $data)) {
                $attributes['latitude'] = $data['latitude'];
                $attributes['longitude'] = $data['longitude'];
                $attributes['routing_coordinates_confirmed_at'] = now();
            }
            DB::table('locations')->where('id', $locationId)->update($attributes);
        });
    }

    public function createMobileCart(array $data): int
    {
        return DB::transaction(function () use ($data): int {
            $now = now();
            $cartId = DB::table('mobile_carts')->insertGetId([
                'asset_code' => mb_strtoupper(trim($data['asset_code'])),
                'name' => trim($data['name']),
                'details' => isset($data['details']) ? trim($data['details']) : null,
                'status' => 'in_service',
                'status_changed_at' => $now,
                'retired_at' => null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'routing_coordinates_confirmed_at' => isset($data['latitude']) ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('inventory_accounts')->insert([
                'location_id' => null,
                'mobile_cart_id' => $cartId,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return (int) $cartId;
        });
    }

    public function updateMobileCart(int $cartId, array $data): void
    {
        DB::transaction(function () use ($cartId, $data): void {
            $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
                locationIds: [],
                mobileCartIds: [$cartId],
                cartDeploymentIds: [],
                expectedDeploymentParents: [],
            ));

            $cart = DB::table('mobile_carts')->where('id', $cartId)->first();
            if (! $cart) {
                abort(404);
            }

            $attributes = ['updated_at' => now()];
            if (array_key_exists('name', $data)) {
                $attributes['name'] = trim($data['name']);
            }
            if (array_key_exists('details', $data)) {
                $attributes['details'] = $data['details'] === null ? null : trim($data['details']);
            }
            if (array_key_exists('status', $data) && $data['status'] !== $cart->status) {
                $validTransition = ($cart->status === 'in_service'
                        && in_array($data['status'], ['maintenance', 'retired'], true))
                    || ($cart->status === 'maintenance'
                        && in_array($data['status'], ['in_service', 'retired'], true));
                if (! $validTransition) {
                    throw ValidationException::withMessages([
                        'status' => 'The mobile cart cannot transition from its current status.',
                    ]);
                }
                if (in_array($data['status'], ['maintenance', 'retired'], true)
                    && DB::table('cart_deployments')
                        ->where('mobile_cart_id', $cartId)
                        ->whereIn('status', ['planned', 'active'])
                        ->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'A mobile cart with planned or active deployments cannot enter maintenance or retire.',
                    ]);
                }
                $attributes['status'] = $data['status'];
                $attributes['status_changed_at'] = now();
                if ($data['status'] === 'retired') {
                    $attributes['retired_at'] = now();
                }
            }
            if (array_key_exists('latitude', $data)) {
                $attributes['latitude'] = $data['latitude'];
                $attributes['longitude'] = $data['longitude'];
                $attributes['routing_coordinates_confirmed_at'] = now();
            }
            DB::table('mobile_carts')->where('id', $cartId)->update($attributes);
        });
    }

    public function createDeployment(array $data): int
    {
        $startAt = $this->manilaTimestamp($data['scheduled_start_at']);
        $endAt = $this->manilaTimestamp($data['scheduled_end_at']);
        if ($startAt->greaterThanOrEqualTo($endAt)) {
            throw ValidationException::withMessages([
                'scheduled_end_at' => 'The deployment must end after it starts.',
            ]);
        }

        return DB::transaction(function () use ($data, $startAt, $endAt): int {
            $locked = $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
                locationIds: [(int) $data['location_id']],
                mobileCartIds: [(int) $data['mobile_cart_id']],
                cartDeploymentIds: [],
                expectedDeploymentParents: [],
            ));
            if ($locked->locations[(int) $data['location_id']]->status !== 'active'
                || $locked->mobileCarts[(int) $data['mobile_cart_id']]->status !== 'in_service') {
                throw ValidationException::withMessages([
                    'deployment' => 'Only an active location and in-service mobile cart can be scheduled.',
                ]);
            }

            $now = now();

            return (int) DB::table('cart_deployments')->insertGetId([
                'mobile_cart_id' => (int) $data['mobile_cart_id'],
                'location_id' => (int) $data['location_id'],
                'status' => 'planned',
                'scheduled_start_at' => $startAt,
                'scheduled_end_at' => $endAt,
                'started_at' => null,
                'closed_at' => null,
                'cancelled_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function updateDeploymentSchedule(int $deploymentId, array $data): void
    {
        $endAt = $this->manilaTimestamp($data['scheduled_end_at']);

        DB::transaction(function () use ($deploymentId, $data, $endAt): void {
            $deployment = $this->lockDeployment($deploymentId);
            if ($deployment->status === 'planned') {
                if (! isset($data['scheduled_start_at'])) {
                    throw ValidationException::withMessages([
                        'scheduled_start_at' => 'Planned deployments require a scheduled start.',
                    ]);
                }
                $startAt = $this->manilaTimestamp($data['scheduled_start_at']);
                if ($startAt->greaterThanOrEqualTo($endAt)) {
                    throw ValidationException::withMessages([
                        'scheduled_end_at' => 'The deployment must end after it starts.',
                    ]);
                }

                DB::table('cart_deployments')->where('id', $deploymentId)->update([
                    'scheduled_start_at' => $startAt,
                    'scheduled_end_at' => $endAt,
                    'updated_at' => now(),
                ]);

                return;
            }
            if ($deployment->status !== 'active'
                || $endAt->lessThanOrEqualTo($deployment->scheduled_end_at)
                || (isset($data['scheduled_start_at'])
                    && ! $this->manilaTimestamp($data['scheduled_start_at'])
                        ->equalTo($deployment->scheduled_start_at))) {
                throw ValidationException::withMessages([
                    'deployment' => 'Active deployments may only be extended without changing their start.',
                ]);
            }

            DB::table('cart_deployments')->where('id', $deploymentId)->update([
                'scheduled_end_at' => $endAt,
                'updated_at' => now(),
            ]);
        });
    }

    public function changeDeploymentStatus(int $deploymentId, string $action): void
    {
        DB::transaction(function () use ($deploymentId, $action): void {
            $deployment = $this->lockDeployment($deploymentId);
            $now = now();

            $change = match ($action) {
                'activate' => [
                    'status' => 'active',
                    'started_at' => $now,
                    'updated_at' => $now,
                ],
                'cancel' => [
                    'status' => 'cancelled',
                    'cancelled_at' => $now,
                    'updated_at' => $now,
                ],
                'close' => [
                    'status' => 'closed',
                    'closed_at' => $now,
                    'updated_at' => $now,
                ],
                default => throw ValidationException::withMessages([
                    'action' => 'Unsupported deployment action.',
                ]),
            };

            if ($action === 'activate'
                && ($deployment->status !== 'planned'
                    || $now->lessThan($deployment->scheduled_start_at)
                    || $now->greaterThanOrEqualTo($deployment->scheduled_end_at))) {
                throw ValidationException::withMessages([
                    'A planned deployment can be activated only during its scheduled period.',
                ]);
            }
            if ($action === 'close'
                && ($deployment->status !== 'active'
                    || $now->lessThanOrEqualTo($deployment->started_at)
                    || $now->greaterThan($deployment->scheduled_end_at))) {
                throw ValidationException::withMessages([
                    'deployment' => 'An active deployment can only be closed between its start and scheduled end.',
                ]);
            }
            if ($action === 'cancel' && $deployment->status !== 'planned') {
                throw ValidationException::withMessages([
                    'deployment' => 'Only planned deployments can be cancelled.',
                ]);
            }

            DB::table('cart_deployments')->where('id', $deploymentId)->update($change);
        });
    }

    private function lockDeployment(int $deploymentId): CartDeployment
    {
        $reference = DB::table('cart_deployments')
            ->where('id', $deploymentId)
            ->first();
        if (! $reference) {
            abort(404);
        }
        $parents = [
            $deploymentId => [
                'location_id' => (int) $reference->location_id,
                'mobile_cart_id' => (int) $reference->mobile_cart_id,
            ],
        ];
        $locked = $this->deploymentLocks->acquire(new CartDeploymentLockPlan(
            locationIds: [(int) $reference->location_id],
            mobileCartIds: [(int) $reference->mobile_cart_id],
            cartDeploymentIds: [$deploymentId],
            expectedDeploymentParents: $parents,
        ));

        return $locked->cartDeployments[$deploymentId];
    }

    private function manilaTimestamp(string $value): Carbon
    {
        return Carbon::parse($value, 'Asia/Manila')->utc();
    }
}
