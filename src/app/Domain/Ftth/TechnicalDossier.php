<?php

namespace App\Domain\Ftth;

use App\Domain\Tracking\RouteAnalyzer;
use App\Models\FtthElement;
use App\Models\FtthSetting;
use App\Support\Pdf\PdfDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * 2.16 · Expediente técnico de la red FTTH, ordenado según la «Información técnica» que pide la Dirección de
 * Autorizaciones del INDOTEL: zona de servicio (división territorial de la ONE), descripción técnica general,
 * tipo de servicio, cabecera y nodos principales con coordenadas, equipos de planta interna y externa (marca,
 * modelo, ficha), planta externa por niveles (alimentación, distribución, acceso) y diagrama unifilar.
 * Sale un ZIP: memoria en PDF, despliegue en KML, inventario y tramos en CSV, y una nota de lo que falta adjuntar.
 */
class TechnicalDossier
{
    public const FIELDS = [
        'request_type' => 'Tipo de solicitud', 'service' => 'Servicio que se presta', 'province' => 'Provincia', 'municipality' => 'Municipio(s)',
        'districts' => 'Distritos municipales, secciones y parajes', 'start_date' => 'Fecha de inicio de operaciones',
        'description' => 'Descripción técnica general del proyecto', 'inside_plant' => 'Equipos de planta interna (cabecera)',
        'engineer' => 'Responsable técnico', 'engineer_id' => 'Colegiatura / cédula del responsable', 'contact' => 'Contacto',
    ];

    private const LEVEL_COLORS = ['feeder' => [198, 40, 40], 'distribution' => [30, 136, 229], 'access' => [67, 160, 71], null => [120, 120, 120]];

    /** @return array{path: string, name: string, warnings: list<string>} */
    public function build(): array
    {
        $s = FtthSetting::current();
        $d = array_merge(self::defaults(), (array) $s->dossier);
        $all = FtthElement::with('parent')->where('status', '<>', 'retired')->orderBy('type')->orderBy('code')->get();
        $warnings = $this->warnings($all, $d);

        $dir = storage_path('app/private/ftth-dossier/'.Str::uuid());
        @mkdir($dir, 0770, true);
        $stamp = now()->format('Ymd');
        $files = [
            "1-memoria-tecnica-{$stamp}.pdf" => $this->pdf($all, $d, $warnings),
            "2-despliegue-red-{$stamp}.kml" => $this->kml($all, $d),
            "3-inventario-elementos-{$stamp}.csv" => $this->inventoryCsv($all),
            "4-tramos-de-fibra-{$stamp}.csv" => $this->spansCsv($all),
            'LEAME.txt' => $this->readme($warnings),
        ];
        $zipPath = $dir.'/expediente.zip';
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return ['path' => $zipPath, 'name' => 'expediente-tecnico-indotel-'.$stamp.'.zip', 'warnings' => $warnings];
    }

    public static function defaults(): array
    {
        return ['request_type' => 'Inscripción / modificación en el Registro Especial', 'service' => 'Acceso a Internet por fibra óptica (FTTH, tecnología GPON)',
            'province' => 'Santo Domingo', 'municipality' => 'Boca Chica', 'districts' => 'Andrés, Boca Chica y alrededores', 'start_date' => null,
            'description' => '', 'inside_plant' => '', 'engineer' => '', 'engineer_id' => '', 'contact' => ''];
    }

    /** Resumen de la planta externa por nivel (para la memoria y la pantalla). */
    public static function summary(Collection $all): array
    {
        $levels = [];
        foreach (array_merge(array_keys(FtthElement::LEVELS), ['']) as $lv) {
            $items = $all->filter(fn ($e) => (string) $e->network_level === $lv);
            $cables = $items->where('geometry_type', 'LineString')->where('type', 'cable');
            $levels[$lv] = [
                'spans' => $cables->count(), 'measured_m' => (int) $cables->sum('length_m'), 'slack_m' => (int) $cables->sum('slack_m'),
                'cable_m' => (int) $cables->sum(fn ($c) => $c->cableMeters()), 'fiber_km' => round($cables->sum(fn ($c) => $c->fiberKm()), 3),
                'boxes' => $items->whereIn('type', ['olt', 'distribucion', 'mufa', 'splitter', 'nap'])->countBy('type')->all(),
            ];
        }
        $naps = $all->where('type', 'nap');

        return ['levels' => $levels, 'ports' => (int) $naps->sum('total_ports'), 'naps' => $naps->count(),
            'cable_m' => array_sum(array_column($levels, 'cable_m')), 'fiber_km' => round(array_sum(array_column($levels, 'fiber_km')), 3)];
    }

