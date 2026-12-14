<?php

namespace App\Services;

use App\Models\CartDeployment;
use App\Models\Location;
use App\Models\MobileCart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

final class CartDeploymentLockCoordinator
{
    private const ACQUISITION_SETTING = 'mjs.cart_deployment_lock_acquired';

    private const ACQUISITION_MARKER = 'acquired';

    private const MAX_BIGINT_ID = '9223372036854775807';

    public function acquire(
        CartDeploymentLockPlan $plan
    ): CartDeploymentLockedRecords {
        $locationModel = new Location;
        $mobileCartModel = new MobileCart;
        $cartDeploymentModel = new CartDeployment;

        $connection = $locationModel->getConnection();

        if (
            $connection !== $mobileCartModel->getConnection()
            || $connection !== $cartDeploymentModel->getConnection()
        ) {
            throw new LogicException(
                'Location, MobileCart, and CartDeployment must use the same database connection.'
            );
        }

        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException(
                'Cart deployment row locking requires a PostgreSQL connection.'
            );
        }

        if ($connection->transactionLevel() < 1) {
            throw new LogicException(
                'Cart deployment locks can only be acquired inside an active database transaction.'
            );
        }

        $locationIds = $this->normalizeIds($plan->locationIds, 'location');
        $mobileCartIds = $this->normalizeIds($plan->mobileCartIds, 'mobile cart');
        $cartDeploymentIds = $this->normalizeIds(
            $plan->cartDeploymentIds,
            'cart deployment'
        );
        $expectedDeploymentParents = $this->normalizeExpectedDeploymentParents(
            $plan->expectedDeploymentParents,
            $locationIds,
            $mobileCartIds,
            $cartDeploymentIds
        );

        $acquisitionState = $connection->selectOne(
            'SELECT current_setting(?, true) AS acquisition_marker',
            [self::ACQUISITION_SETTING]
        );

        if (($acquisitionState->acquisition_marker ?? null) === self::ACQUISITION_MARKER) {
            throw new LogicException(
                'Cart deployment locks can only be acquired once per database transaction.'
            );
        }

        $connection->selectOne(
            'SELECT set_config(?, ?, true) AS acquisition_marker',
            [self::ACQUISITION_SETTING, self::ACQUISITION_MARKER]
        );

        $locations = $this->lockLocations($locationModel, $locationIds);
        $this->assertRecordsFound($locationIds, $locations, 'locations');

        $mobileCarts = $this->lockMobileCarts($mobileCartModel, $mobileCartIds);
        $this->assertRecordsFound($mobileCartIds, $mobileCarts, 'mobile carts');

        $cartDeployments = $this->lockCartDeployments(
            $cartDeploymentModel,
            $cartDeploymentIds
        );
        $this->assertRecordsFound(
            $cartDeploymentIds,
            $cartDeployments,
            'cart deployments'
        );

        $this->assertDeploymentParentsMatchPlan(
            $expectedDeploymentParents,
            $cartDeployments
        );

