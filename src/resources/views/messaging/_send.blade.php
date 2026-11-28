{{-- 2.11 · Enviar WhatsApp: $action (ruta POST), $phone (texto), $templates (colección), $preferred (clave) --}}
<div class="card" id="whatsapp">
    <h2>WhatsApp al cliente</h2>
    @if (! $phone)
        <p class="muted" style="margin:0">No hay teléfono del cliente.</p>
    @else
        <form method="post" action="{{ $action }}" target="_blank">
            @csrf
            <div class="field"><label>Plantilla</label>
                <select name="template" onchange="var b=this.form.body;b.value='';b.placeholder=this.options[this.selectedIndex].dataset.text">
                    @foreach ($templates as $t)<option value="{{ $t->key }}" data-text="{{ $t->render($vars) }}" @selected($t->key === $preferred)>{{ $t->name }}</option>@endforeach
                </select></div>
            <div class="field"><label>Mensaje <span class="muted small">(vacío = el de la plantilla)</span></label>
                <textarea name="body" rows="3" maxlength="1000" placeholder="{{ optional($templates->firstWhere('key', $preferred) ?? $templates->first())->render($vars) }}"></textarea></div>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="btn" type="submit" name="mode" value="link">Abrir WhatsApp</button>
                @if ($api)<button class="btn ghost" type="submit" name="mode" value="api" formtarget="_self">Enviar por la API</button>@endif
            </div>
            <p class="muted small" style="margin:6px 0 0">Para {{ $phone }}.</p>
        </form>
    @endif
</div>
