<?php

namespace App\Domain\SelfService;

use App\Models\LeaveRequest;
use App\Support\Pdf\PdfDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 2.16 · Cartas de vacaciones en PDF: la solicitud del empleado (dirigida a la gerencia) y la respuesta de
 * Recursos Humanos — aprobación, aprobación de vacaciones diferidas (otras fechas) o denegación.
 * Se generan al descargarlas con los datos vigentes de la solicitud.
 */
class LeaveLetters
{
    public const TITLES = ['solicitud' => 'Solicitud de vacaciones', 'aprobacion' => 'Aprobación de vacaciones',
        'diferida' => 'Aprobación de vacaciones diferidas', 'denegacion' => 'Denegación de vacaciones'];

    /** @return array{name: string, pdf: string} */
    public function make(LeaveRequest $leave, string $kind): array
    {
        $leave->loadMissing(['employee', 'decider']);
        $e = $leave->employee;
        $company = (string) config('portalkn.company.name');
        $title = self::TITLES[$kind];
        $pdf = new PdfDocument($title.' · '.$e->fullName());
        $pdf->addPage();
        $L = 72;
        $W = $pdf->w - 2 * $L;

        // encabezado
        $pdf->jpeg(resource_path('pdf-logo.jpg'), $L, 40, 120);
        $pdf->font('B', 10)->color(23, 61, 145)->text($pdf->w - $L, 56, $company, 'R');
        $pdf->font('H', 8.5)->color(90, 90, 90);
        $y = 70;
        foreach (array_filter([config('portalkn.company.brand'), config('portalkn.company.rnc') ? 'RNC '.config('portalkn.company.rnc') : null,
            config('portalkn.company.address'), config('portalkn.company.phone')]) as $line) {
            $pdf->text($pdf->w - $L, $y, $line, 'R');
            $y += 11;
        }
        $pdf->color(23, 61, 145, false)->lineWidth(1.2)->line($L, 112, $pdf->w - $L, 112);
        $pdf->color(0, 0, 0)->color(0, 0, 0, false);

        $date = $kind === 'solicitud' ? $leave->created_at : ($leave->decided_at ?? now());
        $city = config('portalkn.company.city');
        $pdf->font('H', 11)->text($pdf->w - $L, 150, ($city ? $city.', ' : '').self::longDate($date), 'R');

        $y = 190;
        if ($kind === 'solicitud') {
            $pdf->font('B', 11)->text($L, $y, 'Señores');
            $pdf->text($L, $y + 15, 'Gerencia');
            $pdf->text($L, $y + 30, $company);
            $pdf->font('H', 11)->text($L, $y + 45, 'Su despacho.');
        } else {
            $pdf->font('B', 11)->text($L, $y, 'Señor(a)');
            $pdf->text($L, $y + 15, $e->fullName());
            $pdf->font('H', 11)->text($L, $y + 30, trim(($e->position_title ?: 'Colaborador(a)').($e->department ? ' · '.$e->department : '')));
            $pdf->text($L, $y + 45, 'Presente.');
        }
        $y += 80;
        $pdf->font('B', 12)->text($L, $y, 'Asunto: '.$title);
        $y += 26;

        // datos del empleado
        $rows = [['Empleado', $e->fullName()], ['Cédula', $e->document_number ?: '—'], ['Código', $e->code ?: '—'],
            ['Puesto', $e->position_title ?: '—'], ['Área', $e->department ?: '—'], ['Fecha de ingreso', $e->hire_date?->format('d/m/Y') ?? '—']];
        if ($leave->earned_from && $leave->earned_to) {
            $rows[] = ['Año trabajado', 'del '.$leave->earned_from->format('d/m/Y').' al '.$leave->earned_to->format('d/m/Y')];
        }
        $pdf->color(244, 246, 250)->rect($L, $y - 12, $W, count($rows) * 16 + 8, 'F')->color(0, 0, 0);
        foreach ($rows as [$k, $v]) {
            $pdf->font('B', 10)->text($L + 10, $y, $k.':');
            $pdf->font('H', 10)->text($L + 130, $y, (string) $v);
            $y += 16;
        }
        $y += 22;

        $pdf->font('H', 11);
        $text = $this->body($leave, $kind);
        $y = $pdf->paragraph($L, $y, $W, $text, 1.55, true);

        // despedida, separada del texto y de la firma
        $y += 22;
        $pdf->font('H', 11)->text($L, $y, 'Atentamente,');
        $y += 70;
        $pdf->lineWidth(0.6)->line($L, $y, $L + 230, $y);
        if ($kind === 'solicitud') {
            $pdf->font('B', 11)->text($L, $y + 16, $e->fullName());
            $pdf->font('H', 10)->text($L, $y + 30, $e->position_title ?: 'Colaborador(a)');
        } else {
            $pdf->font('B', 11)->text($L, $y + 16, 'Gerencia de Recursos Humanos');
            $pdf->font('H', 10)->text($L, $y + 30, 'Soluciones Liven');
            $rx = $pdf->w - $L - 200;
            $pdf->font('B', 10)->text($rx, $y - 30, 'Recibido por el empleado:');
            $pdf->line($rx, $y, $pdf->w - $L, $y);
            $pdf->font('H', 8.5)->text($rx, $y + 14, 'Firma y fecha');
        }

        // pie
        $pdf->font('I', 8)->color(120, 120, 120)->text($L, $pdf->h - 36, "Portal KN · Solicitud núm. {$leave->id} · generado el ".now()->format('d/m/Y H:i'));

        $name = Str::slug($title).'-'.Str::slug($e->fullName()).'-'.$leave->id.'.pdf';

        return ['name' => $name, 'pdf' => $pdf->output()];
    }