    /** @return list<string> */
    private function warnings(Collection $all, array $d): array
    {
        $w = [];
        if (! $all->where('type', 'olt')->count()) {
            $w[] = 'No hay ninguna OLT (cabecera) en el mapa: agréguela con su ubicación, marca y modelo.';
        }
        $noLevel = $all->whereIn('type', ['cable', 'nap', 'mufa', 'distribucion', 'splitter'])->whereNull('network_level')->count();
        if ($noLevel) {
            $w[] = "{$noLevel} elemento(s) sin «nivel de la red» (alimentación, distribución o acceso).";
        }
        $noBrand = $all->whereIn('type', ['olt', 'nap', 'mufa', 'distribucion', 'splitter'])->filter(fn ($e) => ! $e->brand || ! $e->model)->count();
        if ($noBrand) {
            $w[] = "{$noBrand} equipo(s) sin marca o modelo (la guía pide marca, modelo y ficha técnica).";
        }
        $noFiber = $all->where('type', 'cable')->filter(fn ($e) => ! $e->fiber_count || ! $e->cable_type)->count();
        if ($noFiber) {
            $w[] = "{$noFiber} tramo(s) de fibra sin hilos o tipo de cable.";
        }
        $noParent = $all->whereIn('type', ['nap', 'mufa', 'distribucion', 'splitter'])->whereNull('parent_id')->count();
        if ($noParent) {
            $w[] = "{$noParent} caja(s) sin «se alimenta de»: el diagrama unifilar las muestra aparte.";
        }
        foreach (['description' => 'la descripción técnica general', 'start_date' => 'la fecha de inicio de operaciones', 'engineer' => 'el responsable técnico'] as $k => $label) {
            if (blank($d[$k] ?? null)) {
                $w[] = "Falta {$label} (Mapa FTTH → Expediente).";
            }
        }

        return $w;
    }

    /* ======================================================== PDF ======================================================== */

