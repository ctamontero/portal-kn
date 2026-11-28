<div class="field">
    <label for="files">Fotos, videos o documentos <span class="muted">(opcional, hasta {{ config('portalkn.incidents.max_files') }})</span></label>
    <input type="file" id="files" name="files[]" multiple
        accept="image/*,video/*,.pdf,.doc,.docx,.xls,.xlsx,.odt,.ods,.txt,.csv">
    <p class="muted small" style="margin:4px 0 0">Fotos y documentos hasta {{ round(config('portalkn.incidents.max_photo_kb') / 1024) }} MB; videos hasta {{ round(config('portalkn.incidents.max_video_kb') / 1024) }} MB cada uno.</p>
</div>
