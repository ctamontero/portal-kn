{{-- 2.25 · Documentación del elemento: postes de la ruta, hilos (código de colores), empalmes y fotos --}}
<style>
    .sw { display: inline-block; width: 14px; height: 14px; border-radius: 50%; border: 1px solid rgba(0,0,0,.35); vertical-align: middle; margin-right: 4px; }
    .ftth-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; }
    .ftth-photos figure { margin: 0; border: 1px solid var(--line, #dde3ee); border-radius: 10px; overflow: hidden; background: #fff; }
    .ftth-photos img { width: 100%; height: 120px; object-fit: cover; display: block; }
    .ftth-photos figcaption { padding: 6px 8px; font-size: 12px; }
    .strand-form { display: flex; gap: 4px; flex-wrap: wrap; align-items: center; }
    .strand-form input, .strand-form select { padding: 4px 6px; font-size: 13px; }
</style>

@if ($routePoles->isNotEmpty())
    <div class="card">
        <h2>Postes de la ruta · {{ $routePoles->count() }}</h2>
        <p class="small">
            @foreach ($routePoles as $i => $p)<a href="{{ route('ftth.elements.show', $p) }}">{{ $p->code ?: 'Poste #'.$p->id }}</a>@if (! $loop->last) → @endif @endforeach
        </p>
    </div>
@endif

@if ($element->isCable() && $element->relationLoaded('strands') && $element->strands->isNotEmpty())
    @php($st = $element->strands->groupBy('status')->map->count())
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">Hilos · {{ $element->strands->count() }}
            <span class="muted small">({{ $st['used'] ?? 0 }} en uso, {{ $st['free'] ?? 0 }} libres, {{ $st['reserved'] ?? 0 }} reservados, {{ $st['damaged'] ?? 0 }} dañados · código de colores TIA-598)</span></h2>
        <table>
            <tr><th style="width:50px">Hilo</th><th>Tubo</th><th>Color</th><th>Estado</th><th>Destino / notas</th></tr>
            @foreach ($element->strands as $s)
                @php($s->setRelation('cable', $element))
                <tr>
                    <td><b>{{ $s->number }}</b></td>
                    <td class="small"><span class="sw" style="background:{{ $s->tubeColorHex() }}"></span>{{ $s->tube }} · {{ $s->tubeColorName() }}</td>
                    <td class="small"><span class="sw" style="background:{{ $s->colorHex() }}"></span>{{ $s->colorName() }}</td>
                    <td><span class="badge {{ ['used' => 'ok', 'free' => 'off', 'reserved' => 'warn', 'damaged' => 'bad'][$s->status] ?? 'off' }}">{{ $s->statusLabel() }}</span></td>
                    <td class="small">
                        @if ($canManage)
                            <form method="post" action="{{ route('ftth.strands.update', $s) }}" class="strand-form">
                                @csrf @method('put')
                                <select name="status">@foreach (\App\Models\FtthStrand::STATUSES as $k => $v)<option value="{{ $k }}" @selected($s->status === $k)>{{ $v }}</option>@endforeach</select>
                                <input name="destination" value="{{ $s->destination }}" maxlength="190" placeholder="Destino (NAP, cliente…)" style="min-width:160px;flex:1">
                                <input name="notes" value="{{ $s->notes }}" maxlength="255" placeholder="Notas" style="min-width:100px;flex:1">
                                <button class="btn ghost sm" type="submit">Guardar</button>
                            </form>
                        @else
                            {{ $s->destination ?? '—' }} @if ($s->notes)<span class="muted">· {{ $s->notes }}</span>@endif
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
@endif

@if ($element->isSplicePoint())
    <div class="card">
        <h2>Empalmes · {{ $element->splices->count() }}@if ($element->splice_capacity) <span class="muted small">de {{ $element->splice_capacity }}</span>@endif</h2>
        @error('splice')<p class="err">{{ $message }}</p>@enderror
        @if ($element->splices->isNotEmpty())
            <table>
                <tr><th>Bandeja</th><th>Tipo</th><th>Entra</th><th>Sale</th><th>Pérdida</th><th>Notas</th>@if ($canManage)<th></th>@endif</tr>
                @foreach ($element->splices as $sp)
                    <tr>
                        <td>{{ $sp->tray ?? '—' }}</td>
                        <td class="small">{{ $sp->kindLabel() }}</td>
                        <td class="small">@if ($sp->inCable)<a href="{{ route('ftth.elements.show', $sp->inCable) }}">{{ $sp->inCable->label() }}</a>@else — @endif @if ($sp->in_strand)· hilo {{ $sp->in_strand }} <span class="sw" style="background:{{ \App\Models\FtthElement::fiberColor(($sp->in_strand - 1) % \App\Models\FtthElement::fibersPerTube((int) ($sp->inCable?->fiber_count ?? 12)) + 1)[1] }}"></span>@endif</td>
                        <td class="small">@if ($sp->outCable)<a href="{{ route('ftth.elements.show', $sp->outCable) }}">{{ $sp->outCable->label() }}</a>@else — @endif @if ($sp->out_strand)· hilo {{ $sp->out_strand }} <span class="sw" style="background:{{ \App\Models\FtthElement::fiberColor(($sp->out_strand - 1) % \App\Models\FtthElement::fibersPerTube((int) ($sp->outCable?->fiber_count ?? 12)) + 1)[1] }}"></span>@endif</td>
                        <td>{{ $sp->loss_db !== null ? number_format($sp->loss_db, 2).' dB' : '—' }}</td>
                        <td class="small">{{ $sp->notes }}</td>
                        @if ($canManage)
                            <td><form method="post" action="{{ route('ftth.splices.destroy', $sp) }}" onsubmit="return confirm('¿Quitar este empalme? El hilo vuelve a quedar libre.')">@csrf @method('delete')<button class="btn ghost sm" type="submit">Quitar</button></form></td>
                        @endif
                    </tr>
                @endforeach
            </table>
        @else
            <p class="muted small">Sin empalmes registrados.</p>
        @endif
        @if ($canManage)
            @php($cableOpts = $cablesHere->concat($allCables)->unique('id'))
            <form method="post" action="{{ route('ftth.splices.store', $element) }}" class="grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;margin-top:12px;align-items:end">
                @csrf
                <div class="field" style="margin:0"><label>Tipo</label><select name="kind">@foreach (\App\Models\FtthSplice::KINDS as $k => $v)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ $v }}</option>@endforeach</select></div>
                <div class="field" style="margin:0"><label>Bandeja</label><input type="number" name="tray" min="1" max="99" value="{{ old('tray') }}"></div>
                <div class="field" style="margin:0"><label>Cable que entra</label><select name="in_cable_id"><option value="">—</option>
                    @foreach ($cableOpts as $c)<option value="{{ $c->id }}" @selected((int) old('in_cable_id') === $c->id)>{{ $c->label() }} ({{ $c->fiber_count ?: '?' }}h)</option>@endforeach</select></div>
                <div class="field" style="margin:0"><label>Hilo</label><input type="number" name="in_strand" min="1" max="864" value="{{ old('in_strand') }}"></div>
                <div class="field" style="margin:0"><label>Cable que sale</label><select name="out_cable_id"><option value="">—</option>
                    @foreach ($cableOpts as $c)<option value="{{ $c->id }}" @selected((int) old('out_cable_id') === $c->id)>{{ $c->label() }} ({{ $c->fiber_count ?: '?' }}h)</option>@endforeach</select></div>
                <div class="field" style="margin:0"><label>Hilo</label><input type="number" name="out_strand" min="1" max="864" value="{{ old('out_strand') }}"></div>
                <div class="field" style="margin:0"><label>Pérdida (dB)</label><input type="text" inputmode="decimal" name="loss_db" value="{{ old('loss_db') }}" placeholder="0.05"></div>
                <div class="field" style="margin:0"><label>Notas</label><input name="notes" maxlength="255" value="{{ old('notes') }}"></div>
                <button class="btn" type="submit">Agregar empalme</button>
            </form>
            <p class="muted small" style="margin:6px 0 0">Los cables que empiezan o terminan aquí salen primero. Al empalmar, los dos hilos quedan «En uso» con su destino.</p>
        @endif
    </div>
