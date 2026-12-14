<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Services\Routing\RoutingProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CustomerOriginResolver
{
    public function __construct(
        private readonly RoutingProvider $routing,
        private readonly BarangayBoundaryValidator $boundaries,
    ) {}

    /** @return array{latitude:float,longitude:float,basis:string,is_approximate:bool}|null */
    public function resolve(CustomerAddress $address): ?array
    {
        $barangay = $address->relationLoaded('barangay') ? $address->barangay : $address->barangay()->first();
        $hasLatitude = $address->latitude !== null;
        $hasLongitude = $address->longitude !== null;
        if ($hasLatitude || $hasLongitude) {
            if (! $hasLatitude || ! $hasLongitude || ! $barangay || ! $this->isValidBarangayCode($barangay->code)) {
                return null;
            }

            $latitude = round((float) $address->latitude, 6, PHP_ROUND_HALF_UP);
            $longitude = round((float) $address->longitude, 6, PHP_ROUND_HALF_UP);
            if (! $this->isCoordinatePair(['latitude' => $latitude, 'longitude' => $longitude])
                || ! $this->boundaries->contains((string) $barangay->code, $latitude, $longitude)) {
                return null;
            }

            return ['latitude' => $latitude, 'longitude' => $longitude, 'basis' => 'exact_address', 'is_approximate' => false];
        }

        if (! $barangay) {
            return null;
        }
        $static = config('delivery.tagum_barangay_coordinates.'.(string) $barangay->code);
        if ($this->isCoordinatePair($static)) {
            return ['latitude' => (float) $static['latitude'], 'longitude' => (float) $static['longitude'], 'basis' => 'barangay_representative', 'is_approximate' => true];
        }

        return $this->resolveFromGeocoder((string) $barangay->code, $barangay->name, $barangay->city);
    }

    private function resolveFromGeocoder(string $barangayCode, string $barangayName, string $city): ?array
    {
        $boundarySnapshot = (string) config('delivery.tagum_barangay_boundary_metadata.snapshot', 'unknown');
        $cacheKey = 'delivery:barangay-origin:'.sha1(strtolower($boundarySnapshot.'|'.$barangayCode.'|'.$barangayName.'|'.$city));
        $cached = Cache::get($cacheKey);
        if ($this->isVerifiedRepresentativeCoordinate($cached, $barangayCode)) {
            return [...$cached, 'basis' => 'barangay_representative', 'is_approximate' => true];
        }
        try {
            $results = $this->routing->geocode(sprintf('%s, %s, Davao del Norte, Philippines', $barangayName, $city)) ?? [];
        } catch (Throwable) {
            return null;
        }

        $verified = [];
        foreach ($results as $result) {
            if (! is_numeric($result['lat'] ?? null) || ! is_numeric($result['lon'] ?? null)
                || ! $this->matchesVerifiedComponents($result['components'] ?? [], $barangayName, $city)
                || ! $this->isWithinTagumBounds((float) $result['lat'], (float) $result['lon'])) {
                continue;
            }
            $coordinates = ['latitude' => (float) $result['lat'], 'longitude' => (float) $result['lon']];
            $verified[json_encode($coordinates)] = $coordinates;
        }
        if (count($verified) !== 1) {
            return null;
        }
        $coordinates = array_values($verified)[0];
        if (! $this->isVerifiedRepresentativeCoordinate($coordinates, $barangayCode)) {
            return null;
        }
        Cache::put($cacheKey, $coordinates, now()->addDays(30));

        return [...$coordinates, 'basis' => 'barangay_representative', 'is_approximate' => true];
    }

    private function matchesVerifiedComponents(mixed $components, string $barangayName, string $city): bool
    {
        if (! is_array($components) || $components === []) {
            return false;
        }
        $values = [];
        foreach ($components as $key => $value) {
            if (is_string($value)) {
                $values[strtolower((string) $key)][] = $value;
            } elseif (is_array($value)) {
                $componentType = $value['type'] ?? $value['kind'] ?? $value['class'] ?? null;
                $componentName = $value['name'] ?? $value['value'] ?? $value['text'] ?? null;
                if (is_string($componentType) && is_string($componentName)) {
                    $values[strtolower($componentType)][] = $componentName;
                }
                foreach ($value as $nestedKey => $nestedValue) {
                    if (is_string($nestedValue)) {
                        $values[strtolower((string) $nestedKey)][] = $nestedValue;
                    }
                }
            }
        }
        $barangays = array_merge($values['barangay'] ?? [], $values['village'] ?? [], $values['suburb'] ?? [], $values['district'] ?? []);
        $cities = array_merge($values['city'] ?? [], $values['municipality'] ?? [], $values['town'] ?? []);
        if (count($barangays) !== 1 || count($cities) !== 1 || $this->normalize($barangays[0]) !== $this->normalize($barangayName) || $this->normalize($cities[0]) !== $this->normalize($city)) {
            return false;
        }
        $provinces = array_merge($values['province'] ?? [], $values['state'] ?? []);
        if ($provinces === []) {
            return true;
        }

        return count(array_unique(array_map(fn (string $value): string => $this->normalize($value), $provinces))) === 1 && $this->normalize($provinces[0]) === 'davao del norte';
    }

    private function isWithinTagumBounds(float $latitude, float $longitude): bool
    {
        $bounds = config('delivery.tagum_city_bounds', []);

        return $latitude >= (float) ($bounds['min_latitude'] ?? -90) && $latitude <= (float) ($bounds['max_latitude'] ?? 90) && $longitude >= (float) ($bounds['min_longitude'] ?? -180) && $longitude <= (float) ($bounds['max_longitude'] ?? 180);
    }

    private function isVerifiedRepresentativeCoordinate(mixed $coordinates, string $barangayCode): bool
    {
        if (! $this->isCoordinatePair($coordinates)
            || ! $this->isWithinTagumBounds((float) $coordinates['latitude'], (float) $coordinates['longitude'])) {
            return false;
        }

        return ! $this->isValidBarangayCode($barangayCode)
            || $this->boundaries->contains($barangayCode, (float) $coordinates['latitude'], (float) $coordinates['longitude']);
    }

    private function isValidBarangayCode(mixed $code): bool
    {
        return is_string($code) || is_int($code)
            ? preg_match('/^\d{10}$/', (string) $code) === 1
            : false;
    }

    private function normalize(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/i', ' ', strtolower($value)));
    }

    private function isCoordinatePair(mixed $coordinates): bool
    {
        return is_array($coordinates)
            && is_numeric($coordinates['latitude'] ?? null)
            && is_numeric($coordinates['longitude'] ?? null)
            && is_finite((float) $coordinates['latitude'])
            && is_finite((float) $coordinates['longitude'])
            && (float) $coordinates['latitude'] >= -90
            && (float) $coordinates['latitude'] <= 90
            && (float) $coordinates['longitude'] >= -180
            && (float) $coordinates['longitude'] <= 180;
    }
}
