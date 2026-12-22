<?php

namespace App\Services\Routing;

interface RoutingProvider
{
    /**
     * @return array<int, array{lon:float,lat:float,formatted:string,place_id:?string,components?:array<string,mixed>}>|null
     */
    public function geocode(string $text): ?array;

    /**
     * @param  array<int, array{inventory_account_id:int,location_id:int,mobile_cart_id:?int,longitude:float,latitude:float}>  $destinations
     * @return array<int, LocationRoutingResult>
     */
    public function motorcycleDistances(
        float $originLongitude,
        float $originLatitude,
        array $destinations,
    ): array;
}
