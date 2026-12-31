<?php

namespace App\Domain\Orders\Documents;

/** 2.52 · Resumen del contrato para enviar al cliente (una hoja): su servicio, lo más importante y cómo contactarnos. */
class ContractSummaryPdf extends BrandedPdf
{
    public function make(array $d): array
    {
        $d['doc_title'] = 'Resumen del contrato';
        $this->start($d, 'Resumen del contrato');
        $c = $d['client'];
        $co = $d['company'];
        $p = $d['plan'];
        $b = $d['billing'];
        $y = $this->header('Resumen de su contrato de Internet', 'Bienvenido a '.($co['brand'] ?: $co['legal_name']), [['Contrato', $d['number']], ['Firmado', $d['signature']['at'] ?: $d['date']]]);

        $y = $this->para($y, 'Hola, **'.$c['name'].'**. Gracias por elegirnos. Aquí tiene lo esencial de su contrato. El contrato completo, con sus anexos, es el que usted firmó y puede pedirlo cuando quiera.', 9.6, false) + 6;

        $y = $this->section($y, 'Su servicio');
        $y = $this->table($y, [1.2, 2.2], null, [
            ['Plan', ($p['name'] ?: '—').' · '.$p['down'].' / '.$p['up'].' Mbps (bajada / subida)'],
            ['Mensualidad', self::money($p['price']).' · se paga por adelantado el día '.$b['day']],
            ['Período que cubre cada pago', 'Servicio '.$b['period']],
            ['Dirección del servicio', $c['address'] ?: '—'],
            ['Código de cliente (NIC)', $c['nic'] ?: '—'],
            ['Instalado y activo desde', $d['install']['activated_at'] ?: '—'],
        ], 9);

        $y = $this->section($y, 'Lo más importante');
        $min = (int) $p['min_term'] > 0 && (float) $p['discount'] > 0;
        foreach ([
            ['Pagos', 'Pague a más tardar el día '.$b['day'].'. Si se atrasa '.$b['suspend_days'].' días, el servicio puede suspenderse con aviso previo. La reconexión cuesta '.self::money($p['reconnection']).' y se hace dentro de 24 horas después del pago.'],
            ['Permanencia', $min ? 'Por el descuento recibido, el plazo mínimo es de '.$p['min_term'].' meses. Si cancela antes, solo paga la parte del descuento que falta.' : 'Su contrato no tiene plazo mínimo: puede cancelar cuando quiera, pagando lo pendiente y devolviendo los equipos.'],
            ['Equipos', 'La ONU y el router son de la empresa y están en préstamo. Cuídelos y no los cambie de lugar sin avisarnos; se devuelven al terminar el contrato.'],
            ['Averías', 'Repórtelas por teléfono o WhatsApp y pida su número de reporte. Las fallas de nuestra red se reparan sin costo y el tiempo sin servicio se le acredita en la factura.'],
            ['Primeros 7 días', 'Si el servicio falla en los primeros 7 días hábiles y no lo corregimos en 72 horas, puede cancelar pagando solo lo usado.'],
            ['Cambios de precio', 'Se le avisan con al menos 30 días de anticipación.'],
            ['Reclamaciones', 'Reclame dentro de 3 meses. Respondemos en 15 días si es por la factura y en 7 días en lo demás. Si no queda conforme, puede ir al INDOTEL dentro de 45 días. Mientras reclama una factura, no se le suspende por ese monto.'],
            ['Sus datos', 'Los usamos solo para su servicio, según la Ley 172-13. Avisos por WhatsApp o SMS: '.($d['consent']['notices'] ? 'sí' : 'no').'. Promociones: '.($d['consent']['promos'] ? 'sí' : 'no').'.'],
        ] as [$k, $v]) {
            $y = $this->ensure($y, 30);
            $this->c(self::SKY)->circle(self::L + 3, $y - 3, 2.4);
            $this->pdf->font('B', 9.2);
            $this->c(self::NAVY)->text(self::L + 11, $y, $k);
            $this->pdf->font('H', 9);
            $this->c(self::INK);
            $y = $this->pdf->paragraph(self::L + 110, $y, self::R - self::L - 110, $v, 1.38) + 4;
        }

        $y = $this->ensure($y + 4, 70);
        $this->c(self::SOFT)->rect(self::L, $y, self::R - self::L, 58, 'F');
        $this->c(self::RED)->rect(self::L, $y, 3.5, 58, 'F');
        $this->pdf->font('B', 10);
        $this->c(self::NAVY)->text(self::L + 14, $y + 18, 'Cómo contactarnos');
        $this->pdf->font('H', 9);
        $this->c(self::INK);
        $this->pdf->paragraph(self::L + 14, $y + 33, self::R - self::L - 28, trim(implode(' · ', array_filter([
            $co['phone'] ? 'Teléfono '.$co['phone'] : null, $co['whatsapp'] ? 'WhatsApp '.$co['whatsapp'] : null, $co['email'],
            $co['support_hours'] ? 'Soporte: '.$co['support_hours'] : null, $co['address'] ? 'Oficina: '.$co['address'] : null,
        ]))), 1.38);

        $this->footer(($co['brand'] ?: $co['legal_name']).' · Resumen del contrato '.$d['number'].' · no sustituye el contrato firmado');

        return ['name' => 'resumen-contrato-'.$d['number'].'.pdf', 'pdf' => $this->pdf->output()];
    }
}
