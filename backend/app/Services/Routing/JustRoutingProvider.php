<?php

namespace App\Services\Routing;

use Illuminate\Http\Client\Factory;
use RuntimeException;

class JustRoutingProvider implements RoutingProvider
{
    public function __construct(
        private readonly Factory $http,
    ) {}

    public function geocode(string $text): ?array
    {
        $apiKey = (string) config('justrouting.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('Just Routing API key is not configured.');
        }

        $response = $this->http
            ->timeout(10)
            ->withToken($apiKey)
            ->acceptJson()
            ->get(
                rtrim((string) config('justrouting.base_url'), '/').'/geocode/v1/search',
                [
                    'text' => $text,
                    'limit' => 5,
                    'format' => 'json',
                ],
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Just Routing geocoding request failed.',
                $response->status(),
            );
        }

        $payload = $response->json();
        if (! is_array($payload) || ! is_array($payload['results'] ?? null)) {
            throw new RuntimeException('Just Routing returned an invalid geocoding response.');
        }

        $results = [];
        foreach ($payload['results'] as $result) {
            if (! is_array($result)
                || ! is_numeric($result['lon'] ?? null)
                || ! is_numeric($result['lat'] ?? null)) {
                continue;
            }

            $results[] = [
                'lon' => (float) $result['lon'],
                'lat' => (float) $result['lat'],
                'formatted' => (string) ($result['formatted'] ?? ''),
                'place_id' => isset($result['place_id'])
                    ? (string) $result['place_id']
                    : null,
                'components' => is_array($result['components'] ?? null)
                    ? $result['components']
                    : (is_array($result['address'] ?? null) ? $result['address'] : []),
            ];
        }

        return $results;
    }

    public function motorcycleDistances(
        float $originLongitude,
        float $originLatitude,
        array $destinations,
    ): array {
        $apiKey = (string) config('justrouting.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('Just Routing API key is not configured.');
        }

        $coordinates = [sprintf('%.6F,%.6F', $originLongitude, $originLatitude)];

        foreach ($destinations as $destination) {
            $coordinates[] = sprintf(
                '%.6F,%.6F',
                (float) $destination['longitude'],
                (float) $destination['latitude'],
            );
        }

        $url = rtrim((string) config('justrouting.base_url'), '/')
            .'/table/v1/motorcycle/'.implode(';', $coordinates);

        $response = $this->http
            ->timeout(10)
            ->withToken($apiKey)
            ->acceptJson()
            ->get($url, [
                'sources' => '0',
                'destinations' => implode(';', range(1, count($destinations))),
                'annotations' => 'duration,distance',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Just Routing distance matrix request failed.',
                $response->status()
            );
        }

        $payload = $response->json();
        if (! is_array($payload)
            || ($payload['code'] ?? null) !== 'Ok'
            || ! is_array($payload['distances'] ?? null)) {
            throw new RuntimeException('Just Routing returned an invalid matrix response.');
        }

        $distanceRow = $payload['distances'][0] ?? null;
        if (! is_array($distanceRow) || count($distanceRow) !== count($destinations)) {
            throw new RuntimeException('Just Routing returned an invalid distance matrix.');
        }

        $results = [];
        foreach ($destinations as $index => $destination) {
            $distance = $distanceRow[$index] ?? null;
            if (! is_numeric($distance)) {
                continue;
            }

            $results[] = new LocationRoutingResult(
                inventoryAccountId: (int) $destination['inventory_account_id'],
                locationId: (int) $destination['location_id'],
                mobileCartId: $destination['mobile_cart_id'] === null
                    ? null
                    : (int) $destination['mobile_cart_id'],
                distanceMeters: (float) $distance,
            );
        }

        return $results;
    }
}