    private function pdf(Collection $all, array $d, array $warnings): string
    {
        $company = (string) config('portalkn.company.name');
        $pdf = new PdfDocument('Expediente técnico de la red FTTH · '.$company);
        $sum = self::summary($all);
        $L = 56;

        // portada
        $pdf->addPage();
        $pdf->jpeg(resource_path('pdf-logo.jpg'), $L, 60, 170);
        $pdf->font('B', 24)->color(23, 61, 145)->text($L, 250, 'Expediente técnico');
        $pdf->font('B', 16)->text($L, 276, 'Red de acceso por fibra óptica (FTTH)');
        $pdf->color(0, 0, 0)->font('H', 12);
        $y = 330;
        foreach ([['Solicitante', $company.(config('portalkn.company.rnc') ? ' · RNC '.config('portalkn.company.rnc') : '')],
            ['Nombre comercial', (string) config('portalkn.company.brand')], ['Tipo de solicitud', $d['request_type']], ['Servicio', $d['service']],
            ['Zona de servicio', trim($d['municipality'].', '.$d['province'], ', ')], ['Fecha', now()->locale('es')->translatedFormat('j \d\e F \d\e Y')]] as [$k, $v]) {
            $pdf->font('B', 11)->text($L, $y, $k);
            $y = $pdf->font('H', 11)->paragraph($L + 140, $y, 340, (string) $v, 1.3) + 6;
        }
        $pdf->font('I', 9)->color(90, 90, 90);
        $pdf->paragraph($L, 720, 480, 'Ordenado según la «Información técnica» de las guías de la Dirección de Autorizaciones del INDOTEL: zona de servicio, '
            .'descripción técnica general, tipo de servicio, cabecera y nodos principales con coordenadas, equipos de planta interna y externa, '
            .'planta externa por niveles y diagrama unifilar. Coordenadas en WGS84.', 1.35);
        $pdf->color(0, 0, 0);

        // 1. zona de servicio
        $y = $this->page($pdf, '1. Zona de servicio');
        $y = $pdf->font('H', 11)->paragraph($L, $y, 483, "Zona referenciada a la División Territorial de la Oficina Nacional de Estadística (ONE).\n"
            ."**Provincia:** {$d['province']}\n**Municipio(s):** {$d['municipality']}\n**Distritos municipales, secciones y parajes:** {$d['districts']}", 1.5);
        $cov = $all->where('type', 'cobertura');
        if ($cov->count()) {
            $y += 8;
            $y = $pdf->paragraph($L, $y, 483, 'Zonas de cobertura dibujadas en el mapa: '.$cov->map(fn ($c) => $c->label())->implode(', ').'.', 1.4);
        }

        // 2. descripción técnica general
        $y += 18;
        $y = $this->heading($pdf, $y, '2. Descripción técnica general');
        $text = trim((string) $d['description']) !== '' ? $d['description']
            : "Red de acceso de fibra óptica hasta el hogar (FTTH) con tecnología GPON. Desde la cabecera (OLT) la red de alimentación lleva la fibra "
                .'hasta cajas de distribución y empalme; la red de distribución reparte los hilos hasta las cajas terminales (NAP) y la red de acceso conecta '
                .'a cada cliente con una acometida (drop) hasta su ONT.';
        $y = $pdf->font('H', 11)->paragraph($L, $y, 483, $text, 1.5, true);
        $y = $pdf->paragraph($L, $y + 6, 483, '**Fecha de inicio de operaciones:** '.($d['start_date'] ? \Illuminate\Support\Carbon::parse($d['start_date'])->format('d/m/Y') : 'por indicar'), 1.5);
        $y = $this->heading($pdf, $y + 14, '2.1.a Tipo de servicio');
        $y = $pdf->font('H', 11)->paragraph($L, $y, 483, $d['service'], 1.5);

        // 2.1.b cabecera y nodos principales
        $y = $this->heading($pdf, $y + 14, '2.1.b Cabecera y nodos principales (coordenadas WGS84)');
        $nodes = $all->filter(fn ($e) => $e->geometry_type === 'Point' && ($e->type === 'olt' || ($e->network_level === 'feeder' && in_array($e->type, ['distribucion', 'mufa', 'splitter'], true))));
        $y = $this->table($pdf, $y, [['Elemento', 150], ['Tipo', 90], ['Latitud', 70], ['Longitud', 70], ['GMS', 103]],
            $nodes->map(fn ($e) => [$e->label(), $e->typeLabel(), number_format($e->latitude, 6), number_format($e->longitude, 6), self::dms($e->latitude, $e->longitude)])->values()->all(),
            'No hay cabecera ni nodos de alimentación marcados.');

        // 2.1.c equipos
        $y = $this->heading($pdf, $y + 14, '2.1.c Equipos de planta interna y externa');
        if (trim((string) $d['inside_plant']) !== '') {
            $y = $pdf->font('H', 10.5)->paragraph($L, $y, 483, '**Planta interna (cabecera):** '.$d['inside_plant'], 1.45) + 4;
        }
        $equip = $all->whereIn('type', ['olt', 'distribucion', 'mufa', 'splitter', 'nap'])->groupBy(fn ($e) => $e->type.'|'.$e->brand.'|'.$e->model)
            ->map(fn ($g) => [$g->first()->typeLabel(), $g->first()->brand ?: '—', $g->first()->model ?: '—', (string) $g->count(), $g->first()->datasheet_url ? 'Sí (enlace)' : 'Adjuntar'])->values()->all();
        $cableEq = $all->where('type', 'cable')->groupBy(fn ($e) => $e->cable_type.'|'.$e->fiber_count.'|'.$e->brand.'|'.$e->model)
            ->map(fn ($g) => ['Cable '.(FtthElement::CABLE_TYPES[$g->first()->cable_type] ?? 's/t').($g->first()->fiber_count ? ' '.$g->first()->fiber_count.'h' : ''),
                $g->first()->brand ?: '—', $g->first()->model ?: '—', number_format($g->sum(fn ($c) => $c->cableMeters())).' m', $g->first()->datasheet_url ? 'Sí (enlace)' : 'Adjuntar'])->values()->all();
        $y = $this->table($pdf, $y, [['Equipo', 160], ['Marca', 90], ['Modelo', 100], ['Cantidad', 63], ['Ficha técnica', 70]], array_merge($equip, $cableEq), 'Sin equipos registrados.');

        // 2.1.d planta externa
        $y = $this->heading($pdf, $y + 14, '2.1.d Planta externa por niveles');
        $rows = [];
        foreach ($sum['levels'] as $lv => $r) {
            if (! $r['spans'] && ! $r['boxes']) {
                continue;
            }
            $boxes = collect($r['boxes'])->map(fn ($n, $t) => $n.' '.(FtthElement::TYPES[$t] ?? $t))->implode(', ');
            $rows[] = [FtthElement::LEVELS[$lv] ?? 'Sin nivel asignado', (string) $r['spans'], number_format($r['measured_m']).' m', number_format($r['slack_m']).' m',
                number_format($r['cable_m']).' m', number_format($r['fiber_km'], 2).' km', $boxes ?: '—'];
        }
        $y = $this->table($pdf, $y, [['Nivel', 95], ['Tramos', 40], ['Medido', 55], ['Reserva', 50], ['Cable', 60], ['Fibra', 55], ['Cajas', 128]], $rows, 'Sin planta externa.');
        $y = $pdf->font('H', 10)->paragraph($L, $y + 4, 483, "**Totales:** {$sum['naps']} cajas NAP con {$sum['ports']} puertos de cliente · ".number_format($sum['cable_m'])
            .' m de cable · '.number_format($sum['fiber_km'], 2).' km de fibra (metros de cable × hilos). La longitud de cada tramo se mide sobre su trazado en el mapa y se le suma la reserva (cocas).', 1.4);

        // detalle de tramos
        $spans = $all->where('type', 'cable')->sortBy(fn ($c) => ($c->network_level ?? 'z').$c->code)->values();
        if ($spans->count()) {
            $y = $this->heading($pdf, $y + 14, 'Detalle de tramos de fibra');
            $this->table($pdf, $y, [['Tramo', 120], ['Nivel', 70], ['Cable', 70], ['Hilos', 35], ['Medido', 55], ['Reserva', 48], ['Total', 55], ['Desde', 30]],
                $spans->map(fn ($c) => [$c->label(), Str::before((string) $c->levelLabel(), ' /') ?: '—', FtthElement::CABLE_TYPES[$c->cable_type] ?? '—', (string) ($c->fiber_count ?: '—'),
                    number_format((int) $c->length_m), number_format((int) $c->slack_m), number_format($c->cableMeters()), $c->parent ? Str::limit($c->parent->label(), 6, '') : '—'])->all(), '');
        }

        // 2.1.e diagrama unifilar
        $this->diagram($pdf, $all);

        // plano general
        $this->plan($pdf, $all);

        // pendientes
        if ($warnings) {
            $y = $this->page($pdf, 'Puntos por completar antes de someter');
            $pdf->font('H', 10.5);
            foreach ($warnings as $w) {
                $y = $pdf->paragraph($L, $y, 483, '· '.$w, 1.4) + 2;
            }
        }
        // responsable
        $y = $this->page($pdf, 'Responsable técnico');
        $y = $pdf->font('H', 11)->paragraph($L, $y, 483, "**Nombre:** ".($d['engineer'] ?: '____________________')."\n**Colegiatura / cédula:** ".($d['engineer_id'] ?: '____________________')
            ."\n**Contacto:** ".($d['contact'] ?: '____________________'), 1.7);
        $pdf->lineWidth(0.6)->line($L, $y + 60, $L + 220, $y + 60)->font('H', 9)->text($L, $y + 74, 'Firma y sello');
        $pdf->line($L + 263, $y + 60, $L + 483, $y + 60)->text($L + 263, $y + 74, 'Representante legal');

        return $pdf->output();
    }

