@php $errors = $errors ?? new \Illuminate\Support\ViewErrorBag; @endphp
<div class="bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 shadow-sm rounded-lg p-6 space-y-6">
    <h3 class="text-lg font-semibold text-sky-800 dark:text-sky-400">Actualizador de la aplicación</h3>

    <div class="border rounded-lg p-4 border-gray-300 dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
        <strong>Versión del código: {{ $installedVersion ?? 'Sin identificar' }}</strong>
        <p class="text-sm">La versión identifica el código instalado. Si hubo un fallo de migración, consulte el estado de recuperación antes de utilizar la aplicación.</p>
    </div>

    <p class="text-sm text-slate-600 dark:text-slate-400">Admite ZIP completos y parciales. Durante la instalación el sitio puede mostrar temporalmente mantenimiento (503); no reinicie la actualización. Si el mantenimiento persiste, revise el historial y los registros por SSH antes de reabrir el sitio. Puede cerrar esta página una vez recibida la solicitud. Utilice paquetes de confianza y conserve una copia externa de archivos y base de datos.</p>

    <fieldset class="space-y-6" x-data="{ uploading: false, ready: false, uploadError: false, progress: 0 }"
        wire:loading.attr="disabled" wire:target="startFromUpload,startFromUrl">
    <div class="space-y-2 border rounded-lg p-4 border-gray-300 dark:border-gray-700">
        <label for="app-update-checksum" class="block text-sm font-medium text-slate-700 dark:text-slate-300">SHA256 del paquete (obligatorio para URL)</label>
        <input id="app-update-checksum" type="text" wire:model="checksum" maxlength="64" autocomplete="off" autocapitalize="none" spellcheck="false"
            aria-describedby="app-update-checksum-help" x-bind:disabled="uploading || $wire.status === 'running'"
            placeholder="64 caracteres hexadecimales" class="block w-full border rounded-md px-3 py-2 font-mono text-sm bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600 dark:placeholder:text-gray-500" />
        <p id="app-update-checksum-help" class="text-sm text-slate-600 dark:text-slate-400">Obligatorio al actualizar desde URL HTTPS; opcional al subir un ZIP local. Introduzca la huella facilitada por el distribuidor. Si deja el campo vacío al subir un ZIP, se calcula su huella automáticamente, sin comprobar su procedencia.</p>
        @error('checksum') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
    </div>

    <div class="space-y-2">
        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300">Actualizar desde URL HTTPS pública directa</label>
        <div class="flex gap-3">
            <input type="text" wire:model.lazy="url" placeholder="https://mi-servidor/updates/app-20260530.zip" class="border rounded-md px-3 py-2 flex-1 min-w-0 focus:outline-none focus:ring-2 focus:ring-sky-300 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600 dark:placeholder:text-gray-500" />
            <button wire:click="startFromUrl" x-bind:disabled="uploading || $wire.status === 'running'" class="disabled:opacity-50 disabled:cursor-not-allowed ml-2 inline-flex items-center gap-2 bg-sky-600 hover:bg-sky-700 text-white rounded-md px-4 py-2 text-sm">
                <svg wire:loading wire:target="startFromUrl" class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a12 12 0 00-12 12h4z"></path></svg>
                <span>Actualizar desde URL</span>
            </button>
        </div>
    </div>

    <div class="space-y-2">
        <label class="block text-sm font-medium text-slate-700 dark:text-slate-300">O suba un paquete (.zip)</label>
        <div class="flex items-center gap-3">
            <input type="file" accept=".zip,application/zip" wire:model="package"
                x-ref="zip" x-bind:disabled="uploading || $wire.status === 'running'"
                x-on:click="if (!ready || !$wire.packageReady) $refs.zip.value = ''"
                x-on:change.capture="ready = false; uploadError = false; uploading = $event.target.files.length > 0; progress = 0"
                x-on:livewire-upload-start="uploading = true; ready = false; progress = 0"
                x-on:livewire-upload-progress="progress = $event.detail.progress"
                x-on:livewire-upload-finish="uploading = false; ready = true; progress = 100"
                x-on:livewire-upload-error="uploading = false; ready = false; uploadError = true; $refs.zip.value = ''"
                x-on:livewire-upload-cancel="uploading = false; ready = false; $refs.zip.value = ''" class="border rounded-md px-3 py-2 text-sm" />
            <button wire:click="startFromUpload" disabled x-bind:disabled="uploading || !ready || !$wire.packageReady || $wire.status === 'running'" class="disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-md px-4 py-2 text-sm">
                <svg wire:loading wire:target="startFromUpload" class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a12 12 0 00-12 12h4z"></path></svg>
                <span>Subir y actualizar</span>
            </button>

        </div>
        <div x-show="uploading" x-cloak role="status" class="text-sm">
            <span>Subiendo archivo al servidor… <span x-text="progress + '%' "></span></span>
            <progress class="w-full" max="100" x-bind:value="progress" aria-label="Progreso de subida"></progress>
        </div>
        <p x-show="ready && !uploading && $wire.packageReady" x-cloak role="status" class="text-sm text-emerald-700 dark:text-emerald-400">Archivo recibido y preparado para actualizar.</p>
        <p x-show="uploadError" x-cloak role="alert" class="text-sm text-red-600 dark:text-red-400">No se pudo subir el archivo. Vuelva a seleccionarlo.</p>
        @error('package') <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
    </div>

    </fieldset>

    <div class="flex items-center gap-3">
        <strong class="text-sm">Estado:</strong>
        @php
            $badgeClass = match($status) {
                'running' => 'bg-yellow-100 text-yellow-800
                            dark:bg-yellow-900 dark:text-yellow-300',
                'queued' => 'bg-blue-100 text-blue-800
                            dark:bg-blue-900 dark:text-blue-300',
                'failed', 'recovery_required' => 'bg-red-100 text-red-800
                            dark:bg-red-900 dark:text-red-300',
                'completed' => 'bg-emerald-100 text-emerald-800
                                dark:bg-emerald-900 dark:text-emerald-300',
                default => 'bg-gray-100 text-gray-800
                            dark:bg-gray-800 dark:text-gray-300',
            };
        @endphp
        <span id="app-updater-status" class="px-2 py-1 rounded text-sm {{ $badgeClass }}">{{ $status }}</span>
    </div>

    <div id="app-updater-logs" data-runid="{{ $runId ?? '' }}" x-data="{
        timer: null, busy: false, lastRun: '', terminal: false, note: '',
        init() { this.timer = setInterval(() => this.poll(), 2000) },
        destroy() { clearInterval(this.timer) },
        async poll() {
            const id = this.$el.dataset.runid;
            if (id !== this.lastRun) { this.lastRun = id; this.terminal = false; this.note = '' }
            if (!id || this.busy || this.terminal) return;
            this.busy = true;
            try {
                const response = await fetch(@js(url('/_update-status')) + '/' + encodeURIComponent(id), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                if (this.$el.dataset.runid !== id) return;
                if (response.status === 503) { this.note = 'Mantenimiento: espere a que finalice. Si persiste, revise por SSH.'; return }
                if (!response.ok || response.redirected) { this.note = 'No se puede consultar el estado. Compruebe la sesión.'; return }
                const result = await response.json();
                if (this.$el.dataset.runid !== id) return;
                const pre = document.getElementById('app-updater-logs-pre');
                if (pre && result.logs?.length) pre.textContent = result.logs.join(String.fromCharCode(10));
                const status = document.getElementById('app-updater-status');
                if (status) status.textContent = result.status;
                this.terminal = ['completed', 'failed', 'recovery_required'].includes(result.status);
                this.note = this.terminal ? 'Proceso finalizado. Recargue la página para consultar el historial.' : '';
            } catch (_) { this.note = 'Conexión temporalmente no disponible. No reinicie la actualización.' }
            finally { this.busy = false }
        }
    }">
        <div class="flex items-center justify-between">
            <strong class="text-sm">Logs:</strong>
            <span class="text-xs text-slate-500 dark:text-slate-400">Actualizando cada 1s</span>
        </div>
        <pre id="app-updater-logs-pre" class="mt-2 bg-slate-50 dark:bg-gray-950 text-slate-700 dark:text-gray-300 border border-gray-300 dark:border-gray-700 rounded-md p-4 text-xs leading-5 max-h-72 overflow-auto">@foreach($logs as $l){{ $l }}
@endforeach</pre>
        <p x-text="note" class="text-sm" role="status"></p>
        <button type="button" x-show="terminal" x-cloak x-on:click="window.location.reload()" class="text-sm underline">Recargar página</button>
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

</div>
