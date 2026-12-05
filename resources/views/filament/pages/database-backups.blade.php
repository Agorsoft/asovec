<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Crear una copia</x-slot>
        <p>Guarda las tablas, datos, vistas y disparadores de la base MySQL o MariaDB configurada. No incluye archivos adjuntos, código, configuración, archivo .env, rutinas almacenadas ni eventos programados del servidor SQL.</p>
        <p style="margin-top: 0.75rem">Las copias contienen datos personales y económicos. Descárgalas y consérvalas en un lugar seguro fuera del servidor. No las subas al repositorio ni las compartas por correo.</p>
        <div style="margin-top: 1rem">
            <x-filament::button wire:click="createBackup" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">
                Crear copia de seguridad
            </x-filament::button>
            <span wire:loading wire:target="createBackup">Creando copia…</span>
        </div>
        <p style="margin-top: 0.75rem">Para bases grandes, utiliza el terminal: <code>php artisan asovec:backup</code>. No ejecutes una actualización mientras se genera una copia.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Copias disponibles</x-slot>
        @error('restore')
            <div role="alert" style="border:1px solid #d97706;border-radius:8px;padding:12px;margin-bottom:12px">{{ $message }}</div>
        @enderror
        @php($backups = $this->backups())
        @if ($backups === null)
            <p>No se pudo acceder al directorio privado de copias. Compruebe los permisos del servidor.</p>
        @else
        @forelse ($backups as $backup)
            <div wire:key="backup-{{ $backup['name'] }}" style="display:flex;flex-wrap:wrap;align-items:center;gap:0.75rem;padding:0.75rem 0;border-bottom:1px solid rgba(128,128,128,.25)">
                <div style="flex:1;min-width:12rem;overflow-wrap:anywhere">
                    <strong>{{ $backup['name'] }}</strong><br>
                    {{ \Illuminate\Support\Carbon::createFromTimestamp($backup['date'], config('app.timezone'))->format('d/m/Y H:i:s') }} · {{ number_format($backup['bytes'] / 1024, 1, ',', '.') }} KB
                </div>
                <x-filament::button tag="a" :href="route('asovec.backups.download', ['name' => substr($backup['name'], 0, -4)])" color="gray">Descargar</x-filament::button>
                @if ($backup['manifest'])
                    <x-filament::button tag="a" :href="route('asovec.backups.download', ['name' => $backup['name'].'.json'])" color="gray">Manifiesto</x-filament::button>
                    <x-filament::button color="gray" wire:click="verifyBackup('{{ $backup['name'] }}')" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">Verificar</x-filament::button>
                @endif
                <x-filament::button color="danger" wire:click="deleteBackup('{{ $backup['name'] }}')" wire:confirm="¿Eliminar definitivamente esta copia del servidor?" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup,verifyBackup">Eliminar</x-filament::button>
            </div>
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
        <p style="margin-top: 1rem">Las copias manuales no se eliminan automáticamente. Conserve juntos el SQL y el manifiesto JSON. La restauración integrada solo admite copias autenticadas de la misma instalación con estructura compatible; no admite archivos SQL externos.</p>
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
