<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Comprobaciones del servidor</x-slot>
        <p>Comprueba las capacidades del entorno actual sin crear copias, modificar datos, actualizar ni restaurar la aplicación.</p>
        <p style="margin-top:0.75rem">Los resultados son orientativos: no garantizan los permisos de volcado, la ejecución independiente ni una restauración efectiva. Los procesos externos deben detenerse antes de restaurar.</p>
        <div style="margin-top:1rem;display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
            <x-filament::button wire:click="runDiagnostics" wire:loading.attr="disabled" wire:target="runDiagnostics">Ejecutar diagnóstico</x-filament::button>
            <span wire:loading wire:target="runDiagnostics" role="status">Comprobando…</span>
        </div>
    </x-filament::section>
    @foreach (collect($results)->groupBy('group') as $group => $rows)
        <x-filament::section>
            <x-slot name="heading">{{ $group }}</x-slot>
            @foreach ($rows as $row)
                <div style="display:flex;align-items:flex-start;gap:0.75rem;flex-wrap:wrap;padding:0.65rem 0;border-bottom:1px solid rgba(128,128,128,.25)">
                    <div style="flex:1;min-width:12rem;overflow-wrap:anywhere">
                        <strong>{{ $row['label'] }}</strong><br>
                        {{ $row['detail'] }}
                    </div>
                    <x-filament::badge :color="match($row['status']) { 'ok' => 'success', 'error' => 'danger', 'warning' => 'warning', default => 'gray' }">
                        {{ match($row['status']) { 'ok' => 'Comprobado', 'error' => 'No disponible', 'warning' => 'Revisar', default => 'Información' } }}
                    </x-filament::badge>
                </div>
            @endforeach
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
