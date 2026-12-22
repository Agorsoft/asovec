<x-filament-panels::page>
    <style>
            .asovec-external-picker > summary { cursor:pointer; font-weight:600; padding:.75rem 1rem; border:1px solid rgba(128,128,128,.65); border-radius:.5rem; background:rgba(128,128,128,.08); }
            .asovec-external-picker > summary:hover { background:rgba(128,128,128,.16); }
            .asovec-external-picker > summary:focus-visible, .asovec-external-picker input[type=file]:focus-visible { outline:2px solid currentColor; outline-offset:3px; }
            .asovec-external-picker input[type=file] { display:block; width:100%; min-width:0; max-width:100%; padding:.375rem; border:1px solid rgba(128,128,128,.65); border-radius:.5rem; cursor:pointer; color:inherit; }
            .asovec-external-picker input[type=file]::file-selector-button { cursor:pointer; font:inherit; font-weight:600; color:inherit; background:rgba(128,128,128,.14); border:1px solid rgba(128,128,128,.65); border-radius:.375rem; padding:.45rem .75rem; margin-inline-end:.65rem; }
            .asovec-external-picker input[type=file]::file-selector-button:hover { background:rgba(128,128,128,.24); }
            .asovec-external-picker input[type=file]:disabled, .asovec-external-picker input[type=file]:disabled::file-selector-button { cursor:not-allowed; opacity:.65; }
        .asovec-external-picker > summary:focus-visible, .asovec-external-picker input[type=password]:focus-visible, .asovec-external-picker input[type=checkbox]:focus-visible { outline:2px solid currentColor; outline-offset:3px; }
        .asovec-full-form { display:grid; gap:.75rem; min-width:0; margin-top:.75rem; }
        .asovec-full-form label:not(.asovec-full-check) { display:grid; gap:.25rem; min-width:0; }
        .asovec-full-form input[type=password] { display:block; width:100%; min-width:0; padding:8px; border:1px solid rgba(128,128,128,.6); border-radius:6px; background:transparent; color:inherit; }
        .asovec-full-form .asovec-full-check { display:flex; align-items:flex-start; gap:.5rem; }
        .asovec-full-form .asovec-full-check input { flex:none; margin-top:.25rem; }
        .asovec-full-form .asovec-full-actions { display:flex; flex-wrap:wrap; gap:.5rem; align-items:center; }
        .asovec-full-form .asovec-full-help { font-size:.875rem; line-height:1.5; }
        .asovec-full-notice { border:1px solid rgba(128,128,128,.5); border-radius:.5rem; padding:.75rem 1rem; margin-top:.75rem; overflow-wrap:anywhere; }
    </style>
    <x-filament::section>
        <x-slot name="heading">Crear una copia</x-slot>
        <p>Guarda las tablas, datos, vistas y disparadores de la base MySQL o MariaDB configurada. No incluye archivos adjuntos, código, configuración, archivo .env, rutinas almacenadas ni eventos programados del servidor SQL.</p>
        <p style="margin-top: 0.75rem">Las copias contienen datos personales y económicos. Descárgalas y consérvalas en un lugar seguro fuera del servidor. No las subas al repositorio ni las compartas por correo.</p>
        <div style="margin-top: 1rem">
            <x-filament::button wire:click="createBackup" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">
                Crear copia SQL
            </x-filament::button>
            <span wire:loading wire:target="createBackup">Creando copia…</span>
        </div>
        <p style="margin-top: 0.75rem">Para bases grandes, utiliza el terminal: <code>php artisan asovec:backup</code>. No ejecutes una actualización mientras se genera una copia.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Copia completa ZIP</x-slot>
        <p>Incluye el SQL firmado y los archivos duraderos referenciados: fotografías privadas, logotipos, plantillas DOCX y documentos guardados. No incluye .env, código, cachés ni archivos huérfanos. Si falta un archivo o existen adjuntos de importaciones/exportaciones históricas no admitidos, se cancela la creación del ZIP.</p>
        <p style="margin-top:.75rem">El ZIP normal contiene datos personales y no está cifrado. Para custodiar o trasladar una copia, utiliza el formato protegido .asovec. Su código de recuperación independiente no se guarda en AsoVec. Conserva el código por separado. El ZIP y SQL locales no se cifran ni se eliminan automáticamente.</p>
        @error('full_backup')
            <div role="alert" style="border:1px solid #d97706;border-radius:8px;padding:12px;margin:12px 0">{{ $message }}</div>
        @enderror
        @if (session('full_backup_created'))
            <p role="status" style="margin-top:.75rem">ZIP creado y verificado: {{ session('full_backup_created') }}</p>
        @endif
        @if (class_exists(\ZipArchive::class))
            <details class="asovec-external-picker" style="margin-top:.75rem">
                <summary>Crear copia completa ZIP</summary>
                <form method="POST" action="{{ route('asovec.full-backups.create') }}" class="asovec-full-form" wire:ignore>
                @csrf
                <label class="asovec-full-check"><input type="checkbox" name="writers_stopped" value="1" required> He detenido las colas y otros escritores externos, si existen.</label>
                <div class="asovec-full-actions"><x-filament::button type="submit">Crear copia completa ZIP</x-filament::button></div>
                </form>
            </details>
            @if (function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'))
                <details class="asovec-external-picker" style="margin-top:.75rem">
                    <summary>Crear copia completa protegida (.asovec)</summary>
                    <form method="POST" action="{{ route('asovec.full-backups.create') }}" autocomplete="off" class="asovec-full-form" wire:ignore>
                        @csrf
                        <input type="hidden" name="protected" value="1">
                        <label>Contraseña del administrador <input type="password" name="password" maxlength="1024" autocomplete="current-password" required></label>
                        <label class="asovec-full-check"><input type="checkbox" name="writers_stopped" value="1" required> He detenido escritores externos y cerrado otras pestañas.</label>
                        <label class="asovec-full-check"><input type="checkbox" name="recovery_acknowledged" value="1" required> Guardaré el código por separado; si lo pierdo, no podré descifrar esta copia.</label>
                        <div class="asovec-full-actions"><x-filament::button type="submit">Crear copia protegida (.asovec)</x-filament::button></div>
                    </form>
                </details>
            @else
                <p>La extensión PHP sodium no está disponible para cifrar copias.</p>
            @endif
        @else
            <p role="alert">La extensión PHP zip no está disponible en este entorno web.</p>
        @endif
        <p style="margin-top:.75rem">Cierra otras pestañas y detén escritores externos antes de crearla. Para copias grandes, utiliza <code>php artisan asovec:backup-full</code> en mantenimiento.</p>
        <details class="asovec-external-picker" style="margin-top:.75rem" @if($errors->has('full_import')) open @endif>
            <summary>Seleccionar y verificar copia completa ZIP o .asovec</summary>
            @error('full_import') <p role="alert" style="color:#b91c1c">{{ $message }}</p> @enderror
            <p style="margin-top:.75rem">Verifica primero la copia, sin modificar datos ni archivos de negocio. Se sustituirán los datos del destino solo tras la confirmación posterior. No se sobrescribirán archivos existentes. ZIP de hasta 32 MiB y 64 MiB descomprimidos; también se aplican los límites de PHP y del alojamiento. Para copias mayores utiliza la alternativa de terminal.</p>
            <form method="POST" enctype="multipart/form-data" action="{{ route('asovec.zip.preview') }}" autocomplete="off" class="asovec-full-form" wire:ignore>
                @csrf
                <label>Archivo ZIP o .asovec <input type="file" name="zip_file" accept=".zip,.asovec,application/zip" required></label>
                <p class="asovec-full-help">Para trasladar una copia, utiliza preferiblemente el formato protegido. No compartas la APP_KEY de tu instalación.</p>
                <label>Código de recuperación (.asovec) o APP_KEY de origen (ZIP normal; vacía solo si es la actual) <input type="password" name="source_app_key" autocomplete="off" maxlength="256"></label>
                <label>Contraseña de administrador <input type="password" name="password" autocomplete="current-password" required maxlength="1024"></label>
                <label class="asovec-full-check"><input type="checkbox" name="source_trusted" value="1" required> Confío en la instalación que creó esta copia.</label>
                <div class="asovec-full-actions"><x-filament::button type="submit" color="gray">Verificar copia</x-filament::button></div>
            </form>
            <p style="margin-top:.75rem">Alternativa: <code>php artisan asovec:backup-full-import /ruta/privada/copia.zip --check</code>.</p>
        </details>
        @php($fullBackups = $this->fullBackups())
        @if ($fullBackups === null)
            <p>No se pudo acceder al directorio privado de copias.</p>
        @else
            @forelse ($fullBackups as $backup)
                <div wire:key="full-backup-{{ $backup['name'] }}" style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;padding:.75rem 0;border-bottom:1px solid rgba(128,128,128,.25)">
                    <div style="flex:1;min-width:12rem;overflow-wrap:anywhere">
                        <strong>{{ $backup['name'] }}</strong><br>
                        {{ number_format($backup['bytes'] / 1048576, 2, ',', '.') }} MiB
                    </div>
                    <x-filament::button tag="a" :href="route('asovec.full-backups.download', ['name' => $backup['name']])" color="gray">Descargar ZIP</x-filament::button>
                    <x-filament::button color="gray" wire:click="verifyFullBackup('{{ $backup['name'] }}')" wire:loading.attr="disabled">Verificar</x-filament::button>
                    @if (function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') && class_exists(\ZipArchive::class))
                        <details class="asovec-external-picker" style="width:100%">
                            <summary>Proteger este ZIP</summary>
                            <form method="POST" action="{{ route('asovec.protected-backups.protect') }}" autocomplete="off" class="asovec-full-form" wire:ignore>
                                @csrf
                                <input type="hidden" name="name" value="{{ $backup['name'] }}">
                                <label>Contraseña del administrador <input type="password" name="password" maxlength="1024" autocomplete="current-password" required></label>
                                <label class="asovec-full-check"><input type="checkbox" name="recovery_acknowledged" value="1" required> Guardaré el código de recuperación por separado.</label>
                                <div class="asovec-full-actions"><x-filament::button type="submit">Generar copia protegida</x-filament::button></div>
                            </form>
                        </details>
                    @endif
                    <x-filament::button color="danger" wire:click="deleteFullBackup('{{ $backup['name'] }}')" wire:confirm="¿Eliminar definitivamente este ZIP del servidor?" wire:loading.attr="disabled">Eliminar</x-filament::button>
                </div>
            @empty
                <p style="margin-top:.75rem">No hay copias completas ZIP.</p>
            @endforelse
        @endif
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Copias completas protegidas (.asovec)</x-slot>
        <p>El listado no comprueba el cifrado: utiliza la verificación de importación con el código correspondiente. El código no se puede volver a mostrar.</p>
        @php($protectedBackups = $this->protectedBackups())
        @if ($protectedBackups === null)
            <p>No se pudo acceder al directorio privado.</p>
        @else
            @forelse ($protectedBackups as $backup)
                <div wire:key="protected-backup-{{ $backup['name'] }}" style="display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;padding:.75rem 0;border-bottom:1px solid rgba(128,128,128,.25)">
                    <div style="flex:1;min-width:12rem;overflow-wrap:anywhere"><strong>{{ $backup['name'] }}</strong><br>{{ number_format($backup['bytes'] / 1048576, 2, ',', '.') }} MiB</div>
                    <x-filament::button tag="a" :href="route('asovec.protected-backups.download', ['name' => $backup['name']])" color="gray">Descargar copia protegida</x-filament::button>
                    <x-filament::button color="danger" wire:click="deleteProtectedBackup('{{ $backup['name'] }}')" wire:confirm="¿Eliminar definitivamente esta copia protegida del servidor?" wire:loading.attr="disabled">Eliminar</x-filament::button>
                </div>
            @empty
                <p>No hay copias completas protegidas.</p>
            @endforelse
        @endif
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Copias SQL disponibles</x-slot>
        @error('restore')
            <div role="alert" style="border:1px solid #d97706;border-radius:8px;padding:12px;margin-bottom:12px">{{ $message }}</div>
        @enderror
        @error('credential_general')
            <div role="alert" style="border:1px solid #dc2626;padding:10px;border-radius:6px">{{ $message }}</div>
        @enderror
        @php($backups = $this->backups())
        @if ($backups === null)
            <p>No se pudo acceder al directorio privado de copias. Compruebe los permisos del servidor.</p>
        @else
        @forelse ($backups as $backup)
            <div wire:key="backup-{{ $backup['name'] }}" style="display:flex;flex-wrap:wrap;align-items:center;gap:0.75rem;padding:0.75rem 0;border-bottom:1px solid rgba(128,128,128,.25)">
                <div style="flex:1;min-width:12rem;overflow-wrap:anywhere">
                    <strong>{{ $backup['name'] }}</strong>
                    @if ($backup['preventive'] ?? false)<span style="margin-left:.5rem;font-weight:600">· Copia preventiva</span>@endif<br>
                    {{ \Illuminate\Support\Carbon::createFromTimestamp($backup['date'], config('app.timezone'))->format('d/m/Y H:i:s') }} · {{ number_format($backup['bytes'] / 1024, 1, ',', '.') }} KB
                    @if ($backup['external'] ?? false)<br><span>Manifiesto para traslado externo disponible</span>@elseif ($backup['manifest'])<br><span style="color:#b45309">Solo restauración local; consulte el esquema SQL externo en Diagnóstico del entorno.</span>@endif
                </div>
                <x-filament::button tag="a" :href="route('asovec.backups.download', ['name' => substr($backup['name'], 0, -4)])" color="gray">Descargar</x-filament::button>
                @if ($backup['manifest'])
                    <x-filament::button tag="a" :href="route('asovec.backups.download', ['name' => $backup['name'].'.json'])" color="gray">Manifiesto</x-filament::button>
                    <x-filament::button color="gray" wire:click="verifyBackup('{{ $backup['name'] }}')" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">Verificar</x-filament::button>
                @endif
                <x-filament::button color="danger" wire:click="deleteBackup('{{ $backup['name'] }}')" wire:confirm="¿Eliminar definitivamente esta copia del servidor?" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">Eliminar</x-filament::button>
            </div>
            @if ($backup['external'] ?? false)
                @php($credentialError = 'credential_'.hash('sha256', $backup['name']))
                <details style="padding:.75rem;border:1px solid rgba(128,128,128,.35);border-radius:8px;margin:.5rem 0" @if($errors->has($credentialError)) open @endif>
                    <summary style="cursor:pointer;font-weight:600">Obtener credencial cifrada de traslado</summary>
                    @error($credentialError)
                        <div role="alert" style="border:2px solid #dc2626;border-radius:8px;padding:12px;margin:12px 0">{{ $message }}</div>
                    @enderror
                    <form method="POST" action="{{ route('asovec.sql.credential') }}" autocomplete="off" style="display:grid;gap:.75rem;margin-top:.75rem">
                        @csrf
                        <input type="hidden" name="name" value="{{ $backup['name'] }}">
                        <p>Genera una credencial cifrada para este manifiesto, válida durante una hora. No muestra la APP_KEY. Mantenga la credencial y su código de apertura separados.</p>
                        <label>Contraseña actual del administrador <input type="password" name="password" required maxlength="1024" autocomplete="current-password" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit"></label>
                        <label><input type="checkbox" name="transfer_acknowledged" value="1" required> Confirmo que el destino es de confianza y que custodiaré ambos valores como secretos.</label>
                        <div><x-filament::button type="submit" color="gray">Generar credencial</x-filament::button></div>
                    </form>
                </details>
            @endif
            @if ($backup['manifest'])
                <details wire:key="restore-{{ $backup['name'] }}" style="padding:0.75rem;border:1px solid rgba(128,128,128,.35);border-radius:8px;margin:0.5rem 0;overflow-wrap:anywhere">
                    <summary style="cursor:pointer;font-weight:600">Restaurar esta copia</summary>
                    <form method="POST" action="{{ route('asovec.restore.start') }}" style="display:grid;gap:0.75rem;margin-top:0.75rem" autocomplete="off">
                        @csrf
                        <input type="hidden" name="name" value="{{ $backup['name'] }}">
                        <p style="font-weight:600">Atención: se sustituirán todos los datos de la base seleccionada por los de esta copia. Se hará primero una copia preventiva.</p>
                        <p>Destino: <strong>{{ $this->restoreDatabaseName() }}</strong>. Copia: <strong>{{ $backup['name'] }}</strong>.</p>
                        <p>Asovec bloqueará nuevas peticiones, comprobará la copia y gestionará el mantenimiento. Las sesiones antiguas se invalidarán; vuelva a iniciar sesión con las credenciales de la copia restaurada.</p>
                        <label style="display:grid;gap:0.25rem">Escriba exactamente <strong>RESTAURAR {{ $this->restoreDatabaseName() }}</strong>
                            <input name="confirmation" required maxlength="250" autocomplete="off" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit">
                        </label>
                        <label style="display:grid;gap:0.25rem">Contraseña actual del administrador
                            <input type="password" name="password" required maxlength="1024" autocomplete="current-password" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit">
                        </label>
                        <label style="display:flex;align-items:flex-start;gap:0.5rem"><input type="checkbox" name="writers_stopped" value="1" required style="margin-top:0.3rem"> <span>Confirmo que las colas, tareas cron y otros procesos externos que puedan escribir en esta base están detenidos (o no existen), que dispongo de una copia descargada y que acepto perder los cambios posteriores a la copia seleccionada.</span></label>
                        <div><x-filament::button type="submit" color="danger">Confirmar restauración</x-filament::button></div>
                    </form>
                </details>
                <details style="padding:0.5rem 0;overflow-wrap:anywhere">
                    <summary>Opciones de emergencia desde terminal</summary>
                    <p>Verificación sin modificar datos:</p>
                    <code>php artisan asovec:restore {{ $backup['name'] }} --check</code>
                    <p style="margin-top:0.5rem">Detenga colas, cron y usuarios, active el mantenimiento y conserve una copia externa. Después:</p>
                    <code>php artisan asovec:restore {{ $backup['name'] }}</code>
                    <p>La operación exige confirmación y crea una copia previa. No levante el mantenimiento hasta comprobar el resultado.</p>
                </details>
            @else
                <p style="padding:0.5rem 0">Copia antigua sin manifiesto: disponible para descarga, no para restauración integrada.</p>
            @endif
        @empty
            <p>No hay copias manuales disponibles.</p>
        @endforelse
        @endif
        <p style="margin-top: 1rem">Las copias manuales no se eliminan automáticamente. Conserve juntos el SQL y el manifiesto JSON. La restauración local admite copias autenticadas de esta instalación. Para trasladar los datos a otra instalación, utilice el apartado de importación SQL externa.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Importar copia SQL de otra instalación</x-slot>
        <p>Utilice el mismo archivo SQL de copia de seguridad y su manifiesto JSON. Genere una copia nueva con esta versión en origen. El SQL externo se autentica y se leen sus datos, sin ejecutar sus instrucciones de estructura ni modificar el .env del destino.</p>
        <p style="margin-top:.75rem">Límite de verificación: 128 MiB de SQL (sujeto a los límites del alojamiento). La importación web directa admite hasta 32 MiB de registros preparados y 50.000 registros; para copias mayores utilice el terminal. No necesita el lanzador independiente para esta importación. Los archivos SQL contienen datos personales sin cifrado general del archivo: consérvelos de forma segura. No se incluyen documentos físicos. La configuración SMTP del destino se conserva y el envío de correo se desactiva.</p>
        @if (config('updates.portable_cross_engine_test') === true)
            <p style="margin-top:.75rem;border:1px solid #d97706;padding:10px;border-radius:6px">Traslados experimentales entre MySQL y MariaDB habilitados. Utilizar solo en una instalación aislada de pruebas.</p>
        @endif
        @error('external_sql')
            <div role="alert" style="border:2px solid #dc2626;border-radius:8px;padding:12px;margin:12px 0"><strong>No se pudo completar la operación:</strong> {{ $message }}</div>
        @enderror
        <details class="asovec-external-picker" style="margin-top:.75rem" @if($errors->has('external_sql')) open @endif>
            <summary>Seleccionar y verificar copia externa</summary>
            <form method="POST" enctype="multipart/form-data" action="{{ route('asovec.sql.preview') }}" autocomplete="off" style="display:grid;gap:.75rem;margin-top:.75rem"
                wire:ignore
                x-data="{
                    busy: false, filesReady: false, progress: 0, phase: '', error: '',
                    send(event) {
                        if (this.busy) return;
                        const form = event.target;
                        if (!form.reportValidity()) return;
                        const payload = new FormData(form);
                        this.busy = true; this.progress = 0; this.phase = 'upload'; this.error = '';
                        const xhr = new XMLHttpRequest();
                        const fail = (message) => {
                            this.busy = false; this.phase = ''; this.error = message;
                            form.querySelectorAll('input[type=password]').forEach(input => input.value = '');
                        };
                        xhr.open('POST', form.action);
                        xhr.responseType = 'json';
                        xhr.setRequestHeader('Accept', 'application/json');
                        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                        xhr.upload.onprogress = (e) => { if (e.lengthComputable) this.progress = Math.min(100, Math.floor(100 * e.loaded / e.total)); };
                        xhr.upload.onload = () => { this.progress = 100; this.phase = 'verify'; };
                        xhr.onload = () => {
                            const data = xhr.response;
                            if (xhr.status === 200 && typeof data?.url === 'string') {
                                try {
                                    const url = new URL(data.url, location.href);
                                    if (url.origin !== location.origin) throw new Error();
                                    location.assign(url.href); return;
                                } catch (_) { fail('No se pudo abrir el resumen. Revise la URL y HTTPS de Asovec.'); return; }
                            }
                            if (xhr.status === 413) fail('La subida supera el límite del servidor.');
                            else if (xhr.status === 419 || xhr.status === 401) fail('La sesión ha caducado. Recargue la página e inicie sesión.');
                            else if (xhr.status === 422 && typeof data?.message === 'string') fail(data.message);
                            else fail('No se pudo verificar la copia. Revise el tamaño, la sesión y el diagnóstico. No se han importado datos.');
                        };
                        xhr.onerror = xhr.onabort = xhr.ontimeout = () => fail('Se interrumpió la carga o verificación. Puede volver a intentarlo; todavía no se ha importado la base.');
                        try { xhr.send(payload); } catch (_) { fail('No se pudo enviar la copia.'); }
                    }
                }" x-on:submit.prevent="send($event)"
                x-on:change="filesReady = $refs.sql.files.length === 1 &amp;&amp; $refs.manifest.files.length === 1">
                @csrf
                <fieldset x-bind:disabled="busy" style="display:grid;gap:.75rem;min-width:0">
                <label style="display:grid;gap:.25rem">Archivo de copia SQL<input type="file" name="sql_file" x-ref="sql" accept=".sql" required style="max-width:100%"></label>
                <label style="display:grid;gap:.25rem">Manifiesto JSON de la misma copia<input type="file" name="manifest_file" x-ref="manifest" accept=".json,application/json" required style="max-width:100%"></label>
                <label style="display:grid;gap:.25rem">Credencial cifrada de traslado (obtenida en origen)<input type="password" name="transfer_credential" maxlength="1024" autocomplete="off" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit"></label>
                <label style="display:grid;gap:.25rem">Código de apertura de la credencial<input type="password" name="transfer_code" maxlength="64" autocomplete="off" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit"></label>
                <details><summary>Alternativa avanzada: APP_KEY manual</summary><label style="display:grid;gap:.25rem">Clave de origen (deje vacía si usa credencial)<input type="password" name="source_app_key" maxlength="256" autocomplete="off" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit"></label></details>
                <p style="font-size:.875rem">Se conservan las contraseñas de los usuarios importados y la configuración SMTP de destino. Se restablecen los datos de doble factor de los usuarios importados, se invalidan las sesiones anteriores y se desactiva el envío de correo.</p>
                <label style="display:grid;gap:.25rem">Contraseña actual del administrador de destino<input type="password" name="password" required maxlength="1024" autocomplete="current-password" style="padding:8px;border:1px solid rgba(128,128,128,.6);border-radius:6px;background:transparent;color:inherit"></label>
                <label><input type="checkbox" name="source_trusted" value="1" required> Confirmo que los archivos y la clave proceden de una instalación de Asovec de confianza.</label>
                <div><x-filament::button type="submit" color="gray" x-bind:disabled="busy || !filesReady">Cargar, verificar y mostrar resumen</x-filament::button></div>
                </fieldset>
                <div x-show="busy" x-cloak role="status" aria-live="polite" style="display:grid;gap:.5rem">
                    <span x-show="phase === 'upload'">Subiendo SQL y manifiesto… <strong x-text="progress + '%' "></strong></span>
                    <progress x-show="phase === 'upload'" max="100" x-bind:value="progress" style="width:100%" aria-label="Progreso real de subida"></progress>
                    <span x-show="phase === 'verify'">Archivos recibidos. Verificando firma, estructura y preparando registros…</span>
                    <progress x-show="phase === 'verify'" style="width:100%" aria-label="Verificación en curso"></progress>
                </div>
                <div x-show="error !== ''" x-cloak role="alert" style="border:2px solid #dc2626;border-radius:8px;padding:12px" x-text="error"></div>
            </form>
        </details>
        <p style="margin-top:.75rem">Alternativa de terminal: <code>php artisan asovec:sql-import /ruta/copia.sql --check</code>. El comando solicitará la clave de origen de forma oculta y buscará el manifiesto copia.sql.json. No incluya claves en comandos, correos o capturas.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Historial de restauraciones web</x-slot>
        @php($labels = ['queued'=>'Pendiente de inicio','checking'=>'Verificando','maintenance'=>'Mantenimiento','backing_up'=>'Creando copia preventiva','importing'=>'Restaurando','recovering'=>'Recuperando copia preventiva','verifying'=>'Comprobaciones finales','restored'=>'Restauración completada','rolled_back'=>'Recuperada copia preventiva','failed'=>'Rechazada antes de importar','blocked'=>'Requiere intervención','released'=>'Bloqueo retirado'])
        @forelse ($this->restoreHistory() as $entry)
            <div style="padding:0.75rem 0;border-bottom:1px solid rgba(128,128,128,.25);overflow-wrap:anywhere">
                <strong>{{ $labels[$entry['phase']] ?? 'Estado desconocido' }}</strong> · {{ \Illuminate\Support\Carbon::createFromTimestamp($entry['updated_at'], config('app.timezone'))->format('d/m/Y H:i:s') }}<br>
                {{ $entry['name'] }}
                @if ($entry['prior'])<br>Copia preventiva: {{ $entry['prior'] }}@endif
            </div>
        @empty
            <p>No hay restauraciones web registradas.</p>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
