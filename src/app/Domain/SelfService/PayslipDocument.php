<?php

namespace App\Domain\SelfService;

use App\Models\Employee;
use App\Support\Pdf\PdfDocument;
use App\Support\Qr\QrCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 2.39 · El comprobante de pago electrónico: concepto, código QR (empleado, monto pagado y concepto) y PDF para enviarlo por correo.
 * No lleva firmas: el QR identifica el comprobante. $p tiene la forma del SICF (PayslipService::show) o del portal anterior (fromLegacy).
 */
class PayslipDocument
{
    /** La regalía pascual no es un período de trabajo: va solo el concepto, sin rango de fechas. */
    public static function isChristmas(array $p): bool
    {
        if (strtoupper((string) ($p['kind'] ?? '')) === 'REGALIA') {
            return true;
        }

        return str_starts_with(Str::ascii(mb_strtolower(trim((string) ($p['period'] ?? '')))), 'regalia');
    }

    /** «1ra quincena noviembre 2026 (01/11/2026 al 15/11/2026)» o «Regalía pascual 2026». */
    public static function concept(array $p): string
    {
        $name = trim((string) ($p['period'] ?? ''));
        if (self::isChristmas($p) || ! ($p['period_start'] ?? null)) {
            return $name !== '' ? $name : '—';
        }
        $range = self::d($p['period_start']).' al '.self::d($p['period_end'] ?? null);

        return $name !== '' ? $name.' ('.$range.')' : $range;
    }

    /** Lo que lleva el QR: datos del empleado, el monto pagado y el concepto. */
    public static function qrText(Employee $employee, array $p): string
    {
        return implode("\n", array_filter([
            (string) config('portalkn.company.name', 'Soluciones Liven, S.R.L.').' - Comprobante de pago electrónico',
            'Empleado: '.$employee->fullName(),
            $employee->code ? 'Código: '.$employee->code : null,
            $employee->document_number ? 'Cédula: '.$employee->document_number : null,
            $employee->position_title ? 'Puesto: '.$employee->position_title : null,
            'Concepto: '.self::concept($p),
            ($p['pay_date'] ?? null) ? 'Fecha de pago: '.self::d($p['pay_date']) : null,
            'Monto pagado: RD$ '.number_format((float) ($p['net'] ?? 0), 2),
            ($p['id'] ?? null) ? 'Ref.: '.($p['source_ref'] ?? 'SICF').' '.$p['id'] : null,
        ]));
    }

    public static function qrSvg(Employee $employee, array $p, int $px = 132): string
    {
        return QrCode::svg(self::qrText($employee, $p), $px);
    }

    /** Nombre del archivo PDF. */
    public static function fileName(Employee $employee, array $p): string
    {
        return 'comprobante-'.Str::slug((string) ($p['period'] ?: 'pago')).'-'.Str::slug($employee->fullName()).'.pdf';
    }