    /** 2.17 · Texto de la carta (con **negritas** y párrafos separados por línea en blanco), para el PDF y la vista web. */
    public function body(LeaveRequest $leave, string $kind): string
    {
        $leave->loadMissing('employee');
        $e = $leave->employee;
        $returns = $this->returnDate($leave);
        $askedStart = $leave->requested_start_date ?? $leave->start_date;
        $askedDays = $leave->requested_days ?? $leave->days;
        return match ($kind) {
            'solicitud' => "Por medio de la presente, yo, **{$e->fullName()}**, quien ocupa el puesto de **".($e->position_title ?: 'colaborador(a)')."**, "
                .'solicito formalmente el disfrute de mis vacaciones'.($leave->earned_from ? ' correspondientes al año trabajado del '.$leave->earned_from->format('d/m/Y').' al '.$leave->earned_to->format('d/m/Y') : '')
                .", por **{$askedDays} días laborables**, a partir del **".self::longDate($askedStart).'**.'
                .($leave->reason && ! Str::of($leave->reason)->lower()->startsWith('solicitud de vacaciones') ? "\n\nMotivo u observación: ".$leave->reason : '')
                ."\n\nAgradeciendo de antemano la atención a la presente, quedo a su disposición.",
            'aprobacion' => 'Por este medio le comunicamos que su solicitud de vacaciones de fecha '.self::longDate($leave->created_at).' ha sido **APROBADA** en la fecha solicitada: '
                ."**{$leave->days} días laborables**, a partir del **".self::longDate($leave->start_date).'** y hasta el '.self::longDate($leave->end_date).'.'
                .($returns ? "\n\nDeberá reintegrarse a sus labores el **".self::longDate($returns).'**.' : '')
                ."\n\nLe deseamos un merecido descanso.",
            'diferida' => 'Por este medio le comunicamos que su solicitud de vacaciones de fecha '.self::longDate($leave->created_at).', para disfrutarlas a partir del '
                .self::longDate($askedStart).', ha sido **APROBADA PARA UNA FECHA DISTINTA** a la solicitada, por necesidades del servicio: '
                .'**'.$leave->days.' días laborables**, a partir del **'.self::longDate($leave->start_date).'** y hasta el '.self::longDate($leave->end_date).'.'
                .($returns ? "\n\nDeberá reintegrarse a sus labores el **".self::longDate($returns).'**.' : '')
                .($leave->decision_note ? "\n\nObservación: ".$leave->decision_note : '')
                ."\n\nAgradecemos su comprensión.",
            'denegacion' => 'Por este medio le comunicamos que su solicitud de vacaciones de fecha '.self::longDate($leave->created_at)
                .', para disfrutarlas a partir del '.self::longDate($askedStart).', **no ha sido concedida** en la fecha solicitada.'
                .($leave->decision_note ? "\n\nMotivo: ".$leave->decision_note : '')
                ."\n\nSu derecho a vacaciones se mantiene; puede presentar una nueva solicitud para otra fecha, la cual será evaluada.",
        };
    }

    /** 2.17 · El mismo texto en HTML seguro: párrafos y negritas. */
    public function html(LeaveRequest $leave, string $kind): string
    {
        $out = [];
        foreach (preg_split('/\n{2,}/', $this->body($leave, $kind)) as $p) {
            $out[] = '<p>'.preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', e(trim($p))).'</p>';
        }

        return implode('', $out);
    }


    /** Primer día laborable después de terminar las vacaciones. */
    public function returnDate(LeaveRequest $leave): ?Carbon
    {
        $d = $leave->end_date->copy()->addDay();
        for ($i = 0; $i < 30; $i++, $d->addDay()) {
            if (LeaveService::isWorkday($leave->employee, $d)) {
                return $d;
            }
        }

        return null;
    }

    public static function longDate(?Carbon $d): string
    {
        return $d ? $d->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y') : '—';
    }
}
