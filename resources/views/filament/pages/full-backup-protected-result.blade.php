<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Copia protegida — AsoVec</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#f5f5f4;color:#292524;margin:0;padding:1.5rem}main{max-width:760px;margin:auto;background:white;border:1px solid #d6d3d1;border-radius:12px;padding:1.5rem}h1{font-size:1.5rem}code{display:block;overflow-wrap:anywhere;background:#f5f5f4;padding:1rem;user-select:all}a{color:#92400e}.warning{border-left:4px solid #b45309;padding:.5rem .75rem;background:#fffbeb}</style></head>
<body><main><h1>Copia protegida creada y verificada</h1>
<p>{{ $name }}</p>
<p class="warning">Guarda ahora el código en un gestor de contraseñas, separado del archivo cifrado. AsoVec no lo conserva. Si lo pierdes, no podrás abrir esta copia. No recargues esta página ni compartas el código.</p>
<h2>Código de recuperación</h2><code id="recovery-code">{{ $code }}</code>
<p><a href="{{ route('asovec.protected-backups.download', ['name' => $name]) }}" download>Descargar copia protegida (.asovec)</a></p>
<p>El ZIP y el SQL locales originales permanecen sin cifrar. Custódialos de forma segura.</p>
<p><a href="{{ $backUrl }}">Volver a copias de seguridad</a></p>
</main></body></html>
