<?php

namespace App\Domain\Cash;

use App\Models\DailyClosing;
use App\Support\Pdf\PdfDocument;

/**
 * 2.18.1 · Reporte del cierre diario en PDF, estilo hoja única (A4): encabezado, ingresos y gastos lado a lado, balance,
 * órdenes, combustible de la flotilla, novedades y firmas. Si el combustible o las novedades no caben, sigue en otra hoja.
 */
class ClosingPdf
{
    private const L = 40;

    private const R = 555.28;

    private PdfDocument $pdf;

    /** @return array{name: string, pdf: string} */
    public function make(DailyClosing $c): array
    {
        $c->loadMissing(['closer.employee', 'approver.employee']);
        $this->pdf = $pdf = new PdfDocument('Cierre diario '.$c->report_date->format('d/m/Y'));
        $pdf->addPage();
        $y = $this->header($c);

        // ── Ingresos y gastos, lado a lado ──
        $colW = (self::R - self::L - 16) / 2;
        $this->moneyBox(self::L, $y, $colW, 'Ingresos', [
            ['Efectivo', $c->cash_income], ['Transferencias', $c->transfer_income], ['Total ingresos', $c->gross_income, true]]);
        $this->moneyBox(self::L + $colW + 16, $y, $colW, 'Gastos', [
            ['Caja general', $c->office_expenses], ['Caja chica', $c->petty_cash_expenses], ['Combustible de la flotilla', $c->fuel_expenses],
            ['Total gastos', $c->total_expenses, true]]);
        $y += 104;

        // ── Balance ──
        $neg = (float) $c->balance < 0;
        $pdf->color(232, 238, 250)->rect(self::L, $y, self::R - self::L, 30, 'F');
        $pdf->color(23, 61, 145)->rect(self::L, $y, 4, 30, 'F');
        $pdf->color(29, 36, 51)->font('B', 12)->text(self::L + 14, $y + 19.5, 'Balance del día');
        $neg ? $pdf->color(170, 40, 40) : $pdf->color(23, 61, 145);
        $pdf->font('B', 14)->text(self::R - 12, $y + 20, 'RD$ '.$this->m($c->balance), 'R')->color(29, 36, 51);
        $y += 44;

        // ── Órdenes ──
        $stats = [[$c->tickets_total, 'órdenes creadas'], [$c->tickets_closed, 'completadas'], [$c->tickets_opened, 'abiertas hoy'], [$c->tickets_pending, 'pendientes acumuladas']];
        $sw = (self::R - self::L - 3 * 10) / 4;
        foreach ($stats as $i => [$n, $label]) {
            $x = self::L + $i * ($sw + 10);
            $pdf->color(200, 206, 220, false)->lineWidth(0.6)->rect($x, $y, $sw, 34, 'S');
            $pdf->color(29, 36, 51)->font('B', 13)->text($x + $sw / 2, $y + 16, (string) $n, 'C');
            $pdf->color(91, 100, 117)->font('H', 7.5)->text($x + $sw / 2, $y + 27, $label, 'C')->color(29, 36, 51);
        }
        $y += 52;

        // ── Justificación de los gastos de caja (2.19) ──
        $just = array_filter(['Caja general' => [$c->office_expenses_note, $c->office_expenses], 'Caja chica' => [$c->petty_cash_note, $c->petty_cash_expenses]],
            fn ($v) => filled($v[0]) || (float) $v[1] > 0);
        if ($just) {
            $y = $this->section($y, 'Justificación de los gastos de caja');
            foreach ($just as $label => [$note, $amount]) {
                $y = $this->ensure($y, 14);
                $pdf->font('H', 9)->color(29, 36, 51);
                $y = $pdf->paragraph(self::L, $y, self::R - self::L, '**'.$label.' (RD$ '.$this->m($amount).'):** '.str_replace(['*', "\n", "\r"], ['', ' ', ''], (string) ($note ?: 'sin justificación')), 1.4);
            }
            $y += 8;
        }

        // ── Combustible de la flotilla ──
        $y = $this->section($y, 'Combustible de la flotilla');
        $y = $this->fuel($c, $y);

        // ── Novedades y observaciones ──
        $y = $this->ensure($y + 8, 60);
        $y = $this->section($y, 'Novedades y observaciones');
        $y = $this->notes($c, $y);

        // ── Tickets pendientes en DomISP (2.20.1) ──
        $y = $this->ensure($y + 8, 50);
        $y = $this->section($y, 'Tickets pendientes en DomISP ('.count($c->pendingList()).')');
        $y = $this->pending($c, $y);

        // ── Firmas y pie ──
        $y = $this->ensure($y, 90);
        $sy = max($y + 46, $pdf->h - 96);
        $half = (self::R - self::L - 60) / 2;
        $pdf->color(29, 36, 51, false)->lineWidth(0.7)->line(self::L, $sy, self::L + $half, $sy)->line(self::R - $half, $sy, self::R, $sy);
        // nombre completo sobre la raya; el rol debajo
        $pdf->font('B', 10)->color(29, 36, 51)->text(self::L + $half / 2, $sy - 6, (string) DailyClosing::fullName($c->closer), 'C');
        if ($c->isApproved()) {
            $pdf->text(self::R - $half / 2, $sy - 6, (string) DailyClosing::fullName($c->approver), 'C');
        }
        $pdf->font('H', 8.5)->color(91, 100, 117)
            ->text(self::L + $half / 2, $sy + 12, 'Preparado por', 'C')
            ->text(self::R - $half / 2, $sy + 12, 'Revisado y aprobado por', 'C');
        $this->footers($c);

        return ['name' => 'cierre-'.$c->report_date->format('Y-m-d').'.pdf', 'pdf' => $pdf->output()];
    }

