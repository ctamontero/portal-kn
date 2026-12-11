{{-- Campos de la ficha. $personal decide si se muestran los datos personales. --}}
<div class="grid g2">
    <div class="field"><label for="first_name">Nombres</label>
        <input id="first_name" name="first_name" type="text" value="{{ old('first_name', $employee->first_name) }}" required maxlength="100"></div>
    <div class="field"><label for="last_name">Apellidos</label>
        <input id="last_name" name="last_name" type="text" value="{{ old('last_name', $employee->last_name) }}" required maxlength="100"></div>
    <div class="field"><label for="position_title">Puesto</label>
        <input id="position_title" name="position_title" type="text" list="positions" value="{{ old('position_title', $employee->position_title) }}" maxlength="120"></div>
    <div class="field"><label for="department">Área / departamento</label>
        <input id="department" name="department" type="text" list="departments" value="{{ old('department', $employee->department) }}" maxlength="120"></div>
    <div class="field"><label for="hire_date">Fecha de ingreso</label>
        <input id="hire_date" name="hire_date" type="date" value="{{ old('hire_date', $employee->hire_date?->toDateString()) }}"></div>
    <div class="field"><label for="code">Código (del SICF)</label>
        @if (! $employee->exists)
            <input id="code" type="text" value="" disabled placeholder="Se toma del SICF al registrar (por la cédula)">
        @elseif ($employee->sicf_employee_id)
            <input id="code" type="text" value="{{ $employee->code }}" readonly title="Viene del SICF: se cambia allá">
        @else
            <input id="code" name="code" type="text" value="{{ old('code', $employee->code) }}" maxlength="30">
            <span class="muted small">Provisional hasta enlazar la ficha con el SICF.</span>
        @endif
    </div>
</div>
<datalist id="positions">@foreach ($options['positions'] as $p)<option value="{{ $p }}">@endforeach</datalist>
<datalist id="departments">@foreach ($options['departments'] as $d)<option value="{{ $d }}">@endforeach</datalist>

@if ($personal)
    <h2 style="margin-top:8px">Datos personales</h2>
    <div class="grid g2">
        <div class="field"><label for="document_type">Tipo de documento</label>
            <select id="document_type" name="document_type">
                @foreach (\App\Models\Employee::DOCUMENT_TYPES as $value => $label)
                    <option value="{{ $value }}" @selected(old('document_type', $employee->document_type ?: 'cedula') === $value)>{{ $label }}</option>
                @endforeach
            </select></div>
        <div class="field"><label for="document_number">Número</label>
            <input id="document_number" name="document_number" type="text" value="{{ old('document_number', $employee->formattedDocument()) }}" maxlength="30" placeholder="000-0000000-0">
            <div class="muted small">Con la cédula el SICF reconoce a la persona para la nómina.</div></div>
        <div class="field"><label for="phone">Teléfono</label>
            <input id="phone" name="phone" type="text" value="{{ old('phone', $employee->phone) }}" maxlength="30"></div>
        <div class="field"><label for="email">Correo</label>
            <input id="email" name="email" type="email" value="{{ old('email', $employee->email) }}" maxlength="190"></div>
    </div>
    <div class="field"><label for="address">Dirección</label>
        <input id="address" name="address" type="text" value="{{ old('address', $employee->address) }}" maxlength="500"></div>
    <div class="field"><label for="notes">Notas internas</label>
        <textarea id="notes" name="notes" rows="3" maxlength="2000">{{ old('notes', $employee->notes) }}</textarea></div>
@endif
