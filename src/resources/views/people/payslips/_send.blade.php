{{-- 2.39 · Botón «Enviar por correo» de un comprobante. $employee, $source (sicf|anterior), $ref, $email, $mailReady, $small --}}
@if (! $mailReady)
    <span class="btn ghost {{ ($small ?? false) ? 'sm' : '' }}" style="opacity:.55;cursor:not-allowed" title="Configure el servidor en Configuraciones → Correo electrónico">✉ Enviar</span>
@elseif (! $email)
    <span class="btn ghost {{ ($small ?? false) ? 'sm' : '' }}" style="opacity:.55;cursor:not-allowed" title="El empleado no tiene correo en su ficha">✉ Sin correo</span>
@else
    @php($shown = \App\Domain\SelfService\PayslipMailer::shownEmail($email))
    <form method="post" action="{{ route('people.payslips.send', [$employee, $source, $ref]) }}" style="display:inline"
          onsubmit="return confirm({{ \Illuminate\Support\Js::from('¿Enviar este comprobante a '.$shown.'?') }})">
        @csrf
        <button class="btn ghost {{ ($small ?? false) ? 'sm' : '' }}" type="submit" title="Enviar a {{ $shown }}">✉ Enviar</button>
    </form>
@endif