    private function header(DailyClosing $c): float
    {
        $pdf = $this->pdf;
        if (is_file(resource_path('pdf-logo.jpg'))) {
            $pdf->jpeg(resource_path('pdf-logo.jpg'), self::L, 28, 96);
        }
        $pdf->font('B', 11)->color(23, 61, 145)->text(self::R, 44, (string) config('portalkn.company.name'), 'R');
        $pdf->font('H', 8.5)->color(91, 100, 117)->text(self::R, 57, (string) config('portalkn.company.brand')
            .(config('portalkn.company.rnc') ? ' · RNC '.config('portalkn.company.rnc') : ''), 'R');
        if (config('portalkn.company.phone')) {
            $pdf->text(self::R, 68, 'Tel. '.config('portalkn.company.phone'), 'R');
        }
        $pdf->color(23, 61, 145, false)->lineWidth(1.4)->line(self::L, 84, self::R, 84);

        $pdf->color(29, 36, 51)->font('B', 16)->text(self::L, 110, 'Reporte de cierre diario');
        $pdf->font('H', 9.5)->color(91, 100, 117)->text(self::L, 125, 'Turno del '.$c->report_date->locale('es')->translatedFormat('l j \d\e F \d\e Y'));
        if ($c->isClosed()) {
            $pdf->text(self::R, 110, 'Cerrado'.($c->closed_at ? ' el '.$c->closed_at->format('d/m/Y H:i') : '').' · versión '.$c->version, 'R');
            if ($c->isApproved()) {
                $pdf->text(self::R, 125, 'Aprobado'.($c->approved_at ? ' el '.$c->approved_at->format('d/m/Y H:i') : '').($c->inSicf() ? ' · SICF '.$c->sicf_reference : ''), 'R');
            } else {
                $pdf->font('B', 9.5)->color(161, 92, 0)->text(self::R, 125, 'Pendiente de aprobación', 'R');
            }
        } else {
            $pdf->font('B', 10)->color(161, 92, 0)->text(self::R, 110, 'BORRADOR (sin cerrar)', 'R');
        }
        $pdf->color(29, 36, 51);

        return 142;
    }