    private function page(PdfDocument $pdf, string $title, bool $landscape = false): float
    {
        $pdf->addPage($landscape);
        $pdf->font('I', 8)->color(120, 120, 120)->text(56, 30, (string) config('portalkn.company.name').' · Expediente técnico FTTH')
            ->text($pdf->w - 56, 30, 'Pág. '.$pdf->pageCount(), 'R')->color(0, 0, 0);

        return $this->heading($pdf, 70, $title);
    }

    private function heading(PdfDocument $pdf, float $y, string $title): float
    {
        if ($y > $pdf->h - 120) {
            return $this->page($pdf, $title);
        }
        $pdf->font('B', 13)->color(23, 61, 145)->text(56, $y, $title)->color(0, 0, 0);
        $pdf->color(23, 61, 145, false)->lineWidth(0.6)->line(56, $y + 5, $pdf->w - 56, $y + 5)->color(0, 0, 0, false);

        return $y + 24;
    }

    /** Tabla simple con salto de página y encabezado repetido. @param list<array{0: string, 1: float}> $cols */
    private function table(PdfDocument $pdf, float $y, array $cols, array $rows, string $empty): float
    {
        $x0 = 56;
        $header = function (float $y) use ($pdf, $cols, $x0) {
            $pdf->color(232, 238, 250)->rect($x0, $y - 11, array_sum(array_column($cols, 1)), 16, 'F')->color(0, 0, 0)->font('B', 8.5);
            $x = $x0;
            foreach ($cols as [$label, $w]) {
                $pdf->text($x + 3, $y, $label);
                $x += $w;
            }

            return $y + 16;
        };
        if (! $rows) {
            return $empty !== '' ? $pdf->font('I', 10)->paragraph($x0, $y, 483, $empty, 1.4) : $y;
        }
        $y = $header($y);
        foreach ($rows as $i => $row) {
            if ($y > $pdf->h - 60) {
                $pdf->addPage($pdf->w > $pdf->h);
                $y = $header(70);
            }
            if ($i % 2) {
                $pdf->color(248, 249, 252)->rect($x0, $y - 10, array_sum(array_column($cols, 1)), 14, 'F')->color(0, 0, 0);
            }
            $pdf->font('H', 8.5);
            $x = $x0;
            foreach ($cols as $c => [$label, $w]) {
                $pdf->text($x + 3, $y, $this->fit($pdf, (string) ($row[$c] ?? ''), $w - 6));
                $x += $w;
            }
            $y += 14;
        }

        return $y + 4;
    }

