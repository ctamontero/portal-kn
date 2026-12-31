<?php

namespace App\Domain\Orders\Documents;

/** 2.52 · Hoja de servicio técnico (soporte): la falla, el diagnóstico, lo que se hizo, las mediciones y la firma del cliente. */
class SupportSheetPdf extends BrandedPdf
{
    public function make(array $d): array
    {
        $d['doc_title'] = 'Hoja de servicio técnico';
        $this->start($d, 'Hoja de servicio técnico');
        $c = $d['client'];
        $co = $d['company'];
        $s = $d['support'];
        $y = $this->header('Hoja de servicio técnico', ($d['type_name'] ?: 'Soporte').' · Orden '.$d['order_code'].($d['ticket'] ? ' · Ticket DomISP #'.$d['ticket'] : ''), [
            ['Hoja', $d['number']], ['Fecha', $d['date']],
        ]);

        $y = $this->section($y, 'Cliente y servicio');
        $y = $this->table($y, [1, 1.6, 0.9, 1.4], null, [
            ['Cliente', $c['name'], 'NIC', $c['nic'] ?: '—'],
            ['Dirección', $c['address'] ?: '—', 'Teléfono', $c['phone'] ?: '—'],
            ['Plan', $d['plan']['name'] ?: '—', 'Técnico', $d['technician'] ?: '—'],
            ['Llegada', $s['started'] ?: '—', 'Terminado', $s['finished'] ?: '—'],
        ], 8.8, [0, 2]);

        foreach ([['Falla reportada', $s['problem']], ['Diagnóstico', $s['diagnosis']], ['Trabajo realizado', $s['work_done']]] as [$t, $v]) {
            $y = $this->section($y, $t);
            $y = $this->para($y, $v !== '' ? $v : '—', 9.3, false) + 6;
        }

        $y = $this->section($y, 'Mediciones y materiales');
        $y = $this->table($y, [1.3, 2], null, [
            ['Potencia óptica (dBm)', $s['power'] !== '' ? $s['power'].' dBm' : '—'],
            ['Prueba de velocidad por cable', $s['speed_down'] !== '' ? $s['speed_down'].' Mbps bajada / '.$s['speed_up'].' Mbps subida' : '—'],
            ['Equipos o materiales cambiados', $s['replaced'] ?: 'Ninguno'],
            ['Resultado', $s['result']],
            ['Costo para el cliente', $s['cost'] !== '' && (float) $s['cost'] > 0 ? self::money($s['cost']).' (aprobado por el cliente)' : 'Sin costo'],
        ], 9);
        if ($s['notes'] !== '') {
            $y = $this->para($y, '**Observaciones:** '.$s['notes'], 9, false) + 6;
        }

        $y = $this->ensure($y, 150);
        $y = $this->section($y, 'Conformidad del cliente');
        $y = $this->para($y, 'Con su firma, el cliente confirma que el técnico visitó el lugar y realizó el trabajo descrito. Si la falla vuelve, puede reportarla con el número de esta hoja; si no está conforme, puede reclamar dentro de 3 meses y, después, ante el INDOTEL.', 8.8) + 6;
        $sig = $d['signature'];
        if ($sig['path']) {
            $this->signature(self::L, $y, $sig['path'], $sig['name'], 'Cliente'.($sig['at'] ? ' · firmó el '.$sig['at'] : ''));
        } elseif ($sig['absent']) {
            $this->pdf->font('B', 9.5);
            $this->c(self::RED)->text(self::L, $y + 10, 'Cliente no presente: sin firma.');
            $this->pdf->font('H', 9);
            $this->c(self::INK);
            $this->pdf->paragraph(self::L, $y + 24, 250, 'Motivo: '.$sig['absent'], 1.35);
        } else {
            $this->signature(self::L, $y, null, '', 'Cliente · pendiente de firma');
        }
        $this->signature(self::L + 275, $y, null, $d['technician'] ?: '', 'Técnico de '.($co['brand'] ?: $co['legal_name']), 236);

        $this->footer(($co['brand'] ?: $co['legal_name']).' · Hoja de servicio '.$d['number'].' · Orden '.$d['order_code']);

        return ['name' => 'hoja-servicio-'.$d['number'].'.pdf', 'pdf' => $this->pdf->output()];
    }
}
