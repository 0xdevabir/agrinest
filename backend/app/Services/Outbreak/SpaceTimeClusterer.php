<?php

namespace App\Services\Outbreak;

/**
 * Weighted space-time DBSCAN over points on the earth.
 *
 * Two points are neighbours when they are within `epsKm` (haversine) AND within `windowSeconds`
 * of each other. A point is a core point when the summed weight of its neighbourhood (itself
 * included) reaches `minWeight`. Clusters grow from core points as in classic DBSCAN.
 *
 * Neighbour search uses a lat/lng grid with cells at least `epsKm` wide, so each point is only
 * compared with points in its own and the 8 surrounding cells (the bounding-box prefilter).
 */
class SpaceTimeClusterer
{
    private const EARTH_KM = 6371.0088;

    /**
     * @param  list<array{lat: float, lng: float, weight: float, t: int}>  $points
     * @return list<list<int>> clusters as lists of point indices
     */
    public function cluster(array $points, float $epsKm, float $minWeight, int $windowSeconds): array
    {
        $n = count($points);
        if ($n === 0) {
            return [];
        }

        // Cells must be at least eps wide everywhere in the set: longitude degrees shrink towards the pole.
        $maxLat = max(array_map(fn ($p) => abs($p['lat']), $points));
        $cellLat = $epsKm / 110.574;
        $cellLng = $epsKm / max(1e-6, 111.320 * cos(deg2rad(min(89.0, $maxLat))));
        $grid = [];
        foreach ($points as $i => $p) {
            $grid[$this->cell($p, $cellLat, $cellLng)][] = $i;
        }

        $neighbours = function (int $i) use ($points, $grid, $cellLat, $cellLng, $epsKm, $windowSeconds): array {
            [$cy, $cx] = $this->cellXY($points[$i], $cellLat, $cellLng);
            $out = [];
            for ($dy = -1; $dy <= 1; $dy++) {
                for ($dx = -1; $dx <= 1; $dx++) {
                    foreach ($grid[($cy + $dy).':'.($cx + $dx)] ?? [] as $j) {
                        if (abs($points[$i]['t'] - $points[$j]['t']) <= $windowSeconds
                            && self::km($points[$i]['lat'], $points[$i]['lng'], $points[$j]['lat'], $points[$j]['lng']) <= $epsKm) {
                            $out[] = $j;
                        }
                    }
                }
            }

            return $out;
        };
        $weightOf = fn (array $idx) => array_sum(array_map(fn ($j) => $points[$j]['weight'], $idx));

        $label = array_fill(0, $n, null); // null = unvisited, -1 = noise, k = cluster
        $clusters = [];
        for ($i = 0; $i < $n; $i++) {
            if ($label[$i] !== null) {
                continue;
            }
            $seeds = $neighbours($i);
            if ($weightOf($seeds) < $minWeight) {
                $label[$i] = -1;

                continue;
            }
            $k = count($clusters);
            $label[$i] = $k;
            $members = [$i];
            $queue = array_values(array_filter($seeds, fn ($j) => $j !== $i));
            while ($queue) {
                $j = array_shift($queue);
                if ($label[$j] === -1) {
                    $label[$j] = $k; // border point: joins, but does not spread the cluster
                    $members[] = $j;

                    continue;
                }
                if ($label[$j] !== null) {
                    continue;
                }
                $label[$j] = $k;
                $members[] = $j;
                $more = $neighbours($j);
                if ($weightOf($more) >= $minWeight) {
                    foreach ($more as $m) {
                        if ($label[$m] === null || $label[$m] === -1) {
                            $queue[] = $m;
                        }
                    }
                }
            }
            $clusters[$k] = $members;
        }

        return array_values($clusters);
    }

    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_KM * asin(min(1.0, sqrt($a)));
    }

    /** A lat/lng box that contains every point within `km` of the centre (for SQL prefilters). */
    public static function box(float $lat, float $lng, float $km): array
    {
        $dLat = $km / 110.574;
        $dLng = $km / max(1e-6, 111.320 * cos(deg2rad(min(89.0, abs($lat) + $dLat))));

        return [$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng];
    }

    private function cellXY(array $p, float $cellLat, float $cellLng): array
    {
        return [(int) floor($p['lat'] / $cellLat), (int) floor($p['lng'] / $cellLng)];
    }

    private function cell(array $p, float $cellLat, float $cellLng): string
    {
        [$y, $x] = $this->cellXY($p, $cellLat, $cellLng);

        return "$y:$x";
    }
}
