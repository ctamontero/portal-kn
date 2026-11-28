<form method="get" style="display:flex;gap:8px;align-items:center">
    @foreach (request()->except('mes') as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <input type="month" name="mes" value="{{ $month->format('Y-m') }}" max="{{ now()->format('Y-m') }}" onchange="this.form.submit()" style="width:auto">
</form>
