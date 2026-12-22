<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\CustomerAddress;
use App\Services\BarangayBoundaryValidator;
use App\Services\CustomerOriginResolver;
use App\Services\Routing\RoutingProvider;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use RuntimeException;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class CustomerOriginResolverTest extends TestCase
{
    public function test_exact_address_coordinates_have_priority_over_static_barangay_coordinates(): void
    {
        $routing = new RecordingRoutingProvider;
        $address = $this->address('1102319022', 'Visayan Village', 7.440001, 125.810002);

        $origin = (new CustomerOriginResolver($routing, new BarangayBoundaryValidator))->resolve($address);

        $this->assertSame('exact_address', $origin['basis']);
        $this->assertFalse($origin['is_approximate']);
        $this->assertSame(7.440001, $origin['latitude']);
        $this->assertSame(0, $routing->geocodeCalls);
    }

    public function test_verified_static_barangay_coordinates_are_used_without_geocoding(): void
    {
        $routing = new RecordingRoutingProvider;
        $address = $this->address('1102319022', 'Visayan Village');

        $origin = (new CustomerOriginResolver($routing, new BarangayBoundaryValidator))->resolve($address);

        $this->assertSame('barangay_representative', $origin['basis']);
        $this->assertTrue($origin['is_approximate']);
        $this->assertSame(7.435, $origin['latitude']);
        $this->assertSame(125.8001, $origin['longitude']);
        $this->assertSame(0, $routing->geocodeCalls);
    }

    public function test_geocoder_fallback_requires_matching_barangay_and_city_and_caches_success(): void
    {
        Cache::flush();
        $routing = new RecordingRoutingProvider([
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Mabini, Davao City', 'components' => ['barangay' => 'Mabini', 'city' => 'Davao City']],
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Sample Barangay, Tagum City, Davao del Norte', 'components' => ['barangay' => 'Sample Barangay', 'city' => 'Tagum City', 'province' => 'Davao del Norte']],
        ]);
        $address = $this->address('test-code', 'Sample Barangay');

        $resolver = new CustomerOriginResolver($routing, new BarangayBoundaryValidator);
        $first = $resolver->resolve($address);
        $second = $resolver->resolve($address);

        $this->assertSame('barangay_representative', $first['basis']);
        $this->assertTrue($first['is_approximate']);
        $this->assertSame(7.431234, $second['latitude']);
        $this->assertSame(1, $routing->geocodeCalls);
    }

    public function test_formatted_text_cannot_override_conflicting_structured_components(): void
    {
        $routing = new RecordingRoutingProvider([
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Sample Barangay, Tagum City', 'components' => ['barangay' => 'Another Barangay', 'city' => 'Tagum City']],
        ]);

        $this->assertNull((new CustomerOriginResolver($routing, new BarangayBoundaryValidator))->resolve($this->address('false-match', 'Sample Barangay')));
    }

    public function test_wrong_city_and_ambiguous_verified_results_are_rejected(): void
    {
        $wrongCity = new RecordingRoutingProvider([
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Sample Barangay, Davao City', 'components' => ['barangay' => 'Sample Barangay', 'city' => 'Davao City']],
        ]);
        $this->assertNull((new CustomerOriginResolver($wrongCity, new BarangayBoundaryValidator))->resolve($this->address('wrong-city', 'Sample Barangay')));

        $ambiguous = new RecordingRoutingProvider([
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Sample Barangay, Tagum City', 'components' => ['barangay' => 'Sample Barangay', 'city' => 'Tagum City']],
            ['lat' => 7.432234, 'lon' => 125.813345, 'formatted' => 'Sample Barangay, Tagum City', 'components' => ['barangay' => 'Sample Barangay', 'city' => 'Tagum City']],
        ]);
        $this->assertNull((new CustomerOriginResolver($ambiguous, new BarangayBoundaryValidator))->resolve($this->address('ambiguous', 'Sample Barangay')));
    }

    public function test_cached_geocoder_coordinates_are_revalidated_against_the_current_boundary(): void
    {
        Cache::flush();
        $key = 'delivery:barangay-origin:'.sha1(strtolower(
            config('delivery.tagum_barangay_boundary_metadata.snapshot').'|1102319022|Sample Barangay|Tagum City'
        ));
        Cache::put($key, ['latitude' => 7.42, 'longitude' => 125.84], now()->addDays(30));

        $address = $this->address('1102319022', 'Sample Barangay');
        $origin = (new CustomerOriginResolver(new RecordingRoutingProvider, new BarangayBoundaryValidator))->resolve($address);

        $this->assertSame('barangay_representative', $origin['basis']);
        $this->assertTrue($origin['is_approximate']);
        $this->assertSame(7.435, $origin['latitude']);
        $this->assertSame(125.8001, $origin['longitude']);
    }

    public function test_verified_boundary_accepts_a_pin_inside_visayan_village_and_rejects_one_outside(): void
    {
        $validator = new BarangayBoundaryValidator;

        $this->assertTrue($validator->contains('1102319022', 7.435, 125.8001));
        $this->assertFalse($validator->contains('1102319022', 7.42, 125.84));
        $this->assertTrue($validator->contains('1102319022', 7.442511665, 125.8158257));
    }

    public function test_legacy_exact_coordinates_outside_the_selected_barangay_are_rejected(): void
    {
        $address = $this->address('1102319022', 'Visayan Village', 7.42, 125.84);

        $this->assertNull((new CustomerOriginResolver(new RecordingRoutingProvider, new BarangayBoundaryValidator))->resolve($address));
    }

    public function test_legacy_exact_coordinates_without_a_valid_barangay_identifier_are_rejected(): void
    {
        $address = $this->address('', 'Visayan Village', 7.44, 125.81);

        $this->assertNull((new CustomerOriginResolver(new RecordingRoutingProvider, new BarangayBoundaryValidator))->resolve($address));
    }

    public function test_malformed_and_invalid_boundary_data_fail_closed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mjs-boundary-');
        $originalPath = config('delivery.tagum_barangay_boundary_file');
        try {
            file_put_contents($path, '{malformed');
            Config::set('delivery.tagum_barangay_boundary_file', $path);
            $this->assertFalse((new BarangayBoundaryValidator)->contains('1102319022', 7.44, 125.81));

            file_put_contents($path, json_encode([
                'type' => 'FeatureCollection',
                'features' => [[
                    'properties' => ['adm4_psgc' => 1102319022],
                    'geometry' => ['type' => 'Polygon', 'coordinates' => [[[125.8, 7.4], [125.81, 7.4], [125.8, 7.41]]]],
                ]],
            ], JSON_THROW_ON_ERROR));
            $this->assertFalse((new BarangayBoundaryValidator)->contains('1102319022', 7.405, 125.805));
        } finally {
            Config::set('delivery.tagum_barangay_boundary_file', $originalPath);
            @unlink($path);
        }
    }

    public function test_missing_static_coordinates_and_unmatched_geocoder_results_require_a_map_pin(): void
    {
        $routing = new RecordingRoutingProvider([
            ['lat' => 7.431234, 'lon' => 125.812345, 'formatted' => 'Another Barangay, Tagum City'],
        ]);
        $address = $this->address('test-code-2', 'Unresolved Barangay');

        $this->assertNull((new CustomerOriginResolver($routing, new BarangayBoundaryValidator))->resolve($address));
    }

    private function address(string $code, string $name, ?float $latitude = null, ?float $longitude = null): CustomerAddress
    {
        $barangay = new Barangay([
            'name' => $name,
            'is_active' => true,
        ]);
        $barangay->code = $code;
        $barangay->city = 'Tagum City';

        $address = new CustomerAddress([
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]);
        $address->setRelation('barangay', $barangay);

        return $address;
    }
}

final class RecordingRoutingProvider implements RoutingProvider
{
    public int $geocodeCalls = 0;

    /** @param array<int, array{lat:float,lon:float,formatted:string}> $results */
    public function __construct(private readonly array $results = []) {}

    public function geocode(string $text): ?array
    {
        $this->geocodeCalls++;

        return $this->results;
    }

    public function motorcycleDistances(
        float $originLongitude,
        float $originLatitude,
        array $destinations,
    ): array {
        throw new RuntimeException('Not used by origin resolver tests.');
    }
}
