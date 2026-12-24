{{-- 2.45 · Editar o agregar una pregunta del borrador --}}
<form method="post" action="{{ route('recruitment.bank.item', $v) }}" style="margin:8px 0">
    @csrf
    <input type="hidden" name="id" value="{{ $it['id'] }}">
    <div class="grid" style="grid-template-columns:140px 1fr">
        <div class="field"><label>Sección</label><select name="section">
            @foreach ($d['sections'] as $s)<option value="{{ $s['id'] }}" @selected($it['section'] === $s['id'])>{{ $s['id'] }}. {{ \Illuminate\Support\Str::limit($s['name'], 28) }}</option>@endforeach
        </select></div>
        <div class="field"><label>Enunciado</label><textarea name="text" rows="2" maxlength="2000" required>{{ $it['text'] }}</textarea></div>
    </div>
    <div class="small muted">Opciones (deje vacías las que no use) y puntos de cada una:</div>
    @for ($i = 0; $i < max(5, count($it['options'])); $i++)
        @php($o = $it['options'][$i] ?? ['text' => '', 'score' => ''])
        <div class="opt-row"><b>{{ chr(65 + $i) }})</b><input name="options[{{ $i }}][text]" value="{{ $o['text'] }}" maxlength="600">
            <input name="options[{{ $i }}][score]" type="number" step="0.5" min="0" value="{{ $o['score'] }}" placeholder="pts"></div>
    @endfor
    <label class="check"><input type="hidden" name="critical" value="0"><input type="checkbox" name="critical" value="1" @checked($it['critical'])> Pregunta crítica</label>
    <button class="btn sm" type="submit">{{ $it['id'] ? 'Guardar pregunta' : 'Agregar pregunta' }}</button>
</form>