    /** @return array{name: string, pdf: string} */
    public static function pdf(Employee $employee, array $p, string $source = 'Nómina (SICF)'): array
    {
        $pdf = new PdfDocument('Comprobante de pago · '.$employee->fullName());
        $pdf->addPage();
        $L = 50;
        $R = $pdf->w - $L;
        if (is_file(resource_path('pdf-logo.jpg'))) {
            $pdf->jpeg(resource_path('pdf-logo.jpg'), $L, 28, 96);
        }
        $pdf->font('B', 11)->color(23, 61, 145)->text($R, 44, (string) config('portalkn.company.name', 'Soluciones Liven, S.R.L.'), 'R');
        $pdf->font('H', 8.5)->color(91, 100, 117)->text($R, 57, (string) config('portalkn.company.brand', 'Kamsys Network')
            .(config('portalkn.company.rnc') ? ' · RNC '.config('portalkn.company.rnc') : ''), 'R');
        $pdf->color(23, 61, 145, false)->lineWidth(1.4)->line($L, 84, $R, 84);
        $pdf->color(29, 36, 51)->font('B', 16)->text($L, 110, 'Comprobante de pago');
        $pdf->font('H', 9.5)->color(91, 100, 117)->text($R, 110, $source, 'R');

        // Datos del empleado y del pago
        $y = 138;
        $info = [['Empleado', $employee->fullName(), 'Código', $employee->code ?: '—'],
            ['Cédula', $employee->document_number ?: '—', 'Puesto', $employee->position_title ?: '—'],
            ['Fecha de pago', self::d($p['pay_date'] ?? null), null, null], ['Concepto', self::concept($p), null, null]];
        $pdf->color(244, 246, 250)->rect($L, $y - 13, $R - $L, count($info) * 17 + 8, 'F');
        $mid = $L + ($R - $L) * 0.62;
        foreach ($info as [$k1, $v1, $k2, $v2]) {
            $pdf->color(91, 100, 117)->font('B', 9)->text($L + 8, $y, $k1);
            if ($k2 === null) {
                $pdf->color(29, 36, 51)->font($k1 === 'Concepto' ? 'B' : 'H', 9.5)->text($L + 80, $y, self::fit($pdf, (string) $v1, $R - $L - 88));
            } else {
                $pdf->text($mid, $y, $k2);
                $pdf->color(29, 36, 51)->font('H', 9.5)->text($L + 80, $y, self::fit($pdf, (string) $v1, $mid - $L - 88))->text($mid + 54, $y, self::fit($pdf, (string) $v2, $R - $mid - 60));
            }
            $y += 17;
        }

        // Ingresos y descuentos, lado a lado
        $y += 22;
        $colW = ($R - $L - 20) / 2;
        $yEnd = $y;
        foreach ([[$L, 'Ingresos', $p['earnings'] ?? [], 'Total bruto', $p['gross'] ?? 0], [$L + $colW + 20, 'Descuentos', $p['deductions_detail'] ?? [], 'Total descuentos', $p['deductions'] ?? 0]]
                 as [$x, $title, $lines, $totLabel, $tot]) {
            $yy = $y;
            $pdf->color(23, 61, 145)->font('B', 10.5)->text($x, $yy, $title);
            $yy += 16;
            $pdf->color(29, 36, 51)->font('H', 9.5);
            if (! $lines) {
                $pdf->color(91, 100, 117)->font('I', 9)->text($x + 4, $yy, 'Sin detalle')->color(29, 36, 51)->font('H', 9.5);
                $yy += 15;
            }
            foreach ($lines as $l) {
                $pdf->text($x + 4, $yy, self::fit($pdf, (string) $l['concept'], $colW - 75))->text($x + $colW - 4, $yy, number_format((float) $l['amount'], 2), 'R');
                $pdf->color(230, 234, 241, false)->lineWidth(0.5)->line($x, $yy + 5, $x + $colW, $yy + 5);
                $yy += 15;
            }
            $pdf->color(51, 51, 51, false)->lineWidth(1)->line($x, $yy - 6, $x + $colW, $yy - 6);
            $pdf->font('B', 10)->text($x + 4, $yy + 7, $totLabel)->text($x + $colW - 4, $yy + 7, number_format((float) $tot, 2), 'R');
            $yEnd = max($yEnd, $yy + 7);
        }

        // Neto
        $y = $yEnd + 34;
        $pdf->color(234, 240, 251)->rect($L, $y - 18, $R - $L, 30, 'F');
        $pdf->color(29, 36, 51)->font('B', 12)->text($L + 12, $y + 1, 'Neto pagado');
        $pdf->color(23, 61, 145)->font('B', 15)->text($R - 12, $y + 2, 'RD$ '.number_format((float) ($p['net'] ?? 0), 2), 'R');
        $y += 30;
        if (! empty($p['notes'])) {
            $pdf->color(91, 100, 117)->font('I', 8.5)->text($L, $y, self::fit($pdf, (string) $p['notes'], $R - $L));
            $y += 14;
        }

        // QR en lugar de firmas
        $y += 16;
        $m = QrCode::matrix(self::qrText($employee, $p));
        $n = count($m);
        $box = 118.0;
        $mod = $box / ($n + 8);
        $pdf->color(255, 255, 255)->rect($L, $y, $box, $box, 'F')->color(0, 0, 0);
        foreach ($m as $r => $row) {
            $run = null;
            foreach ($row as $c => $on) {
                if ($on && $run === null) {
                    $run = $c;
                }
                if ((! $on || $c === $n - 1) && $run !== null) {
                    $end = $on ? $c + 1 : $c;
                    $pdf->rect($L + (4 + $run) * $mod, $y + (4 + $r) * $mod, ($end - $run) * $mod + 0.05, $mod + 0.05, 'F');
                    $run = null;
                }
            }
        }
        $tx = $L + $box + 16;
        $pdf->color(29, 36, 51)->font('B', 11)->text($tx, $y + 30, 'Comprobante electrónico');
        $pdf->color(91, 100, 117)->font('H', 9)->paragraph($tx, $y + 47, $R - $tx,
            'No requiere firma. El código QR contiene los datos del empleado, el monto pagado y el concepto de este comprobante.');

        $pdf->color(138, 150, 168)->font('I', 7.5)->text($L, $pdf->h - 28, 'Portal KN · comprobante generado el '.now()->format('d/m/Y h:i A'));

        return ['name' => self::fileName($employee, $p), 'pdf' => $pdf->output()];
    }

    private static function fit(PdfDocument $pdf, string $text, float $width): string
    {
        if ($pdf->width($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->width($text.'…') > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return $text.'…';
    }

    private static function d(mixed $v): string
    {
        return $v ? Carbon::parse($v)->format('d/m/Y') : '—';
    }
}
