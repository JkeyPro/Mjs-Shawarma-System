<?php

namespace App\Services;

use Throwable;

class BarangayBoundaryValidator
{
    /** @var array<string, array{type:string,coordinates:array}>|null */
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

            return $this->geometryCoversPoint($geometry, $longitude, $latitude);
        } catch (Throwable) {
            return false;
        }
    }

    private function geometryFor(string $barangayCode): ?array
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
                $this->geometries[$code] = $geometry;
            }
        }

        return $this->geometries[$barangayCode] ?? null;
    }

    /** @param array{type:string,coordinates:array} $geometry */
    private function geometryCoversPoint(array $geometry, float $longitude, float $latitude): bool
    {
        $polygons = $geometry['type'] === 'Polygon'
            ? [$geometry['coordinates']]
            : $geometry['coordinates'];

        foreach ($polygons as $polygon) {
            $shell = $this->ringContainsPoint($polygon[0], $longitude, $latitude);
            if ($shell === 0) {
                continue;
            }
            if ($shell === -1) {
                return true;
            }

            $insideHole = false;
            foreach (array_slice($polygon, 1) as $hole) {
                $holeState = $this->ringContainsPoint($hole, $longitude, $latitude);
                if ($holeState === -1) {
                    return true;
                }
                if ($holeState === 1) {
                    $insideHole = true;
                    break;
                }
            }
            if (! $insideHole) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return 1 when inside, 0 when outside, and -1 when on the ring boundary.
     *
     * @param  array<int, array{0:int|float,1:int|float}>  $ring
     */
    private function ringContainsPoint(array $ring, float $longitude, float $latitude): int
    {
        $inside = false;
        $count = count($ring);
        for ($index = 0, $previous = $count - 1; $index < $count; $previous = $index++) {
            $x1 = (float) $ring[$previous][0];
            $y1 = (float) $ring[$previous][1];
            $x2 = (float) $ring[$index][0];
            $y2 = (float) $ring[$index][1];

            if ($this->pointOnSegment($longitude, $latitude, $x1, $y1, $x2, $y2)) {
                return -1;
            }

            if (($y1 > $latitude) !== ($y2 > $latitude)) {
                $crossingLongitude = $x1 + (($latitude - $y1) * ($x2 - $x1) / ($y2 - $y1));
                if ($longitude < $crossingLongitude) {
                    $inside = ! $inside;
                }
            }
        }

        return $inside ? 1 : 0;
    }

    private function pointOnSegment(
        float $x,
        float $y,
        float $x1,
        float $y1,
        float $x2,
        float $y2,
    ): bool {
        $crossProduct = (($y - $y1) * ($x2 - $x1)) - (($x - $x1) * ($y2 - $y1));
        if (abs($crossProduct) > 1.0e-10) {
            return false;
        }

        return $x >= min($x1, $x2) - 1.0e-10
            && $x <= max($x1, $x2) + 1.0e-10
            && $y >= min($y1, $y2) - 1.0e-10
            && $y <= max($y1, $y2) + 1.0e-10;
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
