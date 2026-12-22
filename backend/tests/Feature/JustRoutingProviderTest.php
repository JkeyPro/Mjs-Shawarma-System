<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Routing\JustRoutingProvider;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/../Support/require_pgsql_test_database.php';

final class JustRoutingProviderTest extends TestCase
{
    public function test_matrix_request_uses_documented_rest_contract_and_excludes_unreachable_destinations(): void
    {
        config([
            'justrouting.base_url' => 'https://api.justrouting.tech',
            'justrouting.api_key' => 'test-only-key',
        ]);
        Http::fake([
            'api.justrouting.tech/table/*' => Http::response([
                'code' => 'Ok',
                'durations' => [[null, 300.0]],
                'distances' => [[null, 2500.0]],
                'sources' => [['location' => [121.0, 14.0]]],
                'destinations' => [
                    ['location' => [121.1, 14.1]],
                    ['location' => [121.2, 14.2]],
                ],
            ]),
        ]);

        $results = app(JustRoutingProvider::class)->motorcycleDistances(
            121.0,
            14.0,
            [
                [
                    'inventory_account_id' => 10,
                    'location_id' => 2,
                    'mobile_cart_id' => null,
                    'longitude' => 121.1,
                    'latitude' => 14.1,
                ],
                [
                    'inventory_account_id' => 20,
                    'location_id' => 3,
                    'mobile_cart_id' => null,
                    'longitude' => 121.2,
                    'latitude' => 14.2,
                ],
            ],
        );

        $this->assertCount(1, $results);
        $this->assertSame(20, $results[0]->inventoryAccountId);
        $this->assertSame(2500.0, $results[0]->distanceMeters);
        Http::assertSent(function (ClientRequest $request): bool {
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && parse_url($request->url(), PHP_URL_PATH)
                    === '/table/v1/motorcycle/121.000000,14.000000;121.100000,14.100000;121.200000,14.200000'
                && $request->hasHeader('Authorization', 'Bearer test-only-key')
                && ($query['sources'] ?? null) === '0'
                && ($query['destinations'] ?? null) === '1;2'
                && ($query['annotations'] ?? null) === 'duration,distance'
                && ! array_key_exists('fallback_speed', $query);
        });
    }

    public function test_geocoding_request_uses_documented_parameters_and_coordinate_response_fields(): void
    {
        config([
            'justrouting.base_url' => 'https://api.justrouting.tech',
            'justrouting.api_key' => 'test-only-key',
        ]);
        Http::fake([
            'api.justrouting.tech/geocode/v1/search*' => Http::response([
                'results' => [
                    [
                        'lon' => 121.234567,
                        'lat' => 14.345678,
                        'formatted' => 'Confirmed Street, Quezon City',
                        'place_id' => 'test-place-id',
                    ],
                    ['lon' => null, 'lat' => 14.0],
                ],
            ]),
        ]);

        $results = app(JustRoutingProvider::class)->geocode('Confirmed Street, Quezon City');

        $this->assertSame([[
            'lon' => 121.234567,
            'lat' => 14.345678,
            'formatted' => 'Confirmed Street, Quezon City',
            'place_id' => 'test-place-id',
            'components' => [],
        ]], $results);
        Http::assertSent(function (ClientRequest $request): bool {
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && parse_url($request->url(), PHP_URL_PATH) === '/geocode/v1/search'
                && $request->hasHeader('Authorization', 'Bearer test-only-key')
                && ($query['text'] ?? null) === 'Confirmed Street, Quezon City'
                && ($query['limit'] ?? null) === '5'
                && ($query['format'] ?? null) === 'json';
        });
    }
}
