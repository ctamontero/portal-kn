{{-- 2.49 · Acceso facial: registro del rostro con consentimiento firmado --}}
@php($fu = $employee->user)
@php($fp = $fu?->faceProfile)
<div class="card" id="rostro">
    <h2>Acceso facial</h2>
    @if (! $fu)
        <p class="muted small" style="margin:0">Primero enlace un usuario del portal a esta ficha.</p>
    @else
        @error('face')<div class="alert bad">{{ $message }}</div>@enderror
        @if ($fp)
            <p class="small" style="margin:0 0 6px">
                @if ($fp->isLocked())<span class="badge bad">Bloqueado</span>@elseif ($fp->enabled)<span class="badge ok">Activo</span>@else<span class="badge off">Desactivado</span>@endif
                Registrado el {{ $fp->updated_at?->format('d/m/Y') }} por {{ $fp->enroller?->label() ?? "—" }} · {{ $fp->samples }} fotos ·
                consentimiento firmado el {{ $fp->consent_signed_at?->format('d/m/Y') }}
                @if ($fp->last_used_at)· último uso {{ $fp->last_used_at->format('d/m/Y H:i') }}@endif
                @if ($fp->failures)· {{ $fp->failures }} intento(s) fallido(s)@endif</p>
            <p class="small muted" style="margin:0 0 8px">Última entrada con contraseña: {{ $fu->password_login_at?->format('d/m/Y H:i') ?? 'nunca' }}
                (el rostro sirve hasta {{ config('portalkn.face.password_days') }} días después).</p>
            <div style="display:flex;gap:6px;margin-bottom:8px">
                @foreach (array_keys($fp->photos ?? []) as $n)
                    <img src="{{ route('people.employees.face.photo', [$employee, $n]) }}" alt="Foto {{ $n + 1 }}" style="width:64px;height:64px;object-fit:cover;border-radius:8px">
                @endforeach
            </div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                @foreach (array_filter(['desbloquear' => $fp->isLocked(), 'desactivar' => $fp->enabled, 'activar' => ! $fp->enabled]) as $act => $on)
                    <form method="post" action="{{ route('people.employees.face.update', $employee) }}">@csrf @method('PUT')<input type="hidden" name="action" value="{{ $act }}">
                        <button class="btn ghost sm" type="submit">{{ ucfirst($act) }}</button></form>
                @endforeach
                <form method="post" action="{{ route('people.employees.face.destroy', $employee) }}" onsubmit="return confirm('¿Borrar el rostro registrado y sus fotos?')">@csrf @method('DELETE')
                    <button class="btn ghost sm" type="submit">Borrar rostro</button></form>
            </div>
        @else
            <p class="muted small" style="margin:0 0 6px">Sin rostro registrado: {{ $fu->username }} entra solo con contraseña.</p>
        @endif
        <details style="margin-top:10px" @if (! $fp) open @endif>
            <summary class="small"><b>{{ $fp ? 'Volver a registrar el rostro' : 'Registrar el rostro' }}</b></summary>
            <ol class="small" style="margin:8px 0 8px 18px;padding:0">
                <li><a href="{{ route('people.employees.face.consent', $employee) }}" target="_blank">Imprima el consentimiento</a> y que el empleado lo firme (se archiva en su expediente).</li>
                <li>Tome de 3 a 6 fotos de frente, con buena luz, sin gorra ni lentes oscuros. Puede usar la cámara (por https) o subir fotos.</li>
            </ol>
            <form method="post" action="{{ route('people.employees.face.enroll', $employee) }}" enctype="multipart/form-data" id="face-form">@csrf
                <div id="face-cam" style="display:none">
                    <video id="face-video" playsinline autoplay muted style="width:100%;max-width:320px;border-radius:10px;transform:scaleX(-1);background:#0b1530"></video>
                    <div><button class="btn ghost sm" type="button" id="face-shot">📸 Tomar foto</button> <span class="small muted" id="face-n">0 fotos</span></div>
                </div>
                <div id="face-thumbs" style="display:flex;gap:6px;flex-wrap:wrap;margin:6px 0"></div>
                <input type="file" name="photos[]" id="face-files" accept="image/*" multiple class="small">
                <label class="small" style="display:flex;gap:6px;align-items:center;margin:8px 0;font-weight:400">
                    <input type="checkbox" name="consent" value="1" style="width:auto;margin:0"> El empleado firmó el consentimiento para el uso de su rostro</label>
                <button class="btn sm" type="submit">Guardar rostro</button>
            </form>
        </details>
        <script>
        (function () {
            const files = document.getElementById('face-files'), shots = [];
            if (!window.isSecureContext || !navigator.mediaDevices) return;   // por http: solo subir fotos
            let stream = null;
            const cam = document.getElementById('face-cam'), v = document.getElementById('face-video');
            document.querySelector('#rostro details').addEventListener('toggle', async function () {
                if (!this.open || stream) return;
                try { stream = await navigator.mediaDevices.getUserMedia({video: {facingMode: 'user'}, audio: false}); v.srcObject = stream; cam.style.display = 'block'; } catch (e) { }
            });
            if (document.querySelector('#rostro details').open) document.querySelector('#rostro details').dispatchEvent(new Event('toggle'));
            document.getElementById('face-shot').addEventListener('click', function () {
                if (shots.length >= 6) return;
                const c = document.createElement('canvas'); c.width = 640; c.height = Math.round(640 * v.videoHeight / v.videoWidth);
                c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
                c.toBlob(b => {
                    shots.push(new File([b], 'rostro-' + (shots.length + 1) + '.jpg', {type: 'image/jpeg'}));
                    const dt = new DataTransfer(); shots.forEach(f => dt.items.add(f)); files.files = dt.files;
                    const img = new Image(); img.src = URL.createObjectURL(b); img.style.cssText = 'width:64px;height:64px;object-fit:cover;border-radius:8px';
                    document.getElementById('face-thumbs').appendChild(img);
                    document.getElementById('face-n').textContent = shots.length + ' foto(s)' + (shots.length < 3 ? ' · mínimo 3' : '');
                }, 'image/jpeg', 0.9);
            });
        })();
        </script>
    @endif
</div>
