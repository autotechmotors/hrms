<?php

namespace App\Support;

class DashboardCharts
{
    /**
     * Build smooth cubic Bezier SVG line + closed area path from normalized (x, y) coordinates.
     *
     * @param  list<array{x: float, y: float}>  $points
     * @return array{line: string, area: string}
     */
    public static function smoothSeries(array $points, float $baseline = 175.0): array
    {
        $count = count($points);
        if ($count === 0) {
            return ['line' => '', 'area' => ''];
        }

        if ($count === 1) {
            $p = $points[0];
            $x1 = round(max(12.0, $p['x'] - 24), 2);
            $x2 = round($p['x'] + 24, 2);
            $y = round($p['y'], 2);

            return [
                'line' => "M {$x1} {$y} L {$x2} {$y}",
                'area' => "M {$x1} {$baseline} L {$x1} {$y} L {$x2} {$y} L {$x2} {$baseline} Z",
            ];
        }

        $line = 'M '.round($points[0]['x'], 2).' '.round($points[0]['y'], 2);
        for ($i = 0; $i < $count - 1; $i++) {
            $p0 = $points[$i];
            $p1 = $points[$i + 1];
            $midX = round(($p0['x'] + $p1['x']) / 2, 2);
            $y0 = round($p0['y'], 2);
            $x1 = round($p1['x'], 2);
            $y1 = round($p1['y'], 2);
            $line .= " C {$midX} {$y0}, {$midX} {$y1}, {$x1} {$y1}";
        }

        $firstX = round($points[0]['x'], 2);
        $lastX = round($points[$count - 1]['x'], 2);
        $area = $line." L {$lastX} {$baseline} L {$firstX} {$baseline} Z";

        return ['line' => $line, 'area' => $area];
    }

    /**
     * Build segmented SVG ring strokes using stroke-dasharray & stroke-dashoffset.
     *
     * @param  list<array{label: string, total: int, color: string, share: string}>  $slices
     * @return list<array{label: string, total: int, color: string, share: string, dash: string, offset: float}>
     */
    public static function radialSegments(array $slices, float $radius = 54.0, float $gap = 3.2): array
    {
        $total = max(1, (int) collect($slices)->sum('total'));
        $circumference = 2 * M_PI * $radius;
        $cursor = 0.0;
        $nonZeroCount = count(array_filter($slices, fn (array $s) => $s['total'] > 0));
        $effectiveGap = $nonZeroCount > 1 ? $gap : 0.0;

        $segments = [];
        foreach ($slices as $slice) {
            if ($slice['total'] <= 0) {
                continue;
            }
            $arcLen = ($slice['total'] / $total) * $circumference;
            $drawLen = max(2.0, $arcLen - $effectiveGap);
            $segments[] = $slice + [
                'dash' => round($drawLen, 2).' '.round($circumference, 2),
                'offset' => round(-$cursor, 2),
            ];
            $cursor += $arcLen;
        }

        return $segments;
    }
}