    /** @param list<array{0: string, 1: mixed, 2?: bool}> $rows */
    private function moneyBox(float $x, float $y, float $w, string $title, array $rows): void
    {
        $pdf = $this->pdf;
        $pdf->color(241, 244, 250)->rect($x, $y, $w, 20, 'F');
        $pdf->color(200, 206, 220, false)->lineWidth(0.6)->rect($x, $y, $w, 92, 'S');
        $pdf->color(23, 61, 145)->font('B', 9.5)->text($x + 10, $y + 13.5, mb_strtoupper($title))->color(29, 36, 51);
        $ry = $y + 36;
        foreach ($rows as $r) {
            $bold = $r[2] ?? false;
            if ($bold) {
                $ry = $y + 84;
                $pdf->color(200, 206, 220, false)->lineWidth(0.5)->line($x + 8, $ry - 11, $x + $w - 8, $ry - 11);
            }
            $pdf->font($bold ? 'B' : 'H', 9.5)->text($x + 10, $ry, $r[0])->text($x + $w - 10, $ry, $this->m($r[1]), 'R');
            $ry += 15;
        }
    }

    private function section(float $y, string $title): float
    {
        $this->pdf->color(23, 61, 145)->font('B', 10.5)->text(self::L, $y, $title)->color(29, 36, 51);
        $this->pdf->color(200, 206, 220, false)->lineWidth(0.6)->line(self::L, $y + 5, self::R, $y + 5);

        return $y + 18;
    }

    private function fuel(DailyClosing $c, float $y): float
    {
        $pdf = $this->pdf;
        $rows = $c->fuel_detail ?? [];
        if (! $rows) {
            $pdf->font('I', 9)->color(91, 100, 117)->text(self::L, $y + 2, 'Sin cargas de combustible este día.')->color(29, 36, 51);

            return $y + 16;
        }
        // Hora · Vehículo · Chofer · Galones · Monto · Pago / estado
        $cols = [[self::L + 4, 'Hora', 'L', 34], [self::L + 40, 'Vehículo', 'L', 100], [self::L + 144, 'Chofer', 'L', 118],
            [self::L + 310, 'Galones', 'R', 44], [self::L + 380, 'Monto', 'R', 64], [self::L + 392, 'Pago · estado', 'L', 120]];
        $head = function (float $y) use ($pdf, $cols): float {
            $pdf->color(241, 244, 250)->rect(self::L, $y - 10, self::R - self::L, 15, 'F')->color(29, 36, 51)->font('B', 8);
            foreach ($cols as [$x, $label, $align]) {
                $pdf->text($x, $y, $label, $align);
            }

            return $y + 15;
        };
        $y = $head($y);
        foreach ($rows as $i => $f) {
            if ($y > $pdf->h - 60) {
                $pdf->addPage();
                $y = $head(60);
            }
            if ($i % 2 === 1) {
                $pdf->color(249, 250, 253)->rect(self::L, $y - 10, self::R - self::L, 14, 'F')->color(29, 36, 51);
            }
            $vals = [$f['time'], $f['vehicle'], $f['by'], number_format((float) $f['gallons'], 2), $this->m($f['amount']), $f['payment'].' · '.$f['status']];
            $pdf->font('H', 8.5);
            foreach ($cols as $k => [$x, , $align, $w]) {
                $pdf->text($x, $y, $this->fit((string) $vals[$k], $w), $align);
            }
            $y += 14;
        }
        $pdf->color(200, 206, 220, false)->lineWidth(0.5)->line(self::L, $y - 9, self::R, $y - 9);
        $pdf->font('B', 8.5)->text(self::L + 310, $y + 3, 'Total', 'R')->text(self::L + 380, $y + 3, $this->m($c->fuel_expenses), 'R');

        return $y + 16;
    }