@endif

<div class="card">
    <h2>Fotos · {{ $element->photos->count() }}</h2>
    @if ($element->photos->isNotEmpty())
        <div class="ftth-photos">
            @foreach ($element->photos as $ph)
                <figure>
                    <a href="{{ route('ftth.photos.show', $ph) }}" target="_blank" rel="noopener"><img src="{{ route('ftth.photos.show', $ph) }}" alt="{{ $ph->caption ?? 'Foto' }}" loading="lazy"></a>
                    <figcaption>{{ $ph->caption ?? 'Sin descripción' }}<div class="muted">{{ $ph->created_at->format('d/m/Y H:i') }} · {{ $ph->user?->username }}</div>
                        @if ($canManage)
                            <form method="post" action="{{ route('ftth.photos.destroy', $ph) }}" onsubmit="return confirm('¿Eliminar la foto?')">@csrf @method('delete')<button class="btn ghost sm" type="submit">Eliminar</button></form>
                        @endif
                    </figcaption>
                </figure>
            @endforeach
        </div>
    @else
        <p class="muted small">Sin fotos. Documente el montaje, la etiqueta y la bandeja de empalmes.</p>
    @endif
    @if ($canManage)
        <form method="post" action="{{ route('ftth.photos.store', $element) }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center">
            @csrf
            <input type="file" name="photo" accept="image/*" capture="environment" required>
            <input type="text" name="caption" maxlength="190" placeholder="Descripción (bandeja 1, etiqueta…)" style="flex:1;min-width:180px">
            <button class="btn ghost sm" type="submit">Subir foto</button>
        </form>
    @endif
</div>
