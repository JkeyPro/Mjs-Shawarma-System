<?php

namespace App\Services\Routing;

final readonly class LocationRoutingResult
{
    public function __construct(
        public int $inventoryAccountId,
        public int $locationId,
        public ?int $mobileCartId,
        public float $distanceMeters,
    ) {}
}