    /** Ticket · cliente · trabajo pendiente (en varias líneas si hace falta) · situación. */
    private function pending(DailyClosing $c, float $y): float
    {
        $pdf = $this->pdf;
        $rows = $c->pendingList();
        if (! $rows) {
            $pdf->font('I', 9)->color(91, 100, 117)->text(self::L, $y + 2, 'Sin tickets pendientes.')->color(29, 36, 51);

            return $y + 16;
        }
        $xT = self::L + 4;
        $xC = self::L + 56;
        $xW = self::L + 186;
        $xS = self::R - 4;
        $wW = self::R - 70 - $xW;
        $head = function (float $y) use ($pdf, $xT, $xC, $xW, $xS): float {
            $pdf->color(241, 244, 250)->rect(self::L, $y - 10, self::R - self::L, 15, 'F')->color(29, 36, 51)->font('B', 8)
                ->text($xT, $y, 'Ticket')->text($xC, $y, 'Cliente')->text($xW, $y, 'Trabajo pendiente')->text($xS, $y, 'Situación', 'R');

            return $y + 15;
        };
        $y = $head($y);
        foreach ($rows as $o) {
            if ($y > $pdf->h - 70) {
                $pdf->addPage();
                $y = $head(60);
            }
            $top = $y;
            $pdf->font('B', 8)->color(29, 36, 51)->text($xT, $y, '#'.$o['ticket']);
            $pdf->font('H', 8)->text($xC, $y, $this->fit($o['client'], 124));
            if ($o['nic']) {
                $pdf->color(91, 100, 117)->font('H', 7)->text($xC, $y + 9, 'NIC '.$o['nic'])->color(29, 36, 51);
            }
            $o['overdue'] ? $pdf->color(163, 45, 45)->font('B', 7.5) : $pdf->color(91, 100, 117)->font('H', 7.5);
            $pdf->text($xS, $y, $o['overdue'] ? 'Vencida' : 'Pendiente', 'R');
            if ($o['unassigned']) {
                $pdf->color(161, 92, 0)->font('B', 7)->text($xS, $y + 9, 'Sin asignar', 'R');
            }
            $pdf->color(29, 36, 51)->font('H', 8);
            $end = $pdf->paragraph($xW, $y, $wW, str_replace('*', '', $o['work']), 1.25);
            $y = max($end, $top + ($o['nic'] || $o['unassigned'] ? 20 : 12)) + 4;
            $pdf->color(225, 229, 238, false)->lineWidth(0.4)->line(self::L, $y - 9, self::R, $y - 9);
        }

        return $y + 4;
    }

    /** Incidentes de los técnicos, una línea dibujada, un espacio y los comentarios; de una hoja a otra si no caben. */
    private function notes(DailyClosing $c, float $y): float
    {
        $pdf = $this->pdf;
        $width = self::R - self::L;
        $text = $c->fullNotes();
        if ($text === '') {
            $pdf->font('I', 9)->color(91, 100, 117)->text(self::L, $y + 2, 'Sin novedades.')->color(29, 36, 51);

            return $y + 16;
        }
        foreach (preg_split('/\R/u', $text) as $line) {
            $y = $this->ensure($y, 16);
            if (preg_match('/^─+$/u', trim($line))) {      // el separador de 2.18: una línea de verdad
                $pdf->color(150, 158, 175, false)->lineWidth(0.6)->line(self::L, $y - 4, self::R, $y - 4);
                $y += 6;

                continue;
            }
            $bold = $line === 'Incidentes reportados por los técnicos:';
            $pdf->font($bold ? 'B' : 'H', 9)->color(29, 36, 51);
            $y = trim($line) === '' ? $y + 6 : $pdf->paragraph(self::L, $y, $width, $line, 1.4);
        }

        return $y;
    }

    /** Hoja nueva si lo que sigue (alto $need) no cabe antes del pie. */
    private function ensure(float $y, float $need): float
    {
        if ($y + $need > $this->pdf->h - 50) {
            $this->pdf->addPage();

            return 60;
        }

        return $y;
    }

    private function footers(DailyClosing $c): void
    {
        $pdf = $this->pdf;
        $n = $pdf->pageCount();
        $pdf->font('I', 7.5)->color(138, 146, 163);
        $pdf->text(self::L, $pdf->h - 26, 'Portal KN · Cierre del '.$c->report_date->format('d/m/Y').' · generado el '.now()->format('d/m/Y H:i')
            .($n > 1 ? ' · '.$n.' hojas' : ''));
        $pdf->color(29, 36, 51);
    }

    private function fit(string $s, float $w): string
    {
        if ($this->pdf->width($s) <= $w) {
            return $s;
        }
        while ($s !== '' && $this->pdf->width($s.'...') > $w) {
            $s = mb_substr($s, 0, -1);
        }

        return rtrim($s).'...';
    }

    private function m(mixed $v): string
    {
        return number_format((float) $v, 2);
    }
}
