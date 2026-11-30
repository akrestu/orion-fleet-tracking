<?php

namespace App\Support;

class GeoHelper
{
    /**
     * Ray-casting point-in-polygon algorithm.
     * Returns true if ($lat, $lng) is inside the given polygon.
     *
     * @param  array<int, array{lat: float|int, lng: float|int}>  $polygon
     */
    public static function pointInPolygon(float $lat, float $lng, array $polygon): bool
    {
        $n = count($polygon);

        if ($n < 3) {
            return false;
        }

        $inside = false;
        $j = $n - 1;

        for ($i = 0; $i < $n; $i++) {
            $xi = (float) $polygon[$i]['lng'];
            $yi = (float) $polygon[$i]['lat'];
            $xj = (float) $polygon[$j]['lng'];
            $yj = (float) $polygon[$j]['lat'];

            if ((($yi > $lat) !== ($yj > $lat)) &&
                ($lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi)) {
                $inside = ! $inside;
            }

            $j = $i;
        }

        return $inside;
    }

    /**
     * Project a WGS84 lat/lng to UTM (Transverse Mercator, WGS84 ellipsoid).
     * Defaults to zone 48 South (EPSG:32748), the site grid.
     *
     * @return array{easting: float, northing: float}
     */
    public static function toUtm(float $lat, float $lng, int $zone = 48, bool $south = true): array
    {
        $a = 6378137.0;
        $f = 1 / 298.257223563;
        $k0 = 0.9996;
        $e2 = $f * (2 - $f);
        $ep2 = $e2 / (1 - $e2);

        $phi = deg2rad($lat);
        $lambda0 = deg2rad(($zone - 1) * 6 - 180 + 3);

        $n = $a / sqrt(1 - $e2 * sin($phi) ** 2);
        $t = tan($phi) ** 2;
        $c = $ep2 * cos($phi) ** 2;
        $aa = cos($phi) * (deg2rad($lng) - $lambda0);

        $m = $a * (
            (1 - $e2 / 4 - 3 * $e2 ** 2 / 64 - 5 * $e2 ** 3 / 256) * $phi
            - (3 * $e2 / 8 + 3 * $e2 ** 2 / 32 + 45 * $e2 ** 3 / 1024) * sin(2 * $phi)
            + (15 * $e2 ** 2 / 256 + 45 * $e2 ** 3 / 1024) * sin(4 * $phi)
            - (35 * $e2 ** 3 / 3072) * sin(6 * $phi)
        );

        $easting = $k0 * $n * (
            $aa + (1 - $t + $c) * $aa ** 3 / 6
            + (5 - 18 * $t + $t ** 2 + 72 * $c - 58 * $ep2) * $aa ** 5 / 120
        ) + 500000.0;

        $northing = $k0 * (
            $m + $n * tan($phi) * (
                $aa ** 2 / 2
                + (5 - $t + 9 * $c + 4 * $c ** 2) * $aa ** 4 / 24
                + (61 - 58 * $t + $t ** 2 + 600 * $c - 330 * $ep2) * $aa ** 6 / 720
            )
        );

        if ($south) {
            $northing += 10000000.0;
        }

        return ['easting' => round($easting, 2), 'northing' => round($northing, 2)];
    }

    /**
     * Haversine formula — distance in km between two lat/lng points.
     */
    public static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
