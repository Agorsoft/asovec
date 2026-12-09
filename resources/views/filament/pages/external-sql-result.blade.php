<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Asovec · Verificación de copia SQL</title>
<style>
[hidden]{display:none!important}:root{color-scheme:light dark;font-family:system-ui,sans-serif;background:#f5f5f5;color:#18181b}body{margin:0;padding:24px}main{max-width:760px;margin:3vh auto;background:white;border:1px solid #d4d4d8;border-radius:12px;padding:24px;overflow-wrap:anywhere}h1{font-size:1.55rem;margin-top:0}p,li{line-height:1.5}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:.45rem;border-bottom:1px solid #a1a1aa}td:last-child{text-align:right;font-variant-numeric:tabular-nums}label{display:block;margin:.75rem 0}input:not([type=checkbox]){display:block;box-sizing:border-box;width:100%;padding:.55rem;border:1px solid #a1a1aa;border-radius:6px;background:transparent;color:inherit}button{padding:.65rem 1rem;border-radius:6px;border:1px solid #a1a1aa;cursor:pointer}button.danger{background:#b91c1c;color:white;border:0}a{color:#0369a1}.notice{border-left:4px solid #d97706;padding:10px 14px;background:#fef3c7;color:#78350f}code{font-size:.9em}@media(prefers-color-scheme:dark){:root{background:#18181b;color:#f4f4f5}main{background:#27272a;border-color:#52525b}a{color:#7dd3fc}.notice{background:#422006;color:#fde68a}}
</style></head><body><main>
<h1>Copia SQL externa verificada</h1>
<p>El manifiesto y el SQL están autenticados y la estructura lógica y las migraciones coinciden. <strong>No se ha modificado la base de datos.</strong> Esta verificación no sustituye la importación efectiva.</p>
<dl><dt>Archivo de origen</dt><dd>{{ $stage['source_name'] }}</dd><dt>Motor de origen</dt><dd>{{ $stage['source_engine'] }} · {{ $stage['source_version'] }}</dd><dt>Motor y base de destino</dt><dd>{{ $stage['destination_engine'] }} · {{ $stage['destination_version'] }} · {{ $database }}</dd><dt>Versión de Asovec</dt><dd>{{ $stage['app_version'] }}</dd><dt>SHA-256 del SQL</dt><dd><code>{{ $stage['source_sha256'] }}</code></dd></dl>
<table><thead><tr><th>Tabla</th><th>Registros</th></tr></thead><tbody>
@foreach ($stage['counts'] as $table => $count)<tr><td>{{ $table }}</td><td>{{ number_format($count, 0, ',', '.') }}</td></tr>@endforeach
<tr><th>Total</th><td><strong>{{ number_format(array_sum($stage['counts']), 0, ',', '.') }}</strong></td></tr></tbody></table>
<p>Se conservan las contraseñas de los usuarios importados y se restablecen sus datos de doble factor. Se conserva la configuración SMTP existente en destino y se desactiva el envío de correo. No se trasladan sesiones, caché ni trabajos en cola. Los documentos físicos no se incluyen.</p>
<p class="notice">Se sustituirán todos los datos de negocio del destino. No se fusionarán. Se hará una copia preventiva antes de modificar la base. Deberá iniciar sesión con un administrador del origen. La vista previa caduca en 30 minutos; la clave de origen no se almacena.</p>
@if ($webLimitMessage)
<p class="notice">{{ $webLimitMessage }}</p>
<p>La verificación es válida, pero esta copia debe importarse mediante la alternativa de terminal documentada.</p>
@else
@error('external_start')<p role="alert" class="notice">{{ $message }}</p>@enderror
<form id="confirm-import" method="POST" action="{{ route('asovec.sql.start') }}" data-status-url="{{ $statusUrl }}" autocomplete="off">
@csrf<input type="hidden" name="name" value="{{ $stage['name'] }}"><input type="hidden" name="attempt" value="{{ $attempt }}">
<fieldset id="confirm-fields" style="border:0;margin:0;padding:0;min-width:0">
<label>Escriba exactamente <strong>RESTAURAR {{ $database }}</strong><input name="confirmation" required maxlength="250" autocomplete="off"></label>
<label>Contraseña actual del administrador de destino<input type="password" name="password" required maxlength="1024" autocomplete="current-password"></label>
<label><input type="checkbox" name="writers_stopped" value="1" required> Confirmo que dispongo de una copia descargada, he detenido las colas, tareas cron y demás escritores externos y acepto sustituir los datos del destino.</label>
<button type="submit" class="danger">Confirmar importación SQL</button>
</fieldset>
</form>
<div id="import-progress" hidden aria-live="polite" style="margin-top:1rem;border:1px solid #a1a1aa;padding:12px;border-radius:8px">
    <strong id="import-phase">Comprobando destino…</strong>
    <progress id="import-activity" style="display:block;width:100%;margin:.75rem 0" aria-label="Actividad de importación"></progress>
    <p id="import-prior" hidden></p>
    <p id="import-note">No cierre ni recargue esta ventana. Los registros se aplican en una única transacción; no se calcula un porcentaje ficticio.</p>
    <p><a id="import-status-link" href="{{ $statusUrl }}" target="_blank" rel="noopener noreferrer">Consultar estado de esta operación</a></p>
</div>
<p id="import-error" role="alert" class="notice" hidden></p>
@endif
<form id="discard-import" method="POST" action="{{ route('asovec.sql.discard') }}" style="margin-top:1rem">@csrf<input type="hidden" name="name" value="{{ $stage['name'] }}"><button type="submit">Cancelar y eliminar la vista previa</button></form>
<p><a href="{{ $backUrl }}">Volver a Copias de seguridad</a></p>
@if (! $webLimitMessage)
<script>
'use strict';
(() => {
    const form = document.getElementById('confirm-import');
    const fields = document.getElementById('confirm-fields');
    const discard = document.getElementById('discard-import');
    const panel = document.getElementById('import-progress');
    const phase = document.getElementById('import-phase');
    const activity = document.getElementById('import-activity');
    const prior = document.getElementById('import-prior');
    const note = document.getElementById('import-note');
    const error = document.getElementById('import-error');
    const statusUrl = new URL(form.dataset.statusUrl, location.href);
    const token = statusUrl.hash.slice(1);
    const endpoint = new URL(statusUrl.href); endpoint.hash = '';
    const labels = {
        queued: 'Solicitud registrada', checking: 'Verificando nuevamente la copia y el destino',
        maintenance: 'Activando el mantenimiento', backing_up: 'Creando y verificando la copia preventiva',
        importing: 'Importando y comprobando los registros', recovering: 'Recuperando la copia preventiva',
        verifying: 'Comprobaciones finales e invalidación de sesiones', restored: 'Importación completada',
        rolled_back: 'Se ha recuperado la copia preventiva', failed: 'No se inició la importación',
        blocked: 'Se requiere intervención; mantenimiento protegido', released: 'Bloqueo retirado por un administrador'
    };
    const terminal = new Set(['restored', 'rolled_back', 'failed', 'blocked', 'released']);
    let busy = false, known = false, uncertain = false, timer = null, generation = 0;
    function navigate() { busy = false; generation++; clearTimeout(timer); location.replace(statusUrl.href); }
    function retry(message) {
        busy = false; generation++; clearTimeout(timer); fields.disabled = false;
        discard.querySelector('button').disabled = false;
        form.querySelector('input[name=password]').value = '';
        panel.hidden = true; error.textContent = message; error.hidden = false;
    }
    function unknown() {
        uncertain = true;
        error.textContent = 'No se recibió una respuesta concluyente. No repita la importación. Consulte el estado y, si sigue bloqueada, el historial y la guía de recuperación.';
        error.hidden = false;
        note.textContent = 'La conexión puede haberse interrumpido. La protección y el registro de recuperación permanecen activos si la operación llegó a empezar.';
    }
    async function poll(current) {
        if (!busy || current !== generation) return;
        try {
            const r = await fetch(endpoint.href, {headers: {'X-Asovec-Status': token}, credentials:'omit', cache:'no-store', referrerPolicy:'no-referrer'});
            if (!busy || current !== generation) return;
            if (r.ok) {
                const s = await r.json();
                if (!busy || current !== generation) return;
                if (typeof s.phase === 'string') {
                    known = true; phase.textContent = labels[s.phase] || 'Consultando el estado registrado';
                    if (s.prior) { prior.textContent = 'Copia preventiva: ' + s.prior; prior.hidden = false; }
                    activity.hidden = terminal.has(s.phase);
                    if (terminal.has(s.phase) && uncertain) { navigate(); return; }
                }
            }
        } catch (_) { /* A busy PHP worker may temporarily prevent polling. */ }
        if (busy && current === generation) timer = setTimeout(() => poll(current), 1800);
    }
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        const payload = new FormData(form);
        busy = true; known = false; uncertain = false; generation++;
        fields.disabled = true; discard.querySelector('button').disabled = true;
        panel.hidden = false; activity.hidden = false; prior.hidden = true; error.hidden = true;
        phase.textContent = 'Comprobando destino…';
        note.textContent = 'No cierre ni recargue esta ventana. Espere la respuesta del servidor.';
        const current = generation;
        timer = setTimeout(() => poll(current), 800);
        try {
            const r = await fetch(form.action, {method:'POST', body:payload, headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}, credentials:'same-origin', cache:'no-store', referrerPolicy:'no-referrer'});
            const data = await r.json().catch(() => null);
            if (r.ok && data?.status_url === statusUrl.href) { navigate(); return; }
            if (!known && data?.not_started === true && typeof data.message === 'string') { retry(data.message); return; }
            if (!known && [401, 403, 419, 429].includes(r.status)) { retry('La sesión o autorización no permitió iniciar la operación. Vuelva a iniciar sesión si es necesario.'); return; }
            unknown();
        } catch (_) { unknown(); }
    });
    window.addEventListener('beforeunload', event => { if (busy) { event.preventDefault(); event.returnValue = ''; } });
})();
</script>
@endif
</main></body></html>
