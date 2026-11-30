<?php

namespace App\Services;

final readonly class CartDeploymentLockPlan
{
    /**
     * @param  list<int|string>  $locationIds
     * @param  list<int|string>  $mobileCartIds
     * @param  list<int|string>  $cartDeploymentIds
     * @param  array<int|string, array{location_id: int|string, mobile_cart_id: int|string}>  $expectedDeploymentParents
     */
    public function __construct(
        public array $locationIds,
        public array $mobileCartIds,
        public array $cartDeploymentIds,
        public array $expectedDeploymentParents,
    ) {}
}