        return new CartDeploymentLockedRecords(
            locations: $locations,
            mobileCarts: $mobileCarts,
            cartDeployments: $cartDeployments,
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<int|string, Location>
     */
    private function lockLocations(Location $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->keyRecordsById(
            $model->newQuery()
                ->whereKey($ids)
                ->orderBy($model->getKeyName())
                ->lockForNoKeyUpdate()
                ->get()
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<int|string, MobileCart>
     */
    private function lockMobileCarts(MobileCart $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->keyRecordsById(
            $model->newQuery()
                ->whereKey($ids)
                ->orderBy($model->getKeyName())
                ->lockForNoKeyUpdate()
                ->get()
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<int|string, CartDeployment>
     */
    private function lockCartDeployments(CartDeployment $model, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->keyRecordsById(
            $model->newQuery()
                ->whereKey($ids)
                ->orderBy($model->getKeyName())
                ->lockForNoKeyUpdate()
                ->get()
        );
    }

    /**
     * @param  array<int|string, array{location_id: int|string, mobile_cart_id: int|string}>  $expectedParents
     * @param  array<int|string, CartDeployment>  $cartDeployments
     */
    private function assertDeploymentParentsMatchPlan(
        array $expectedParents,
        array $cartDeployments
    ): void {
        foreach ($expectedParents as $deploymentId => $expected) {
            $deployment = $cartDeployments[$deploymentId];
            $actualLocationId = $this->normalizeId(
                $deployment->getAttribute('location_id'),
                'locked deployment location'
            );
            $actualMobileCartId = $this->normalizeId(
                $deployment->getAttribute('mobile_cart_id'),
                'locked deployment mobile cart'
            );

            if (
                $actualLocationId !== $expected['location_id']
                || $actualMobileCartId !== $expected['mobile_cart_id']
            ) {
                throw new UnexpectedValueException(sprintf(
                    'Lock plan is stale for cart deployment %s: expected location %s and mobile cart %s, but the locked record references location %s and mobile cart %s.',
                    $deploymentId,
                    $expected['location_id'],
                    $expected['mobile_cart_id'],
                    $actualLocationId,
                    $actualMobileCartId
                ));
            }
        }
    }

    /**
     * @param  list<string>  $requestedIds
     * @param  array<int|string, Model>  $records
     */
    private function assertRecordsFound(
        array $requestedIds,
        array $records,
        string $recordType
    ): void {
        $missingIds = [];

        foreach ($requestedIds as $id) {
            if (! array_key_exists($id, $records)) {
                $missingIds[] = $id;
            }
        }

        if ($missingIds !== []) {
            throw new ModelNotFoundException(sprintf(
                'Could not lock requested %s; missing IDs: %s.',
                $recordType,
                implode(', ', $missingIds)
            ));
        }
    }

    /**
     * @param  array<int|string, array{location_id: int|string, mobile_cart_id: int|string}>  $expectedParents
     * @param  list<string>  $locationIds
     * @param  list<string>  $mobileCartIds
     * @param  list<string>  $cartDeploymentIds
     * @return array<int|string, array{location_id: string, mobile_cart_id: string}>
     */
    private function normalizeExpectedDeploymentParents(
        array $expectedParents,
        array $locationIds,
        array $mobileCartIds,
        array $cartDeploymentIds
    ): array {
        $normalized = [];

        foreach ($expectedParents as $deploymentId => $parents) {
            $deploymentId = $this->normalizeId(
                $deploymentId,
                'expected cart deployment'
            );

            if (! is_array($parents)
                || ! array_key_exists('location_id', $parents)
                || ! array_key_exists('mobile_cart_id', $parents)) {
                throw new InvalidArgumentException(
                    'Each expected deployment relationship must include location_id and mobile_cart_id.'
                );
            }

            if (array_key_exists($deploymentId, $normalized)) {
                throw new InvalidArgumentException(sprintf(
                    'Expected deployment relationships contain duplicate ID %s.',
                    $deploymentId
                ));
            }

            $locationId = $this->normalizeId(
                $parents['location_id'],
                'expected deployment location'
            );
            $mobileCartId = $this->normalizeId(
                $parents['mobile_cart_id'],
                'expected deployment mobile cart'
            );

            if (! in_array($deploymentId, $cartDeploymentIds, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Expected parent relationships were supplied for unrequested cart deployment %s.',
                    $deploymentId
                ));
            }

            if (! in_array($locationId, $locationIds, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Expected location %s for cart deployment %s is not included in the lock plan.',
                    $locationId,
                    $deploymentId
                ));
            }

            if (! in_array($mobileCartId, $mobileCartIds, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Expected mobile cart %s for cart deployment %s is not included in the lock plan.',
                    $mobileCartId,
                    $deploymentId
                ));
            }

            $normalized[$deploymentId] = [
                'location_id' => $locationId,
                'mobile_cart_id' => $mobileCartId,
            ];
        }

        foreach ($cartDeploymentIds as $deploymentId) {
            if (! array_key_exists($deploymentId, $normalized)) {
                throw new InvalidArgumentException(sprintf(
                    'Expected parent relationships are required for requested cart deployment %s.',
                    $deploymentId
                ));
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int|string, Model>  $records
     * @return array<int|string, Model>
     */
    private function keyRecordsById(iterable $records): array
    {
        $keyed = [];

        foreach ($records as $record) {
            $keyed[(string) $record->getKey()] = $record;
        }

        return $keyed;
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids, string $recordType): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            $normalizedId = $this->normalizeId($id, $recordType);
            $normalized[$normalizedId] = $normalizedId;
        }

        $values = array_values($normalized);

        usort($values, static function (string $left, string $right): int {
            return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
        });

        return $values;
    }

    private function normalizeId(mixed $id, string $recordType): string
    {
        if (is_int($id)) {
            if ($id < 0) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid %s ID: IDs must be non-negative integers.',
                    $recordType
                ));
            }

            $normalizedId = (string) $id;
        } elseif (is_string($id) && preg_match('/^[0-9]+$/D', $id) === 1) {
            $normalizedId = ltrim($id, '0');
            $normalizedId = $normalizedId === '' ? '0' : $normalizedId;
        } else {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s ID; expected a non-negative integer or decimal integer string.',
                $recordType
            ));
        }

        if (
            strlen($normalizedId) > strlen(self::MAX_BIGINT_ID)
            || (
                strlen($normalizedId) === strlen(self::MAX_BIGINT_ID)
                && strcmp($normalizedId, self::MAX_BIGINT_ID) > 0
            )
        ) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s ID: value exceeds the PostgreSQL BIGINT range.',
                $recordType
            ));
        }

        return $normalizedId;
    }
}
