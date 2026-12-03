@php $errors = $errors ?? new \Illuminate\Support\ViewErrorBag; @endphp
<div class="bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 shadow-sm rounded-lg p-6 space-y-6">
    <h3 class="text-lg font-semibold text-sky-800 dark:text-sky-400">Actualizador de la aplicación</h3>

    <div class="border rounded-lg p-4 border-gray-300 dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
        <strong>Versión del código: {{ $installedVersion ?? 'Sin identificar' }}</strong>
        <p class="text-sm">La versión identifica el código instalado. Si hubo un fallo de migración, consulte el estado de recuperación antes de utilizar la aplicación.</p>
    </div>

    <p class="text-sm text-slate-600 dark:text-slate-400">Admite ZIP completos y parciales. Durante la instalación el sitio puede mostrar temporalmente mantenimiento (503); no reinicie la actualización. Utilice paquetes de confianza y conserve una copia externa de archivos y base de datos.</p>

    <div class="space-y-2">
        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300">Actualizar desde URL pública</label>
        <div class="flex gap-3">
            <input type="text" wire:model.lazy="url" placeholder="https://mi-servidor/updates/app-20260530.zip" class="border rounded-md px-3 py-2 w-2/3 focus:outline-none focus:ring-2 focus:ring-sky-300 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600 dark:placeholder:text-gray-500" />
            <input type="text" wire:model.lazy="checksum" placeholder="Checksum SHA256 (opcional)" class="border rounded-md px-3 py-2 w-1/3 focus:outline-none focus:ring-2 focus:ring-sky-300 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600 dark:placeholder:text-gray-500" />
            <button wire:click="startFromUrl" wire:loading.attr="disabled" wire:target="startFromUrl,startFromUpload" class="ml-2 inline-flex items-center gap-2 bg-sky-600 hover:bg-sky-700 text-white rounded-md px-4 py-2 text-sm">
                <svg wire:loading wire:target="startFromUrl" class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a12 12 0 00-12 12h4z"></path></svg>
                <span>Actualizar desde URL</span>
            </button>
        </div>
    </div>

    <div class="space-y-2">
        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300">O suba un paquete (.zip)</label>
        <div class="flex items-center gap-3">
            <input type="file" accept=".zip,application/zip" wire:model="package" class="border rounded-md px-3 py-2 text-sm" />
            <button wire:click="startFromUpload" wire:loading.attr="disabled" wire:target="startFromUpload,startFromUrl" class="inline-flex items-center gap-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md px-4 py-2 text-sm">
                <svg wire:loading wire:target="startFromUpload" class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a12 12 0 00-12 12h4z"></path></svg>
                <span>Subir y actualizar</span>
            </button>
            @error('package') <span class="text-sm text-red-600 dark:text-red-400">{{ $message }}</span> @enderror
        </div>
    </div>

    <div class="flex items-center gap-3">
        <strong class="text-sm">Estado:</strong>
        @php
            $badgeClass = match($status) {
                'running' => 'bg-yellow-100 text-yellow-800
                            dark:bg-yellow-900 dark:text-yellow-300',
                'queued' => 'bg-blue-100 text-blue-800
                            dark:bg-blue-900 dark:text-blue-300',
                'failed' => 'bg-red-100 text-red-800
                            dark:bg-red-900 dark:text-red-300',
                'completed' => 'bg-emerald-100 text-emerald-800
                                dark:bg-emerald-900 dark:text-emerald-300',
                default => 'bg-gray-100 text-gray-800
                            dark:bg-gray-800 dark:text-gray-300',
            };
        @endphp
        <span class="px-2 py-1 rounded text-sm {{ $badgeClass }}">{{ $status }}</span>
    </div>

    <div id="app-updater-logs" data-runid="{{ $runId ?? '' }}" class="" x-data>
        <div class="flex items-center justify-between">
            <strong class="text-sm">Logs:</strong>
            <span class="text-xs text-slate-500 dark:text-slate-400">Actualizando cada 1s</span>
        </div>
        <pre id="app-updater-logs-pre" class="mt-2 bg-slate-50 dark:bg-gray-950 text-slate-700 dark:text-gray-300 border border-gray-300 dark:border-gray-700 rounded-md p-4 text-xs leading-5 max-h-72 overflow-auto">@foreach($logs as $l){{ $l }}
@endforeach</pre>
    </div>

    <div class="space-y-2">
        <h3 class="text-lg font-semibold">Historial de actualizaciones</h3>
        <p class="text-sm">Últimos 20 intentos registrados desde la incorporación del control de versiones. Recargue la página después de una actualización.</p>
        @if (count($updateHistory ?? []))
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead><tr class="border-b border-gray-200 dark:border-gray-700"><th class="p-2">Fecha</th><th class="p-2">Anterior</th><th class="p-2">Paquete</th><th class="p-2">Resultado</th></tr></thead>
                    <tbody>
                        @foreach ($updateHistory as $entry)
                            <tr class="border-b border-gray-200 dark:border-gray-700">
                                <td class="p-2">{{ $entry['started_at'] }}</td>
                                <td class="p-2">{{ $entry['previous_version'] ?? 'Sin identificar' }}</td>
                                <td class="p-2">{{ $entry['package_version'] ?? 'Sin identificar' }}</td>
                                <td class="p-2">{{ match($entry['status']) {
                                    'completed' => 'Aplicada',
                                    'unchanged' => 'Sin cambios',
                                    'failed' => 'Fallida',
                                    'recovery_required' => 'Requiere recuperación',
                                    'running' => 'En curso o interrumpida',
                                    default => 'Desconocido',
                                } }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm">Todavía no hay intentos registrados con el nuevo sistema.</p>
        @endif
    </div>

    <script>
        (function () {
            // Manejar polling fuera de Livewire para evitar errores si el backend cambia durante actualización.
            let intervalId = null;

            function startPolling(runId) {
                if (!runId) return;
                if (intervalId) clearInterval(intervalId);
                const url = '/_update-status/' + encodeURIComponent(runId);
                async function poll() {
                    try {
                        const res = await fetch(url, { credentials: 'same-origin' });
                        if (!res.ok) return;
                        const j = await res.json();
                        const pre = document.getElementById('app-updater-logs-pre');
                        if (pre) {
                            pre.textContent = (j.logs || []).join('\n');
                        }
                        // Si está en estado terminal, dejar de pollear
                        if (j.status === 'completed' || j.status === 'failed') {
                            clearInterval(intervalId);
                            intervalId = null;
                        }
                    } catch (err) {
                        // No hacer nada, el fetch puede fallar si la app cambia durante el update
                    }
                }
                // Poll inmediato y luego cada 1s
                poll();
                intervalId = setInterval(poll, 1000);
            }

            // Arrancar si hay runId ya presente en la carga inicial
            document.addEventListener('DOMContentLoaded', function () {
                const container = document.getElementById('app-updater-logs');
                if (container) {
                    const rid = container.dataset.runid || '';
                    if (rid) startPolling(rid);
                }
            });

            // También reiniciar polling tras cada respuesta Livewire (cuando runId cambie tras dispatch)
            if (window.Livewire) {
                window.Livewire.hook('message.processed', function () {
                    const container = document.getElementById('app-updater-logs');
                    if (!container) return;
                    const rid = container.dataset.runid || '';
                    if (rid && !intervalId) startPolling(rid);
                });
            }
        })();
    </script>
</div>
