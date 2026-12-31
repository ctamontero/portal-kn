<?php

namespace App\Domain\Orders\Documents;

/**
 * 2.52 · Texto del contrato de servicio de Internet (modelo aprobado el 31/12/2026), con los datos de la empresa,
 * del plan y de la orden ya puestos. Plazos según los reglamentos del INDOTEL 062-17, 033-2020 y 091-2020.
 */
class ContractText
{
    /** @return list<array{0: string, 1: list<string>}> [título, párrafos] */
    public static function clauses(array $d): array
    {
        $co = $d['company'];
        $p = $d['plan'];
        $b = $d['billing'];
        $m = fn ($v) => BrandedPdf::money($v);
        $minTerm = (int) ($p['min_term'] ?? 0);
        $discount = (float) ($p['discount'] ?? 0);

        return [
            ['Primera. Objeto', [
                'LA PRESTADORA dará al CLIENTE el servicio de acceso a Internet en la dirección de instalación, con la tecnología '
                .($d['install']['technology'] ?? 'contratada').' y el plan **'.($p['name'] ?: 'indicado en el Anexo B').'**. El servicio es solo para el inmueble indicado.',
            ]],
            ['Segunda. Plan y velocidad', [
                '1. La velocidad contratada es de **'.$p['down'].' Mbps de bajada y '.$p['up'].' Mbps de subida** (Anexo B).',
                '2. LA PRESTADORA hará su mejor esfuerzo para mantener esa velocidad. Se considera degradación una baja de 10 % o más de la velocidad contratada.',
                '3. La velocidad se mide con una computadora conectada por cable al equipo de LA PRESTADORA. El Wi-Fi, la distancia, las paredes y los equipos del CLIENTE pueden reducir la velocidad que se percibe en cada dispositivo.',
                '4. El plan '.($p['data_limit'] ? 'tiene este límite de datos: '.$p['data_limit'].'.' : 'no tiene límite de consumo de datos.'),
            ]],
            ['Tercera. Instalación', [
                '1. Las partes acordaron la fecha de instalación al contratar. Si la instalación no es técnicamente posible, LA PRESTADORA lo informará al CLIENTE dentro de ese plazo, explicando la razón, y devolverá lo que haya cobrado.',
                '2. La instalación incluye hasta **'.$d['install']['meters_included'].' metros** de cable desde la caja o el punto de acceso más cercano, la colocación de los equipos y la configuración del Wi-Fi. El cable adicional, la canalización y otros trabajos se cotizan antes de hacerlos y solo se hacen si el CLIENTE los aprueba.',
                '3. El costo de instalación es de **'.$m($p['install_cost']).'**'.($discount > 0 ? ', con un descuento de '.$m($discount).' (cláusula Sexta).' : '.'),
                '4. El CLIENTE permite el acceso al personal identificado de LA PRESTADORA para instalar, reparar y retirar equipos. Si el inmueble es alquilado, el CLIENTE garantiza que tiene la autorización del propietario.',
                '5. La facturación empieza el día en que el servicio queda instalado y activo: **'.($d['install']['activated_at'] ?: 'según el Anexo A').'**'.(str_ends_with((string) $d['install']['activated_at'], '.') ? '' : '.'),
            ]],
            ['Cuarta. Equipos', [
                '1. Los equipos que entrega LA PRESTADORA (ONU, router u otros) se dan en préstamo (comodato) y siguen siendo de su propiedad. Se detallan, con serie y estado, en el acta del Anexo A, firmada aparte.',
                '2. El CLIENTE los cuida, no los abre, no les cambia la configuración ni los traslada a otro lugar sin autorización. Responde por pérdida, robo o daño causado por mal uso, según el valor indicado en el Anexo A. No responde por el desgaste normal ni por fallas de fábrica.',
                '3. El CLIENTE puede usar su propio router si está homologado y es compatible. En ese caso, LA PRESTADORA responde solo por el servicio hasta su equipo.',
                '4. Al terminar el contrato, el CLIENTE devuelve los equipos o permite que se retiren dentro de los 15 días calendario siguientes. Si no los devuelve, se le cobra su valor según el Anexo A.',
                '5. '.((float) ($p['deposit'] ?? 0) > 0
                    ? 'El CLIENTE deja un depósito de '.$m($p['deposit']).', que se devolverá dentro de los 15 días calendario siguientes al fin del contrato, una vez pagado lo pendiente.'
                    : 'No se cobra depósito. Si en el futuro se pidiera, no pasará de una mensualidad y se devolverá dentro de los 15 días calendario siguientes al fin del contrato.'),
            ]],
            ['Quinta. Precio, facturación y pago', [
                '1. El CLIENTE paga la mensualidad de **'.$m($p['price']).'** por adelantado, a más tardar el **día '.$b['day'].'** de cada mes. Cada pago cubre el servicio **'.$b['period'].'**.',
                '2. Puede pagar en la oficina, por transferencia o por los medios que LA PRESTADORA publique. Debe pagar aunque no reciba la factura física; puede pedirla por WhatsApp o correo.',
                '3. La factura indica el período, la fecha de corte, los cargos, las consecuencias del atraso y cómo reclamar.',
                '4. LA PRESTADORA solo cobra servicios que el CLIENTE haya pedido expresamente.',
                '5. Todo cambio de precio se comunica al CLIENTE por lo menos 30 días calendario antes de aplicarse. Si el CLIENTE tiene un plazo mínimo vigente, puede mantener las condiciones originales hasta que termine o, si no es posible, cancelar sin penalidad.',
            ]],
            ['Sexta. Plazo y permanencia', array_values(array_filter([
                '1. El contrato es por tiempo indefinido'.($minTerm > 0 && $discount > 0 ? '.' : ' y **no tiene plazo mínimo**.'),
                $minTerm > 0 && $discount > 0
                    ? '2. Por el descuento de '.$m($discount).' en la instalación o en los equipos, el plazo mínimo es de **'.$minTerm.' meses**. Si el CLIENTE cancela antes, paga solo la parte del descuento que falta por amortizar ('.$m($discount / $minTerm).' por cada mes que falte). Nunca pagará más que ese saldo.'
                    : '2. Solo habría plazo mínimo si el CLIENTE recibiera un descuento en la instalación o en los equipos, escrito en el Anexo B.',
                '3. El plazo mínimo no se alarga por atrasos en el pago, promociones, cambios de plan ni traslados.',
                '4. Si el CLIENTE se muda dentro de la zona y LA PRESTADORA no puede darle un servicio equivalente en la nueva dirección, puede cancelar sin penalidad.',
            ]))],
            ['Séptima. Averías, mantenimiento y créditos', [
                '1. El CLIENTE reporta las averías por teléfono, WhatsApp o en la oficina y recibe un número de reporte.',
                '2. LA PRESTADORA repara sin costo las fallas de su red y de sus equipos. Las fallas causadas por el CLIENTE, por sus equipos o por mal uso se cotizan antes de repararlas.',
                '3. Si el servicio se interrumpe o se degrada por causas que no son del CLIENTE ni de fuerza mayor, LA PRESTADORA le acredita la parte proporcional: mensualidad × horas sin servicio ÷ 720. Una degradación da derecho a crédito si sigue sin resolverse 6 horas laborables después del reporte. El crédito se aplica dentro de los 45 días calendario siguientes.',
                '4. Los trabajos programados se avisan por lo menos 48 horas antes. Si no se avisan, se acredita todo el tiempo sin servicio.',
            ]],
            ['Octava. Primeros 7 días', [
                'Si el servicio falla en los primeros 7 días hábiles y el CLIENTE lo reporta en ese plazo, LA PRESTADORA tiene 72 horas para corregirlo. Si no lo corrige, el CLIENTE puede cancelar pagando solo el servicio usado, sin otros cargos.',
            ]],
            ['Novena. Obligaciones del CLIENTE', [
                '1. Pagar a tiempo y avisar los cambios de teléfono, correo o dirección.',
                '2. Usar el servicio de forma lícita. No revenderlo ni compartirlo con otros inmuebles.',
                '3. No manipular la red, las cajas ni el cableado de LA PRESTADORA.',
                '4. Permitir el acceso para reparar, revisar o retirar equipos, en horario acordado.',
            ]],
            ['Décima. Suspensión', [
                '1. Si el CLIENTE no paga montos que no estén en reclamación, LA PRESTADORA puede suspender el servicio **'.$b['suspend_days'].' días** después del vencimiento, avisándole antes por WhatsApp, SMS o correo.',
                '2. El servicio se restablece dentro de las 24 horas siguientes al pago. La reconexión cuesta **'.$m($p['reconnection']).'**.',
                '3. No se suspende el servicio por montos que estén en reclamación ni por deudas de equipos financiados.',
                '4. El CLIENTE puede pedir la suspensión temporal de su servicio hasta 3 ciclos de facturación al año, de al menos un ciclo cada vez. Durante ella solo paga un cargo fijo de '.$m($p['temp_fee']).' por ciclo.',
            ]],
            ['Undécima. Terminación', [
                '1. El CLIENTE puede cancelar en cualquier momento, en persona o por escrito. Paga lo pendiente, la penalidad de la cláusula Sexta si aplica, y devuelve los equipos.',
                '2. LA PRESTADORA puede terminar el contrato por falta grave del CLIENTE, por uso ilícito, por imposibilidad técnica demostrada o por '.$b['terminate_months'].' meses de atraso, con aviso previo por escrito.',
                '3. La cancelación la pide el titular del contrato o una persona autorizada por escrito.',
            ]],
            ['Duodécima. Reclamaciones', [
                '1. El CLIENTE puede reclamar a LA PRESTADORA dentro de los 3 meses siguientes al hecho o, si es por la factura, a la fecha límite de pago. Recibe un número de reclamación.',
                '2. LA PRESTADORA responde en 15 días calendario si es por facturación y en 7 días calendario en los demás casos.',
                '3. Mientras se resuelve una reclamación de facturación, el CLIENTE no tiene que pagar el monto reclamado y no se le suspende el servicio por esa causa. Sí paga lo que no reclamó y el servicio que siga usando.',
                '4. Si no está conforme con la respuesta, o si no la recibe, puede presentar un Recurso de Queja ante el INDOTEL dentro de los 45 días calendario siguientes al plazo de respuesta'.($co['indotel'] ? ' ('.$co['indotel'].').' : '.'),
            ]],
            ['Decimotercera. Datos personales', [
                '1. LA PRESTADORA usa los datos del CLIENTE solo para dar el servicio, facturar, dar soporte y avisarle sobre su cuenta, según la Ley 172-13.',
                '2. Los guarda en confidencia y solo los entrega por orden escrita de una autoridad competente. No reporta deudas a burós de crédito mientras haya una reclamación pendiente sobre ellas.',
                '3. Las fotos de la instalación, las lecturas de señal y la firma del CLIENTE se guardan como evidencia del trabajo.',
                '4. El CLIENTE puede pedir acceso, corrección o eliminación de sus datos, salvo los que la ley obligue a conservar.',
                '5. Avisos de servicio por WhatsApp, SMS y correo: **'.($d['consent']['notices'] ? 'Sí autoriza' : 'No autoriza').'**. Promociones: **'.($d['consent']['promos'] ? 'Sí autoriza' : 'No autoriza').'**.',
            ]],
            ['Decimocuarta. Comunicaciones y ley aplicable', [
                '1. Las comunicaciones válidas son las enviadas a los teléfonos, WhatsApp y correos de este contrato.',
                '2. Este contrato se rige por las leyes de la República Dominicana, en especial la Ley 153-98 y los reglamentos del INDOTEL. Las controversias se tratan primero según el procedimiento de la cláusula Duodécima.',
                '3. Si una cláusula resulta nula, las demás siguen vigentes.',
            ]],
        ];
    }
}
