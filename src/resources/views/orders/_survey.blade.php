{{-- 2.34 · Encuesta de satisfacción al cerrar la orden: la secretaría llama al cliente y anota sus respuestas. --}}
@if ($surveyPending && $canManage)
    <div class="card" id="encuesta" style="border:2px solid var(--blue)">
        <h2 style="margin-top:0">📋 Encuesta de satisfacción</h2>
        <p class="muted" style="margin-top:0">Llame al cliente <b>{{ $order->client_name }}</b>
            @if ($order->client_phone)al <a href="tel:{{ preg_replace('/[^0-9+]/', '', $order->client_phone) }}">{{ $order->client_phone }}</a>@endif
            y anote sus respuestas. Después se cierra la orden (secretaría, encargado o superusuario) y el ticket en DomISP con el resultado en el comentario
            @if ($order->survey_attempts > 0)<br><b>Intento {{ $order->survey_attempts + 1 }} de 2.</b>@endif</p>
        @error('survey')<div class="alert bad">{{ $message }}</div>@enderror
        <form method="post" action="{{ route('orders.survey', $order) }}">
            @csrf
            @foreach (\App\Models\OrderSurvey::QUESTIONS as $key => [$kind, $question])
                <fieldset style="border:0;padding:8px 0;margin:0;border-top:1px solid var(--line)">
                    <legend style="font-weight:600;padding:0">{{ $loop->iteration }}. {{ $question }}</legend>
                    <div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:6px">
                        @if ($kind === 'yesno')
                            <label><input type="radio" name="{{ $key }}" value="1" required @checked(old($key) === '1')> Sí</label>
                            <label><input type="radio" name="{{ $key }}" value="0" @checked(old($key) === '0')> No</label>
                        @else
                            @foreach ([1 => 'Pésimo', 2 => 'Malo', 3 => 'Regular', 4 => 'Bueno', 5 => 'Excelente'] as $n => $label)
                                <label title="{{ $label }}"><input type="radio" name="{{ $key }}" value="{{ $n }}" required @checked(old($key) === (string) $n)> {{ $n }} <span class="muted small">{{ $label }}</span></label>
                            @endforeach
                        @endif
                    </div>
                </fieldset>
            @endforeach
            <div class="field" style="margin-top:8px"><label for="s_comment">Comentario del cliente (opcional)</label>
                <input id="s_comment" name="comment" type="text" maxlength="1000" value="{{ old('comment') }}"></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                @if (auth()->user()->hasPermission('orders.close'))
                    <button class="btn" type="submit" name="action" value="save_close">✔ Guardar encuesta y cerrar la orden</button>
                    <button class="btn ghost" type="submit" name="action" value="save">Solo guardar la encuesta</button>
                @else
                    <button class="btn" type="submit" name="action" value="save">✔ Guardar encuesta</button>
                @endif
                <button class="btn ghost" type="submit" name="action" value="no_answer" formnovalidate>No contestó</button>
                <button class="btn ghost" type="submit" name="action" value="refused" formnovalidate onclick="return confirm('¿El cliente no quiso responder? La orden queda sin encuesta.')">No quiso responder</button>
            </div>
        </form>
    </div>
@elseif ($order->survey)
    <div class="card">
        <h2 style="margin-top:0">📋 Encuesta de satisfacción · <span @style(['color:var(--bad)' => $order->survey->score < 3, 'color:var(--ok)' => $order->survey->score >= 4])>{{ \App\Models\OrderSurvey::fmt($order->survey->score) }} de 5</span></h2>
        <table>
            @foreach (\App\Models\OrderSurvey::QUESTIONS as $key => [$kind, $question])
                <tr><th style="width:62%;font-weight:normal">{{ $question }}</th><td><b>{{ $kind === 'yesno' ? ($order->survey->{$key} ? 'Sí' : 'No') : $order->survey->{$key}.' de 5' }}</b></td></tr>
            @endforeach
            @if ($order->survey->comment)<tr><th style="font-weight:normal">Comentario</th><td>{{ $order->survey->comment }}</td></tr>@endif
        </table>
        <p class="muted small" style="margin:6px 0 0">Por {{ $order->survey->surveyor?->name ?? '—' }} · {{ $order->survey->created_at?->format('d/m/Y h:i A') }}</p>
    </div>
@elseif ($order->survey_status && $order->survey_status !== 'pending' && $office)
    <p class="muted small">Encuesta: {{ \App\Models\OrderSurvey::STATUSES[$order->survey_status] ?? $order->survey_status }}.</p>
@endif
