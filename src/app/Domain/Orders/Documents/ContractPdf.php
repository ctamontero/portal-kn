<?php

namespace App\Domain\Orders\Documents;

/** 2.52 · Contrato de servicio de Internet completo: partes, 14 cláusulas, Anexo A (instalación y equipos), Anexo B y firmas. */
class ContractPdf extends BrandedPdf
{
    public function make(array $d): array
    {
        $d['doc_title'] = 'Contrato de servicio';
        $this->start($d, 'Contrato de servicio');
        $c = $d['client'];
        $co = $d['company'];
        $y = $this->header('Contrato de prestación del servicio de acceso a Internet', 'Contrato de adhesión · Residencial y comercial · Fibra óptica y radioenlace', [
            ['Contrato', $d['number']], ['Fecha', $d['date']], ['Cliente (NIC)', $c['nic'] ?: '—'],
        ]);

        $y = $this->section($y, 'Las partes');
        $y = $this->para($y, '**LA PRESTADORA:** **'.$co['legal_name'].'**'.($co['brand'] ? ', que opera con la marca comercial **'.$co['brand'].'**' : '')
            .', sociedad organizada según las leyes de la República Dominicana'.($co['rnc'] ? ', RNC '.$co['rnc'] : '')
            .($co['address'] ? ', con domicilio en '.$co['address'] : '').'. La representa '.($co['representative'] ?: '[representante]')
            .($co['representative_title'] ? ', en calidad de '.$co['representative_title'] : '').'.') + 4;
        $y = $this->para($y, '**EL CLIENTE:**', 9.3, false);
        $y = $this->table($y - 4, [1, 2.2], null, [
            ['Nombre o razón social', $c['name']],
            ['Cédula, pasaporte o RNC', $c['id_number'] ?: '—'],
            ['Teléfono y WhatsApp', trim(implode(' · ', array_filter([$c['phone'], $c['phone_alt'] ? 'alterno '.$c['phone_alt'] : null]))) ?: '—'],
            ['Correo electrónico', $c['email'] ?: '—'],
            ['Dirección de instalación', $c['address'] ?: '—'],
            ['Referencia y coordenadas', trim(implode(' · ', array_filter([$c['reference'], $c['coords']]))) ?: '—'],
            ['Tipo de cliente', $c['type']],
            ['Inmueble', $c['property']],
        ]);
        $y = $this->para($y, 'Las partes acuerdan este contrato de adhesión, que se rige por las cláusulas siguientes y por la normativa del Instituto Dominicano de las Telecomunicaciones (INDOTEL).') + 6;

        $y = $this->section($y, 'Cláusulas');
        foreach (ContractText::clauses($d) as [$title, $paras]) {
            $y = $this->ensure($y, 70);
            $this->pdf->font('B', 9.8);
            $this->c(self::BLUE)->text(self::L, $y, $title);
            $y += 14;
            foreach ($paras as $p) {
                $y = $this->para($y, $p, 9) + 1;
            }
            $y += 6;
        }

        // Anexo A
        $i = $d['install'];
        $y = $this->section($y + 4, 'Anexo A. Acta de instalación y entrega de equipos en comodato');
        $y = $this->para($y, 'Orden '.$d['order_code'].($d['ticket'] ? ' · Ticket DomISP #'.$d['ticket'] : '').' · Activación: '.($i['activated_at'] ?: '—')
            .' · Técnico: '.($d['technician'] ?: '—'), 8.8, false, self::MUTED) + 2;
        $y = $this->table($y, [1.3, 2], ['Dato técnico', 'Detalle'], [
            ['Tecnología', $i['technology'] ?: '—'],
            ['Caja NAP o punto de acceso y puerto', trim(($i['nap'] ?: '—').($i['port'] ? ' · puerto '.$i['port'] : ''))],
            ['Metros de cable instalados', $i['meters'] !== '' ? $i['meters'].' m' : '—'],
            ['Potencia óptica (dBm)', $i['power'] !== '' ? $i['power'].' dBm' : '—'],
            ['Prueba de velocidad por cable', $i['speed_down'] !== '' ? $i['speed_down'].' Mbps bajada / '.$i['speed_up'].' Mbps subida' : '—'],
            ['Nombre de la red Wi-Fi', $i['wifi'] ?: '—'],
            ['Trabajos adicionales aprobados', $i['extra_work'] ?: 'Ninguno'],
        ]);
        $eq = array_map(fn ($e) => [$e['type'], $e['model'] ?: '—', $e['serial'] ?: '—', $e['state'] ?: '—', $e['value'] !== '' && $e['value'] !== null ? self::money($e['value']) : '—'], $d['equipment']);
        $y = $this->table($y, [1, 1.4, 1.5, 1, 1.1], ['Equipo', 'Marca y modelo', 'Serie o MAC', 'Estado', 'Reposición'], $eq ?: [['—', '—', '—', '—', '—']]);
        $y = $this->para($y, 'El CLIENTE declara que recibió los equipos en el estado indicado, que el servicio quedó funcionando y que se le explicó su uso, su cuidado y cómo reportar averías. Se obliga a devolverlos al terminar el contrato, según la cláusula Cuarta.', 8.8) + 6;

        // Anexo B
        $p = $d['plan'];
        $b = $d['billing'];
        $y = $this->section($y, 'Anexo B. Plan contratado y tarifas (hoja resumen)');
        $y = $this->table($y, [1.3, 2], ['Concepto', 'Detalle'], [
            ['Plan', $p['name'] ?: '—'],
            ['Velocidad contratada', $p['down'].' Mbps de bajada / '.$p['up'].' Mbps de subida'],
            ['Límite de datos', $p['data_limit'] ?: 'Sin límite'],
            ['Mensualidad', self::money($p['price']).' (impuestos incluidos)'],
            ['Día de pago y período que cubre', 'Día '.$b['day'].' de cada mes · servicio '.$b['period']],
            ['Costo de instalación', self::money($p['install_cost'])],
            ['Descuento y plazo mínimo', (float) $p['discount'] > 0 && (int) $p['min_term'] > 0 ? self::money($p['discount']).' · '.$p['min_term'].' meses' : 'Ninguno · sin plazo mínimo'],
            ['Depósito', (float) $p['deposit'] > 0 ? self::money($p['deposit']) : 'No aplica'],
            ['Cargo por reconexión', self::money($p['reconnection'])],
            ['Atraso antes de suspender', $b['suspend_days'].' días, con aviso previo'],
            ['Horario de soporte técnico', $co['support_hours'] ?: '—'],
            ['Canales de reporte y reclamación', trim(implode(' · ', array_filter([$co['phone'] ? 'Tel. '.$co['phone'] : null, $co['whatsapp'] ? 'WhatsApp '.$co['whatsapp'] : null, $co['email'], $co['address'] ? 'Oficina: '.$co['address'] : null])))],
        ]);

        // Firmas
        $y = $this->ensure($y, 175);
        $y = $this->section($y, 'Firmas');
        $y = $this->para($y, 'Leído y aceptado en '.($co['city'] ?: '—').', el '.$d['date'].', en dos ejemplares de igual valor, uno para cada parte. El CLIENTE declara que recibió su copia de este contrato y de sus anexos, y que se le explicaron sus derechos y los canales de reclamación.', 8.8) + 6;
        $s = $d['signature'];
        $this->signature(self::L, $y, $s['path'], $s['name'] ?: $c['name'], 'EL CLIENTE'.($c['id_number'] ? ' · Céd. '.$c['id_number'] : '').($s['at'] ? ' · firmó el '.$s['at'] : ''));
        $this->signature(self::L + 275, $y, null, $co['representative'] ?: $co['legal_name'], 'Por LA PRESTADORA'.($co['representative_title'] ? ' · '.$co['representative_title'] : ''), 236);
        if (! $s['path']) {
            $this->pdf->font('I', 8);
            $this->c(self::RED)->text(self::L, $y + 50, 'Pendiente de firma del cliente');
        }

        $this->footer(($co['brand'] ?: $co['legal_name']).' · Contrato de servicio '.$d['number'].' · Orden '.$d['order_code']);

        return ['name' => 'contrato-'.$d['number'].'.pdf', 'pdf' => $this->pdf->output()];
    }
}