    private function fit(PdfDocument $pdf, string $text, float $width): string
    {
        if ($pdf->width($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->width($text.'…') > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return $text.'…';
    }

    /** 2.1.e · Diagrama unifilar: cabecera → alimentación → distribución → NAP (agrupadas) por relación «se alimenta de». */
    private function diagram(PdfDocument $pdf, Collection $all): void
    {
        $y = $this->page($pdf, '2.1.e Diagrama unifilar de la red', true);
        $pdf->font('H', 9)->color(90, 90, 90)->text(56, $y - 6, 'Cada caja muestra tipo, código y marca/modelo. Las NAP se agrupan por el elemento que las alimenta, con sus puertos.')->color(0, 0, 0);
        $nodes = $all->whereIn('type', ['olt', 'cable', 'distribucion', 'mufa', 'splitter', 'nap'])->keyBy('id');
        $children = $nodes->groupBy(fn ($e) => $e->parent_id && $nodes->has($e->parent_id) ? $e->parent_id : 0);
        $rows = [];
        $walk = function ($parentId, int $depth) use (&$walk, &$rows, $children) {
            $kids = $children->get($parentId, collect());
            $naps = $kids->where('type', 'nap');
            foreach ($kids->where('type', '<>', 'nap') as $k) {
                $rows[] = [$depth, $k->typeLabel().' '.($k->code ?: $k->name ?: '#'.$k->id),
                    trim(($k->brand.' '.$k->model) ?: '').($k->type === 'cable' ? ' '.number_format($k->cableMeters()).' m'.($k->fiber_count ? ' · '.$k->fiber_count.'h' : '') : ''), $k->network_level];
                if ($depth < 8) {
                    $walk($k->id, $depth + 1);
                }
            }
            if ($naps->count()) {
                $rows[] = [$depth, $naps->count().' caja(s) NAP', $naps->sum('total_ports').' puertos · '.Str::limit($naps->map(fn ($n) => $n->code ?: $n->name)->filter()->implode(', '), 70), 'access'];
            }
        };
        $walk(0, 0);
        $x0 = 56;
        $boxW = 175;
        $stepX = 92;
        $prevAt = [];
        foreach ($rows as [$depth, $title, $sub, $level]) {
            if ($y > $pdf->h - 50) {
                $y = $this->page($pdf, '2.1.e Diagrama unifilar (continuación)', true);
                $prevAt = [];
            }
            $x = $x0 + $depth * $stepX;
            [$r, $g, $b] = self::LEVEL_COLORS[$level] ?? self::LEVEL_COLORS[null];
            if ($depth > 0 && isset($prevAt[$depth - 1])) {
                $px = $x0 + ($depth - 1) * $stepX + 14;
                $pdf->color(140, 140, 140, false)->lineWidth(0.7)->line($px, $prevAt[$depth - 1], $px, $y + 2)->line($px, $y + 2, $x, $y + 2)->color(0, 0, 0, false);
            }
            $pdf->color($r, $g, $b, false)->lineWidth(1)->color(255, 255, 255)->rect($x, $y - 10, $boxW, 26, 'FD')->color(0, 0, 0, false);
            $pdf->color($r, $g, $b)->rect($x, $y - 10, 4, 26, 'F')->color(0, 0, 0);
            $pdf->font('B', 8.5)->text($x + 8, $y, $this->fit($pdf, $title, $boxW - 12));
            $pdf->font('H', 7.5)->color(80, 80, 80)->text($x + 8, $y + 11, $this->fit($pdf, $sub ?: '—', $boxW - 12))->color(0, 0, 0);
            $prevAt[$depth] = $y + 16;
            foreach (array_keys($prevAt) as $k) {
                if ($k > $depth) {
                    unset($prevAt[$k]);
                }
            }
            $y += 34;
        }
        if (! $rows) {
            $pdf->font('I', 10)->text(56, $y, 'No hay elementos de red para diagramar.');
        }
    }

    /** Plano general del despliegue (sin mapa de fondo): rutas por nivel, cajas, escala y norte. */
    private function plan(PdfDocument $pdf, Collection $all): void
    {
        $this->page($pdf, 'Plano general del despliegue', true);
        $geo = $all->filter(fn ($e) => $e->latitude !== null || $e->geometry_type !== 'Point');
        $pts = [];
        foreach ($geo as $e) {
            foreach (self::points($e) as $p) {
                $pts[] = $p;
            }
        }
        if (! $pts) {
            $pdf->font('I', 10)->text(56, 100, 'Sin geometrías.');

            return;
        }
        $minLat = min(array_column($pts, 0));
        $maxLat = max(array_column($pts, 0));
        $minLng = min(array_column($pts, 1));
        $maxLng = max(array_column($pts, 1));
        $kx = cos(deg2rad(($minLat + $maxLat) / 2));
        $box = [56, 90, $pdf->w - 56 - 150, $pdf->h - 50];   // x0, y0, x1, y1
        $spanX = max(1e-6, ($maxLng - $minLng) * $kx);
        $spanY = max(1e-6, $maxLat - $minLat);
        $scale = min(($box[2] - $box[0]) / $spanX, ($box[3] - $box[1]) / $spanY);
        $proj = fn (array $p) => [$box[0] + ($p[1] - $minLng) * $kx * $scale, $box[3] - ($p[0] - $minLat) * $scale];
        $pdf->color(200, 200, 200, false)->lineWidth(0.5)->rect($box[0] - 6, $box[1] - 6, $box[2] - $box[0] + 12, $box[3] - $box[1] + 12)->color(0, 0, 0, false);
        foreach ($geo->where('geometry_type', 'Polygon') as $e) {
            $pdf->color(220, 237, 200)->color(124, 179, 66, false)->lineWidth(0.6)->polyline(array_map($proj, $e->geometry[0] ?? []), true, true);
        }
        foreach ($geo->where('geometry_type', 'LineString') as $e) {
            [$r, $g, $b] = self::LEVEL_COLORS[$e->network_level] ?? [229, 57, 53];
            $pdf->color($r, $g, $b, false)->lineWidth($e->network_level === 'feeder' ? 2 : 1.2)->polyline(array_map($proj, $e->geometry));
        }
        foreach ($geo->where('geometry_type', 'Point') as $e) {
            [$x, $y] = $proj([$e->latitude, $e->longitude]);
            $c = sscanf(FtthElement::COLORS[$e->type] ?? '#555555', '#%02x%02x%02x');
            $pdf->color($c[0], $c[1], $c[2])->circle($x, $y, $e->type === 'olt' ? 5 : ($e->type === 'nap' ? 2.2 : 3));
        }
        $pdf->color(0, 0, 0)->color(0, 0, 0, false);
        // escala
        $meters = RouteAnalyzer::meters(['lat' => $minLat, 'lng' => $minLng], ['lat' => $minLat, 'lng' => $maxLng]);
        $ptsPerM = ($maxLng - $minLng) > 0 ? ($maxLng - $minLng) * $kx * $scale / $meters : 0;
        if ($ptsPerM > 0) {
            $bar = 0;
            foreach ([50, 100, 200, 500, 1000, 2000, 5000, 10000] as $m) {
                if ($m * $ptsPerM <= 140) {
                    $bar = $m;
                }
            }
            $bx = $pdf->w - 196;
            $by = $pdf->h - 70;
            $pdf->lineWidth(2)->line($bx, $by, $bx + $bar * $ptsPerM, $by)->font('H', 8)->text($bx, $by + 12, $bar >= 1000 ? ($bar / 1000).' km' : $bar.' m');
        }
        // norte y leyenda
        $nx = $pdf->w - 120;
        $pdf->polyline([[$nx, 120], [$nx - 7, 140], [$nx + 7, 140]], true, true)->font('B', 10)->text($nx, 112, 'N', 'C');
        $ly = 180;
        foreach (['feeder' => 'Alimentación', 'distribution' => 'Distribución', 'access' => 'Acceso', null => 'Sin nivel'] as $lv => $label) {
            [$r, $g, $b] = self::LEVEL_COLORS[$lv];
            $pdf->color($r, $g, $b, false)->lineWidth(2)->line($pdf->w - 190, $ly - 3, $pdf->w - 165, $ly - 3)->color(0, 0, 0, false)->font('H', 8.5)->text($pdf->w - 160, $ly, $label);
            $ly += 15;
        }
        foreach (['olt' => 'OLT', 'distribucion' => 'Caja de distribución', 'mufa' => 'Mufa / empalme', 'nap' => 'Caja NAP'] as $t => $label) {
            $c = sscanf(FtthElement::COLORS[$t], '#%02x%02x%02x');
            $pdf->color($c[0], $c[1], $c[2])->circle($pdf->w - 178, $ly - 3, 3)->color(0, 0, 0)->text($pdf->w - 160, $ly, $label);
            $ly += 15;
        }
        $pdf->font('I', 7.5)->color(110, 110, 110)->text($pdf->w - 190, $ly + 6, 'WGS84 · sin mapa de fondo')->text($pdf->w - 190, $ly + 16, 'Ver el KML para el detalle')->color(0, 0, 0);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function points(FtthElement $e): array
    {
        return match ($e->geometry_type) {
            'Point' => [[(float) $e->latitude, (float) $e->longitude]],
            'LineString' => array_map(fn ($p) => [(float) $p[0], (float) $p[1]], (array) $e->geometry),
            'Polygon' => array_map(fn ($p) => [(float) $p[0], (float) $p[1]], (array) ($e->geometry[0] ?? [])),
            default => [],
        };
    }

    public static function dms(float $lat, float $lng): string
    {
        $f = function (float $v, string $pos, string $neg) {
            $a = abs($v);
            $d = (int) floor($a);
            $m = (int) floor(($a - $d) * 60);
            $s = round((($a - $d) * 60 - $m) * 60, 1);

            return sprintf("%d°%02d'%04.1f\"%s", $d, $m, $s, $v >= 0 ? $pos : $neg);
        };

        return $f($lat, 'N', 'S').' '.$f($lng, 'E', 'O');
    }

    /* ======================================================== anexos ======================================================== */

    private function kml(Collection $all, array $d): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $out = ['<?xml version="1.0" encoding="UTF-8"?>', '<kml xmlns="http://www.opengis.net/kml/2.2"><Document>',
            '<name>'.$e(config('portalkn.company.name').' · Red FTTH').'</name>', '<description>'.$e($d['service'].' · '.$d['municipality'].', '.$d['province']).'</description>'];
        foreach (FtthElement::COLORS as $type => $hex) {
            $abgr = 'ff'.substr($hex, 5, 2).substr($hex, 3, 2).substr($hex, 1, 2);
            $out[] = "<Style id=\"t-{$type}\"><IconStyle><color>{$abgr}</color><scale>0.9</scale><Icon><href>http://maps.google.com/mapfiles/kml/shapes/placemark_circle.png</href></Icon></IconStyle>"
                ."<LineStyle><color>{$abgr}</color><width>3</width></LineStyle><PolyStyle><color>40".substr($abgr, 2).'</color></PolyStyle></Style>';
        }
        foreach ($all->groupBy('type') as $type => $items) {
            $out[] = '<Folder><name>'.$e(FtthElement::TYPES[$type] ?? $type).' ('.$items->count().')</name>';
            foreach ($items as $el) {
                $data = array_filter(['Código' => $el->code, 'Nivel' => $el->levelLabel(), 'Marca' => $el->brand, 'Modelo' => $el->model,
                    'Cable' => FtthElement::CABLE_TYPES[$el->cable_type] ?? null, 'Hilos' => $el->fiber_count, 'Largo medido (m)' => $el->geometry_type === 'LineString' ? $el->length_m : null,
                    'Reserva (m)' => $el->slack_m, 'Puertos' => $el->total_ports, 'Splitter' => $el->splitter, 'Se alimenta de' => $el->parent?->label(),
                    'Instalado' => $el->installed_at?->format('d/m/Y'), 'Estado' => $el->statusLabel()], fn ($v) => $v !== null && $v !== '');
                $ext = '<ExtendedData>'.implode('', array_map(fn ($k, $v) => '<Data name="'.$e($k).'"><value>'.$e($v).'</value></Data>', array_keys($data), $data)).'</ExtendedData>';
                $geom = match ($el->geometry_type) {
                    'Point' => '<Point><coordinates>'.$el->longitude.','.$el->latitude.',0</coordinates></Point>',
                    'LineString' => '<LineString><tessellate>1</tessellate><coordinates>'.implode(' ', array_map(fn ($p) => $p[1].','.$p[0].',0', (array) $el->geometry)).'</coordinates></LineString>',
                    'Polygon' => '<Polygon><outerBoundaryIs><LinearRing><coordinates>'.implode(' ', array_map(fn ($p) => $p[1].','.$p[0].',0', (array) ($el->geometry[0] ?? []))).'</coordinates></LinearRing></outerBoundaryIs></Polygon>',
                    default => '',
                };
                $out[] = '<Placemark><name>'.$e($el->label()).'</name><styleUrl>#t-'.$e($type).'</styleUrl>'.$ext.$geom.'</Placemark>';
            }
            $out[] = '</Folder>';
        }
        $out[] = '</Document></kml>';

        return implode("\n", $out)."\n";
    }

    private function inventoryCsv(Collection $all): string
    {
        $rows = [['Tipo', 'Código', 'Nombre', 'Nivel', 'Latitud', 'Longitud', 'Marca', 'Modelo', 'Ficha técnica', 'Puertos', 'Reserva puertos', 'Splitter',
            'Capacidad empalmes', 'Empalmes', 'Montaje', 'Se alimenta de', 'Instalado', 'Estado', 'Dirección']];
        foreach ($all->where('geometry_type', 'Point') as $e) {
            $rows[] = [$e->typeLabel(), $e->code, $e->name, $e->levelLabel(), $e->latitude, $e->longitude, $e->brand, $e->model, $e->datasheet_url, $e->total_ports,
                $e->reserved_ports, $e->splitter, $e->splice_capacity, $e->splices_used, FtthElement::MOUNTINGS[$e->mounting] ?? null, $e->parent?->label(),
                $e->installed_at?->format('d/m/Y'), $e->statusLabel(), $e->address];
        }

        return self::csv($rows);
    }

    private function spansCsv(Collection $all): string
    {
        $rows = [['Tramo', 'Nivel', 'Tipo de cable', 'Hilos', 'Marca', 'Modelo', 'Largo medido (m)', 'Reserva (m)', 'Cable total (m)', 'Fibra (km)', 'Se alimenta de', 'Puntos', 'Estado']];
        foreach ($all->where('type', 'cable') as $c) {
            $rows[] = [$c->label(), $c->levelLabel(), FtthElement::CABLE_TYPES[$c->cable_type] ?? null, $c->fiber_count, $c->brand, $c->model, (int) $c->length_m,
                (int) $c->slack_m, $c->cableMeters(), $c->fiberKm(), $c->parent?->label(), count((array) $c->geometry), $c->statusLabel()];
        }

        return self::csv($rows);
    }

    private static function csv(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");   // BOM para Excel
        foreach ($rows as $r) {
            fputcsv($h, array_map(fn ($v) => $v === null ? '' : (string) $v, $r), ',', '"', '');
        }
        rewind($h);

        return stream_get_contents($h);
    }

    private function readme(array $warnings): string
    {
        return "EXPEDIENTE TÉCNICO DE LA RED FTTH — ".config('portalkn.company.name')."\nGenerado por el Portal KN el ".now()->format('d/m/Y H:i')."\n\n"
            ."1-memoria-tecnica.pdf   Memoria ordenada según la «Información técnica» de las guías del INDOTEL.\n"
            ."2-despliegue-red.kml    Despliegue completo (Google Earth): rutas, cajas, NAP y zonas con sus datos.\n"
            ."3-inventario-elementos.csv  Cajas y equipos con coordenadas, marca, modelo y puertos.\n"
            ."4-tramos-de-fibra.csv   Cada tramo con hilos, metros medidos, reserva y total.\n\n"
            ."ADJUNTAR ANTES DE SOMETER (no los genera el portal):\n"
            ."- Fichas técnicas del fabricante (PDF) de OLT, cajas, splitters y cables.\n"
            ."- Formulario de solicitud del INDOTEL y documentos legales y económicos que pida la Dirección de Autorizaciones.\n"
            ."- Firma y sello del responsable técnico.\n"
            ."- Verifique en indotel.gob.do la guía vigente para su tipo de autorización.\n"
            .($warnings ? "\nPUNTOS POR COMPLETAR EN EL PORTAL:\n- ".implode("\n- ", $warnings)."\n" : '');
    }
}
