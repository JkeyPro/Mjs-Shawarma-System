<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class BarangayBoundaryValidator
{
    /** @var array<string, string>|null */
    private ?array $geometries = null;

    public function contains(string $barangayCode, float $latitude, float $longitude): bool
    {
        try {
            if (! preg_match('/^\d{10}$/', $barangayCode)
                || ! is_finite($latitude)
                || ! is_finite($longitude)
                || $latitude < -90
                || $latitude > 90
                || $longitude < -180
                || $longitude > 180) {
                return false;
            }

            $geometry = $this->geometryFor($barangayCode);
            if ($geometry === null) {
                return false;
            }

            $result = DB::selectOne(
                <<<'SQL'
                    WITH boundary AS (
                        SELECT ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) AS geometry
                    )
                    SELECT ST_IsValid(geometry) AS valid,
                           ST_Covers(
                               geometry,
                               ST_SetSRID(ST_Point(?, ?), 4326)
                           ) AS covered
                    FROM boundary
                SQL,
                [$geometry, $longitude, $latitude],
            );

            return (bool) ($result->valid ?? false) && (bool) ($result->covered ?? false);
        } catch (Throwable) {
            return false;
        }
    }

    private function geometryFor(string $barangayCode): ?string
    {
        if ($this->geometries === null) {
            $this->geometries = [];
            $path = (string) config('delivery.tagum_barangay_boundary_file');
            if (! is_file($path)) {
                return null;
            }

            $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            if (($payload['type'] ?? null) !== 'FeatureCollection' || ! is_array($payload['features'] ?? null)) {
                return null;
            }

            foreach ($payload['features'] as $feature) {
                $code = (string) ($feature['properties']['adm4_psgc'] ?? '');
                $geometry = $feature['geometry'] ?? null;
                if ($code === '' || ! is_array($geometry) || ! $this->isSupportedGeometry($geometry)) {
                    continue;
                }
                if (array_key_exists($code, $this->geometries)) {
                    $this->geometries = [];

                    return null;
                }
                $this->geometries[$code] = json_encode($geometry, JSON_THROW_ON_ERROR);
            }
        }

        return $this->geometries[$barangayCode] ?? null;
    }

    private function isSupportedGeometry(array $geometry): bool
    {
        $type = $geometry['type'] ?? null;
        $coordinates = $geometry['coordinates'] ?? null;
        if (! in_array($type, ['Polygon', 'MultiPolygon'], true) || ! is_array($coordinates)) {
            return false;
        }

        $polygons = $type === 'Polygon' ? [$coordinates] : $coordinates;
        foreach ($polygons as $polygon) {
            if (! is_array($polygon)) {
                return false;
            }
            foreach ($polygon as $ring) {
                if (! is_array($ring) || count($ring) < 4 || $ring[0] !== $ring[count($ring) - 1]) {
                    return false;
                }
                foreach ($ring as $point) {
                    if (! is_array($point) || count($point) !== 2
                        || ! is_numeric($point[0]) || ! is_numeric($point[1])
                        || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1])
                        || (float) $point[0] < -180 || (float) $point[0] > 180
                        || (float) $point[1] < -90 || (float) $point[1] > 90) {
                        return false;
                    }
                }
            }
        }

        return true;
    }
}
