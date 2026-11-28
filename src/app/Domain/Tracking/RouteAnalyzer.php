<?php

namespace App\Domain\Tracking;

use App\Models\Employee;
use App\Models\EmployeeLocation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * 2.15 · Recorrido del técnico a partir de sus ubicaciones (periódicas y de cada paso de orden).
 * Una parada es una serie de puntos seguidos dentro de un radio, que dura al menos el mínimo de minutos elegido.
 * Todo se calcula aquí; la vista, el KML (visita guiada) y el video usan el mismo resultado.
 */
class RouteAnalyzer
{
    public const MAX_DAYS = 7;

    /**
     * @return array{points: list<array>, stops: list<array>, distance_km: float, moving_minutes: int, stopped_minutes: int, first: ?string, last: ?string}
     */
    public function analyze(Employee $employee, Carbon $from, Carbon $to, int $minStopMinutes = 10, int $radiusM = 80): array
    {
        $rows = EmployeeLocation::with('order')->where('employee_id', $employee->id)
            ->whereBetween('recorded_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->where(fn ($q) => $q->whereNull('accuracy')->orWhere('accuracy', '<=', 300))   // descarta lecturas muy imprecisas
            ->orderBy('recorded_at')->orderBy('id')->get();

        $points = $rows->map(fn (EmployeeLocation $l) => [
            'lat' => round($l->latitude, 6), 'lng' => round($l->longitude, 6), 't' => $l->recorded_at->toIso8601String(),
            'ts' => $l->recorded_at->getTimestamp(), 'acc' => $l->accuracy, 'src' => $l->source,
            'step' => $l->step, 'order' => $l->order?->code, 'order_id' => $l->work_order_id,
        ])->values()->all();

        $stops = $this->stops($points, $minStopMinutes, $radiusM);
        $distance = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $distance += self::meters($points[$i - 1], $points[$i]);
        }
        $stopped = array_sum(array_column($stops, 'minutes'));
        $span = $points ? (int) round((end($points)['ts'] - $points[0]['ts']) / 60) : 0;

        return ['points' => $points, 'stops' => $stops, 'distance_km' => round($distance / 1000, 1),
            'stopped_minutes' => $stopped, 'moving_minutes' => max(0, $span - $stopped),
            'first' => $points[0]['t'] ?? null, 'last' => $points ? end($points)['t'] : null];
    }

    /** @param  list<array>  $points */
    private function stops(array $points, int $minMinutes, int $radius): array
    {
        $stops = [];
        $cluster = [];
        $close = function () use (&$cluster, &$stops, $minMinutes) {
            if (count($cluster) >= 2) {
                $minutes = (int) round((end($cluster)['ts'] - $cluster[0]['ts']) / 60);
                if ($minutes >= $minMinutes) {
                    $orders = collect($cluster)->pluck('order')->filter()->unique()->values()->all();
                    $stops[] = [
                        'n' => count($stops) + 1,
                        'lat' => round(array_sum(array_column($cluster, 'lat')) / count($cluster), 6),
                        'lng' => round(array_sum(array_column($cluster, 'lng')) / count($cluster), 6),
                        'from' => $cluster[0]['t'], 'to' => end($cluster)['t'], 'minutes' => $minutes, 'points' => count($cluster),
                        'orders' => $orders,
                    ];
                }
            }
            $cluster = [];
        };
        foreach ($points as $p) {
            if ($cluster) {
                $center = ['lat' => array_sum(array_column($cluster, 'lat')) / count($cluster), 'lng' => array_sum(array_column($cluster, 'lng')) / count($cluster)];
                $tolerance = max($radius, min(150, (int) ($p['acc'] ?? 0)));
                $sameDay = substr($p['t'], 0, 10) === substr(end($cluster)['t'], 0, 10);
                if (! $sameDay || self::meters($center, $p) > $tolerance) {
                    $close();
                }
            }
            $cluster[] = $p;
        }
        $close();

        return $stops;
    }

