<?php

namespace App\Domain\Orders;

use App\Models\WorkOrder;
use App\Support\Pdf\PdfDocument;
use Illuminate\Support\Facades\Storage;

/**
 * 2.32 · Constancia de servicio (A4): datos de la orden y del cliente, técnico y tiempos, qué se hizo,
 * hasta 6 fotos de evidencia y la firma del cliente (o el motivo por el que no firmó).
 */
class ServiceReceiptPdf
{
    private const L = 40;

    private const R = 555.28;

    private PdfDocument $pdf;

    /** @return array{name: string, pdf: string} */
    public function make(WorkOrder $o): array
    {
        $o->loadMissing(['type', 'technician', 'evidence']);
        $this->pdf = $pdf = new PdfDocument('Constancia de servicio '.$o->code);
        $pdf->addPage();
        $y = $this->header($o);

        $y = $this->section($y, 'Cliente');
        $y = $this->rows($y, [
            ['Nombre', $o->client_name ?? '—'], ['NIC', $o->nic ?? '—'],
            ['Dirección', trim(implode(' · ', array_filter([$o->address, $o->location_reference, $o->zone]))) ?: '—'],
            ['Plan', $o->plan_name ?? '—'],
        ]);
        $y = $this->section($y + 6, 'Servicio');
        $y = $this->rows($y, [
            ['Tipo', $o->type?->name ?? '—'], ['Trabajo', $o->title ?? '—'],
            ['Técnico', $o->technician?->fullName() ?? '—'],
            ['En camino', $o->en_route_at?->format('d/m/Y h:i A') ?? '—'],
            ['Inicio del trabajo', $o->started_at?->format('d/m/Y h:i A') ?? '—'],
            ['Terminado', $o->completed_at?->format('d/m/Y h:i A') ?? '—'],
        ]);
        $y = $this->section($y + 6, 'Qué se hizo');
        $pdf->font('H', 9.5)->color(29, 36, 51);
        $y = $pdf->paragraph(self::L, $y, self::R - self::L, str_replace('*', '', (string) ($o->resolution ?: 'Sin descripción todavía.')), 1.4) + 8;

        // fotos (solo JPEG: el generador no lee otros formatos)
        $photos = $o->evidence->filter(fn ($e) => $e->mime === 'image/jpeg' && Storage::disk('local')->exists($e->path))->take(6)->values();
        if ($photos->isNotEmpty()) {
            $y = $this->ensure($y, 150);
            $y = $this->section($y, 'Evidencias');
            $cw = (self::R - self::L - 2 * 10) / 3;
            foreach ($photos as $i => $e) {
                if ($i > 0 && $i % 3 === 0) {
                    $y += 130;
                    $y = $this->ensure($y, 130);
                }
                $path = Storage::disk('local')->path($e->path);
                $info = @getimagesize($path);
                if ($info && $info[0] > 0) {
                    $w = $cw;
                    $h = $w * $info[1] / $info[0];
                    if ($h > 120) {
                        $h = 120;
                        $w = $h * $info[0] / $info[1];
                    }
                    $pdf->jpeg($path, self::L + ($i % 3) * ($cw + 10) + ($cw - $w) / 2, $y, $w, $h);
                }
            }
            $y += 132;
        }

        // firma
        $y = $this->ensure($y, 150);
        $y = $this->section($y, 'Conformidad del cliente');
        $sig = $o->signature_path && Storage::disk('local')->exists($o->signature_path) ? Storage::disk('local')->path($o->signature_path) : null;
        if ($sig) {
            $info = @getimagesize($sig);
            if ($info && $info[2] === IMAGETYPE_JPEG) {
                $w = 220;
                $h = min(90, $w * $info[1] / $info[0]);
                $pdf->jpeg($sig, self::L, $y, $h * $info[0] / $info[1], $h);
            }
            $y += 96;
            $pdf->color(29, 36, 51, false)->lineWidth(0.7)->line(self::L, $y, self::L + 240, $y);
            $pdf->font('B', 10)->color(29, 36, 51)->text(self::L, $y + 14, (string) $o->signer_name);
            $pdf->font('H', 8.5)->color(91, 100, 117)->text(self::L, $y + 26, 'Firmó el '.$o->signed_at?->format('d/m/Y h:i A'));
            $y += 40;
        } elseif ($o->client_absent_reason) {
            $pdf->font('B', 9.5)->color(161, 92, 0)->text(self::L, $y + 4, 'Cliente no presente: sin firma.');
            $pdf->font('H', 9)->color(29, 36, 51);
            $y = $pdf->paragraph(self::L, $y + 16, self::R - self::L, 'Motivo: '.str_replace('*', '', $o->client_absent_reason), 1.4);
            $pdf->font('H', 8.5)->color(91, 100, 117)->text(self::L, $y + 4, $o->no_signature_approved_at
                ? 'Aprobado por la oficina el '.$o->no_signature_approved_at->format('d/m/Y h:i A') : 'Pendiente de aprobación por la oficina.');
            $y += 18;
        } else {
            $pdf->font('I', 9.5)->color(91, 100, 117)->text(self::L, $y + 4, 'Sin firma del cliente.');
            $y += 18;
        }

        $n = $pdf->pageCount();
        $pdf->font('I', 7.5)->color(138, 146, 163)->text(self::L, $pdf->h - 26, 'Portal KN · Constancia de servicio '.$o->code
            .' · generada el '.now()->format('d/m/Y H:i').($n > 1 ? ' · '.$n.' hojas' : ''));

        return ['name' => 'constancia-'.$o->code.'.pdf', 'pdf' => $pdf->output()];
    }

    private function header(WorkOrder $o): float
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
        $pdf->color(29, 36, 51)->font('B', 16)->text(self::L, 110, 'Constancia de servicio');
        $pdf->font('H', 9.5)->color(91, 100, 117)->text(self::L, 125, 'Orden '.$o->code.($o->domisp_order_id ? ' · Ticket DomISP #'.$o->domisp_order_id : ''));
        $pdf->text(self::R, 110, 'Estado: '.$o->statusLabel(), 'R');
        $pdf->color(29, 36, 51);

        return 148;
    }

    private function section(float $y, string $title): float
    {
        $this->pdf->color(23, 61, 145)->font('B', 10.5)->text(self::L, $y, $title)->color(29, 36, 51);
        $this->pdf->color(200, 206, 220, false)->lineWidth(0.6)->line(self::L, $y + 5, self::R, $y + 5);

        return $y + 18;
    }

    /** @param list<array{0: string, 1: string}> $rows */
    private function rows(float $y, array $rows): float
    {
        foreach ($rows as [$k, $v]) {
            $this->pdf->font('H', 9)->color(91, 100, 117)->text(self::L, $y, $k);
            $this->pdf->font('H', 9.5)->color(29, 36, 51);
            $y = $this->pdf->paragraph(self::L + 110, $y, self::R - self::L - 110, str_replace("*", "", $v), 1.35) + 2;
        }

        return $y;
    }

    private function ensure(float $y, float $need): float
    {
        if ($y + $need > $this->pdf->h - 50) {
            $this->pdf->addPage();

            return 60;
        }

        return $y;
    }
}
