@if (session('status'))
    <div class="alert ok" role="status">{{ session('status') }}</div>
@endif
@if (session('warning'))
    <div class="alert warn" role="alert">{{ session('warning') }}</div>
@endif
@if (session('temporary_password'))
    <div class="alert warn" role="alert">
        Contraseña temporal (se muestra una sola vez): <span class="secret mono">{{ session('temporary_password') }}</span>
        <div class="small">Entréguela en persona. El usuario deberá cambiarla en su primer acceso.</div>
    </div>
@endif
@if ($errors->any())
    <div class="alert bad" role="alert">
        @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
    </div>
@endif
{{-- 2.17 · aviso de la respuesta a sus vacaciones (7 días), en cualquier pantalla menos la de permisos --}}
@auth
    @if (auth()->user()->employee_id && ! request()->routeIs('account.leave*'))
        @php($vacAnswer = \App\Models\LeaveRequest::where('employee_id', auth()->user()->employee_id)->where('type', 'vacaciones')
            ->whereIn('status', ['approved', 'rejected'])->where('decided_at', '>=', now()->subDays(7))->latest('decided_at')->latest('id')->first())
        @if ($vacAnswer && $vacAnswer->letterKind())
            <div class="alert {{ $vacAnswer->status === 'rejected' ? 'warn' : 'ok' }}" role="status">
                La gerencia respondió su solicitud de vacaciones: <b>{{ \App\Domain\SelfService\LeaveLetters::TITLES[$vacAnswer->letterKind()] }}</b>.
                <a href="{{ route('account.leave') }}#respuesta">Ver la carta</a>
            </div>
        @endif
    @endif
@endauth
{{-- 2.20 · Cierre devuelto para justificar: ventana con bandera roja al iniciar sesión y cada 5 minutos hasta reenviarlo --}}
@auth
    @if (auth()->user()->hasPermission('closing.manage'))
        @php($kn_returned = \App\Domain\Cash\DailyClosingService::returnedFor(auth()->user()))
        @if ($kn_returned->isNotEmpty())
            @php($kn_last = (int) session('closing_returned_popup_at', 0))
            @php($kn_show = ! request()->routeIs('cash.closing') && now()->timestamp - $kn_last >= 300)
            @if ($kn_show)
                @php(session(['closing_returned_popup_at' => now()->timestamp]))
            @endif
            <div id="kn-returned" role="alertdialog" aria-modal="true" aria-labelledby="kn-returned-t" data-show="{{ $kn_show ? '1' : '0' }}"
                 data-poll="{{ route('cash.closing.returned') }}" data-url="{{ route('cash.closing', ['fecha' => $kn_returned->first()->report_date->toDateString()]) }}"
                 style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(20,24,36,.55);align-items:center;justify-content:center;padding:16px">
                <div style="background:var(--card, #fff);color:var(--ink, #1d2433);max-width:460px;width:100%;border-radius:12px;border-top:6px solid #c0392b;padding:18px 18px 14px;box-shadow:0 10px 30px rgba(0,0,0,.25)">
                    <div style="display:flex;gap:10px;align-items:center;margin-bottom:8px">
                        <span style="font-size:28px;line-height:1" aria-hidden="true">🚩</span>
                        <b id="kn-returned-t" style="font-size:17px">Cierre devuelto: debe justificarlo</b>
                    </div>
                    @foreach ($kn_returned as $r)
                        <div style="margin:8px 0;padding:8px 10px;background:rgba(192,57,43,.07);border-radius:8px">
                            <b>Turno del {{ $r->report_date->format('d/m/Y') }}</b> · lo devolvió {{ \App\Models\DailyClosing::fullName($r->returner) }}
                            <div class="small" style="white-space:pre-wrap;margin-top:4px">{{ \Illuminate\Support\Str::limit($r->return_reason, 300) }}</div>
                        </div>
                    @endforeach
                    <p class="small muted" style="margin:6px 0 12px">No puede cambiar montos: escriba la justificación y reenvíelo. Este aviso vuelve cada 5 minutos hasta que lo reenvíe.</p>
                    <div style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap">
                        <button type="button" class="btn ghost sm" id="kn-returned-later">Recordarme luego</button>
                        <a class="btn sm" id="kn-returned-go" href="{{ route('cash.closing', ['fecha' => $kn_returned->first()->report_date->toDateString()]) }}" style="background:#c0392b;border-color:#c0392b">Ver y justificar</a>
                    </div>
                </div>
            </div>
            <script>
            (function () {
                var box = document.getElementById('kn-returned');
                if (!box) return;
                var show = function () { box.style.display = 'flex'; };
                var hide = function () { box.style.display = 'none'; };
                document.getElementById('kn-returned-later').addEventListener('click', hide);
                if (box.dataset.show === '1') show();
                setInterval(function () {
                    fetch(box.dataset.poll, {credentials: 'same-origin', headers: {'Accept': 'application/json'}})
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (j) { if (!j) return; if (j.count > 0) { show(); } else { box.remove(); } })
                        .catch(function () {});
                }, 300000);
            })();
            </script>
        @endif
    @endif
@endauth
{{-- 2.22 · Ponche tarde (o después del pase de lista): ventana con bandera roja en cada pantalla hasta que lo lea --}}
@auth
    @if (auth()->user()->employee_id)
        @php($kn_late = \App\Models\LatePunchWarning::pendingFor(auth()->user())->orderBy('punched_at')->get())
        @if ($kn_late->isNotEmpty())
            <div id="kn-late" role="alertdialog" aria-modal="true" aria-labelledby="kn-late-t"
                 style="display:flex;position:fixed;inset:0;z-index:10000;background:rgba(20,24,36,.6);align-items:center;justify-content:center;padding:16px">
                <div style="background:var(--card, #fff);color:var(--ink, #1d2433);max-width:480px;width:100%;border-radius:12px;border-top:6px solid #c0392b;padding:18px 18px 14px;box-shadow:0 10px 30px rgba(0,0,0,.3)">
                    <div style="display:flex;gap:10px;align-items:flex-start;margin-bottom:10px">
                        <span style="font-size:30px;line-height:1" aria-hidden="true">🚩</span>
                        <b id="kn-late-t" style="font-size:16px;color:#c0392b;line-height:1.35">{{ \App\Models\LatePunchWarning::MESSAGE }}</b>
                    </div>
                    @foreach ($kn_late as $lw)
                        <div style="margin:8px 0;padding:8px 10px;background:rgba(192,57,43,.07);border-radius:8px" class="small">
                            <b>{{ $lw->shift_date->format('d/m/Y') }} · ponchó a las {{ $lw->punched_at->format('h:i A') }}</b>
                            <div>{{ ucfirst($lw->reasonText()) }}.</div>
                            <div class="muted">{{ $lw->place }}@if ($lw->mapsUrl()) · <a href="{{ $lw->mapsUrl() }}" target="_blank" rel="noopener">ver ubicación</a>@endif</div>
                        </div>
                    @endforeach
                    <form method="post" action="{{ route('account.late-punch.ack', $kn_late->last()) }}" style="display:flex;justify-content:flex-end;margin-top:12px">
                        @csrf @method('put')
                        <button type="submit" class="btn sm" style="background:#c0392b;border-color:#c0392b">Entendido</button>
                    </form>
                </div>
            </div>
        @endif
    @endif
@endauth
