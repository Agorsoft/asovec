<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Verificación de copia completa ZIP — AsoVec</title>
<style>
body{font:16px/1.5 system-ui,sans-serif;background:#f5f5f4;color:#292524;margin:0;padding:1.5rem}main{max-width:760px;margin:auto;background:white;border:1px solid #d6d3d1;border-radius:12px;padding:1.5rem}h1{font-size:1.5rem}label{display:block;margin:.75rem 0}input:not([type=checkbox]){display:block;width:100%;box-sizing:border-box;padding:.5rem;border:1px solid #a8a29e;border-radius:4px}code{overflow-wrap:anywhere}button{background:#9f1239;color:white;font:inherit;font-weight:bold;border:0;border-radius:6px;padding:.7rem 1rem;cursor:pointer}a{color:#92400e}.warning{border-left:4px solid #b45309;padding:.5rem .75rem;background:#fffbeb}dt{font-weight:bold}dd{margin:0 0 .4rem}small{display:block}
</style>
</head>
<body><main>
<h1>ZIP autenticado y compatible</h1>
<p>No se han modificado datos ni archivos de negocio.</p>
<dl><dt>Origen / destino</dt><dd>{{ $source }} → {{ $destination }}</dd><dt>Base de destino</dt><dd>{{ $database }}</dd><dt>Registros de negocio</dt><dd>{{ $rows }}</dd><dt>Archivos</dt><dd>{{ $count }} ({{ $new }} nuevos; {{ $count - $new }} idénticos)</dd><dt>SHA256 del ZIP</dt><dd><code>{{ $sha }}</code></dd></dl>
<p class="warning">Esta operación sustituye los datos de destino. Conserva el SMTP local, desactiva el correo, invalida sesiones y reinicializa 2FA según la política SQL portable. No sobrescribe ni elimina archivos previos; pueden quedar archivos sin vincular. Dispón de una copia independiente del destino.</p>
<p>La comprobación caduca en 15 minutos. Vuelve a seleccionar exactamente el mismo ZIP y proporciona la clave de nuevo: no conservamos la clave ni el archivo subido entre peticiones.</p>
<p><a href="{{ $statusUrl }}" target="_blank" rel="noopener noreferrer">Abrir estado de la operación en otra pestaña</a>. Guarda este enlace privado si se interrumpe la conexión. Antes de iniciar la restauración aún no habrá registro; recarga esa pestaña después de confirmar.</p>
<form method="POST" enctype="multipart/form-data" action="{{ route('asovec.zip.start') }}" autocomplete="off">
@csrf
<input type="hidden" name="preview_ticket" value="{{ $ticket }}">
<label>El mismo ZIP <input name="zip_file" type="file" accept=".zip,.asovec,application/zip" required></label>
<label>Código de recuperación (.asovec) o APP_KEY de origen (ZIP normal; vacía solo si coincide con la actual) <input name="source_app_key" type="password" maxlength="256" autocomplete="off"></label>
<label>Contraseña de administrador <input name="password" type="password" maxlength="1024" autocomplete="current-password" required></label>
<label>Escribe exactamente <code>RESTAURAR {{ $database }}</code> <input name="confirmation" type="text" maxlength="250" required autocomplete="off"></label>
<label><input name="source_trusted" type="checkbox" value="1" required> Confío en el origen.</label>
<label><input name="writers_stopped" type="checkbox" value="1" required> He detenido todos los escritores externos y cerrado otras pestañas.</label>
<label><input name="independent_backup" type="checkbox" value="1" required> Dispongo de respaldo completo independiente del destino.</label>
<button type="submit">Restaurar copia completa ZIP</button>
</form>
<p><a href="{{ $backUrl }}">Cancelar y volver a copias de seguridad</a></p>
</main></body></html>
