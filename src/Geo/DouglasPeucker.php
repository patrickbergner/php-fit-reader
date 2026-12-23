<?php

declare(strict_types=1);

namespace Emontis\FitReader\Geo;

/**
 * Ramer–Douglas–Peucker polyline simplification with the distance to a
 * segment measured in **degrees of arc**, not meters. Adequate for
 * thumbnail-map rendering, and avoids the haversine cost per inner
 * iteration. Iterative (stack-based) so input length is bounded only
 * by available memory, not the call stack.
 */
final class DouglasPeucker
{
    /**
     * @param list<array{0: float, 1: float}> $points  lat,lng pairs
     * @return list<array{0: float, 1: float}>
     */
    public static function simplify(array $points, float $toleranceDegrees): array
    {
        $n = count($points);
        if ($n < 3 || $toleranceDegrees <= 0.0) {
            return $points;
        }

        $keep = array_fill(0, $n, false);
        $keep[0] = true;
        $keep[$n - 1] = true;

        $tol2 = $toleranceDegrees * $toleranceDegrees;
        // Parallel int stacks (rather than a stack of [lo, hi] tuples) so the
        // element type stays cleanly `int` under static analysis.
        $loStack = [0];
        $hiStack = [$n - 1];
        while ($loStack !== [] && $hiStack !== []) {
            $lo = array_pop($loStack);
            $hi = array_pop($hiStack);
            if ($hi - $lo < 2) {
                continue;
            }
            [$lat1, $lng1] = $points[$lo];
            [$lat2, $lng2] = $points[$hi];
            $dLat = $lat2 - $lat1;
            $dLng = $lng2 - $lng1;
            $segLen2 = $dLat * $dLat + $dLng * $dLng;

            $maxD2 = 0.0;
            $maxI  = -1;
            for ($i = $lo + 1; $i < $hi; $i++) {
                [$lat, $lng] = $points[$i];
                if ($segLen2 == 0.0) {
                    $pLat = $lat - $lat1;
                    $pLng = $lng - $lng1;
                    $d2 = $pLat * $pLat + $pLng * $pLng;
                } else {
                    // Distance to the segment, not to the infinite line through
                    // it: the turnaround of an out-and-back lies on that line,
                    // far beyond the segment's end.
                    $t    = (($lat - $lat1) * $dLat + ($lng - $lng1) * $dLng) / $segLen2;
                    $t    = max(0.0, min(1.0, $t));
                    $pLat = $lat - $lat1 - $t * $dLat;
                    $pLng = $lng - $lng1 - $t * $dLng;
                    $d2   = $pLat * $pLat + $pLng * $pLng;
                }
                if ($d2 > $maxD2) {
                    $maxD2 = $d2;
                    $maxI  = $i;
                }
            }
            if ($maxI !== -1 && $maxD2 > $tol2) {
                $keep[$maxI] = true;
                $loStack[] = $lo;
                $hiStack[] = $maxI;
                $loStack[] = $maxI;
                $hiStack[] = $hi;
            }
        }

        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if ($keep[$i]) {
                $out[] = $points[$i];
            }
        }
        return $out;
    }
}