    public static function meters(array $a, array $b): float
    {
        $r = 6371000;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($h)));
    }

    public static function duration(int $minutes): string
    {
        return $minutes >= 60 ? intdiv($minutes, 60).' h '.($minutes % 60).' min' : $minutes.' min';
    }

    /**
     * Un solo archivo KML: ruta con hora (control de tiempo de Google Earth), paradas con su tiempo y
     * la visita guiada (gx:Tour) que vuela parada por parada.
     */
    public function kml(Employee $employee, string $title, array $route): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $tz = config('app.timezone');
        $hm = fn (string $iso) => Carbon::parse($iso)->setTimezone($tz)->format('d/m h:i A');
        $out = ['<?xml version="1.0" encoding="UTF-8"?>',
            '<kml xmlns="http://www.opengis.net/kml/2.2" xmlns:gx="http://www.google.com/kml/ext/2.2">',
            '<Document><name>'.$e($title).'</name>',
            '<description>'.$e("Recorrido de {$employee->fullName()} · {$route['distance_km']} km · en paradas ".self::duration($route['stopped_minutes']).'. Abra «Visita guiada» y pulse reproducir.').'</description>',
            '<Style id="ruta"><LineStyle><color>ff1f6fe5</color><width>4</width></LineStyle></Style>',
            '<Style id="parada"><IconStyle><color>ff2b39c0</color><scale>1.1</scale><Icon><href>http://maps.google.com/mapfiles/kml/paddle/red-circle.png</href></Icon></IconStyle></Style>',
            '<Style id="inicio"><IconStyle><Icon><href>http://maps.google.com/mapfiles/kml/paddle/go.png</href></Icon></IconStyle></Style>',
            '<Style id="fin"><IconStyle><Icon><href>http://maps.google.com/mapfiles/kml/paddle/stop.png</href></Icon></IconStyle></Style>'];
        $pts = $route['points'];
        if ($pts) {
            $out[] = '<Placemark><name>Ruta</name><styleUrl>#ruta</styleUrl><gx:Track><altitudeMode>clampToGround</altitudeMode>';
            foreach ($pts as $p) {
                $out[] = '<when>'.$e($p['t']).'</when>';
            }
            foreach ($pts as $p) {
                $out[] = '<gx:coord>'.$p['lng'].' '.$p['lat'].' 0</gx:coord>';
            }
            $out[] = '</gx:Track></Placemark>';
            $first = $pts[0];
            $last = end($pts);
            $out[] = '<Placemark><name>Inicio '.$e($hm($first['t'])).'</name><styleUrl>#inicio</styleUrl><Point><coordinates>'.$first['lng'].','.$first['lat'].',0</coordinates></Point></Placemark>';
            $out[] = '<Placemark><name>Fin '.$e($hm($last['t'])).'</name><styleUrl>#fin</styleUrl><Point><coordinates>'.$last['lng'].','.$last['lat'].',0</coordinates></Point></Placemark>';
        }
        $out[] = '<Folder><name>Paradas ('.count($route['stops']).')</name>';
        foreach ($route['stops'] as $s) {
            $desc = 'Llegó '.$hm($s['from']).' · salió '.$hm($s['to']).' · '.self::duration($s['minutes']).($s['orders'] ? ' · Órdenes: '.implode(', ', $s['orders']) : '');
            $out[] = '<Placemark id="p'.$s['n'].'"><name>'.$s['n'].'. '.$e(self::duration($s['minutes'])).'</name><description>'.$e($desc).'</description>'
                .'<TimeSpan><begin>'.$e($s['from']).'</begin><end>'.$e($s['to']).'</end></TimeSpan>'
                .'<styleUrl>#parada</styleUrl><Point><coordinates>'.$s['lng'].','.$s['lat'].',0</coordinates></Point></Placemark>';
        }
        $out[] = '</Folder>';
        if ($pts) {
            $lats = array_column($pts, 'lat');
            $lngs = array_column($pts, 'lng');
            $span = max(self::meters(['lat' => min($lats), 'lng' => min($lngs)], ['lat' => max($lats), 'lng' => max($lngs)]), 500);
            $look = fn ($lat, $lng, $range, $tilt) => '<LookAt><longitude>'.$lng.'</longitude><latitude>'.$lat.'</latitude><altitude>0</altitude>'
                .'<heading>0</heading><tilt>'.$tilt.'</tilt><range>'.round($range).'</range><altitudeMode>relativeToGround</altitudeMode></LookAt>';
            $out[] = '<gx:Tour><name>Visita guiada</name><gx:Playlist>';
            $out[] = '<gx:FlyTo><gx:duration>3</gx:duration>'.$look((min($lats) + max($lats)) / 2, (min($lngs) + max($lngs)) / 2, $span * 1.8, 0).'</gx:FlyTo><gx:Wait><gx:duration>2</gx:duration></gx:Wait>';
            foreach ($route['stops'] as $s) {
                $out[] = '<gx:FlyTo><gx:duration>4</gx:duration><gx:flyToMode>smooth</gx:flyToMode>'.$look($s['lat'], $s['lng'], 450, 50).'</gx:FlyTo>';
                $out[] = '<gx:AnimatedUpdate><gx:duration>0</gx:duration><Update><targetHref/><Change><Placemark targetId="p'.$s['n'].'"><gx:balloonVisibility>1</gx:balloonVisibility></Placemark></Change></Update></gx:AnimatedUpdate>';
                $out[] = '<gx:Wait><gx:duration>3</gx:duration></gx:Wait>';
                $out[] = '<gx:AnimatedUpdate><gx:duration>0</gx:duration><Update><targetHref/><Change><Placemark targetId="p'.$s['n'].'"><gx:balloonVisibility>0</gx:balloonVisibility></Placemark></Change></Update></gx:AnimatedUpdate>';
            }
            $out[] = '</gx:Playlist></gx:Tour>';
        }
        $out[] = '</Document></kml>';

        return implode("\n", $out)."\n";
    }
}
