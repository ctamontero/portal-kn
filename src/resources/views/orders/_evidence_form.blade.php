{{-- Fotos tomadas con la cámara del teléfono; varias a la vez. Se reducen en el teléfono antes de enviarlas. --}}
<form method="post" action="{{ route('orders.evidence', $order) }}" enctype="multipart/form-data" class="evidence-form" data-evidence-form data-gps>
    @csrf
    <label class="btn camera-btn">
        <input type="file" name="files[]" accept="image/*" capture="environment" multiple required data-camera hidden>
        📷 Tomar foto
    </label>
    <div class="evidence-preview" data-preview></div>
    <input type="text" name="caption" placeholder="Descripción (opcional)" maxlength="255">
    <button class="btn" type="submit" data-upload disabled>Subir fotos</button>
    <p class="muted small" style="margin:4px 0 0">Puede tomar varias fotos: cada vez que toque «Tomar foto» se agregan a la lista.</p>
</form>
