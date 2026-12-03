<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Crear una copia</x-slot>
        <p>Guarda las tablas, datos, vistas y disparadores de la base MySQL o MariaDB configurada. No incluye archivos adjuntos, código, configuración, archivo .env, rutinas almacenadas ni eventos programados del servidor SQL.</p>
        <p style="margin-top: 0.75rem">Las copias contienen datos personales y económicos. Descárgalas y consérvalas en un lugar seguro fuera del servidor. No las subas al repositorio ni las compartas por correo.</p>
        <div style="margin-top: 1rem">
            <x-filament::button wire:click="createBackup" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup">
                Crear copia de seguridad
            </x-filament::button>
            <span wire:loading wire:target="createBackup">Creando copia…</span>
        </div>
        <p style="margin-top: 0.75rem">Para bases grandes, utiliza el terminal: <code>php artisan asovec:backup</code>. No ejecutes una actualización mientras se genera una copia.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Copias disponibles</x-slot>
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
                <x-filament::button tag="a" :href="route('asovec.backups.download', ['name' => $backup['name']])" color="gray">Descargar</x-filament::button>
                <x-filament::button color="danger" wire:click="deleteBackup('{{ $backup['name'] }}')" wire:confirm="¿Eliminar definitivamente esta copia del servidor?" wire:loading.attr="disabled" wire:target="createBackup,deleteBackup">Eliminar</x-filament::button>
            </div>
        @empty
            <p>No hay copias manuales disponibles.</p>
        @endforelse
        @endif
        <p style="margin-top: 1rem">Las copias manuales no se eliminan automáticamente. La restauración no está disponible en esta versión.</p>
    </x-filament::section>
</x-filament-panels::page>
