<?php

namespace App\Services;

use App\Models\CartDeployment;
use App\Models\Location;
use App\Models\MobileCart;

final readonly class CartDeploymentLockedRecords
{
    /**
     * @param  array<int|string, Location>  $locations
     * @param  array<int|string, MobileCart>  $mobileCarts
     * @param  array<int|string, CartDeployment>  $cartDeployments
     */
    public function __construct(
        public array $locations,
        public array $mobileCarts,
        public array $cartDeployments,
    ) {}
}
