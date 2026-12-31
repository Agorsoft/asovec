<x-filament-panels::page>
    @include('filament.components.file-picker-styles')
    @if ($feedback = session('asovec_license_feedback'))
        <x-filament::section>
            <div role="status" style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
                <x-filament::badge :color="$feedback['success'] ? 'success' : 'danger'">
                    {{ $feedback['success'] ? 'Activación correcta' : 'No se ha activado' }}
                </x-filament::badge>
                <span>{{ $feedback['message'] }}</span>
            </div>
        </x-filament::section>
    @endif

    @unless ($licenseResult->valid())
        <x-filament::section>
            <x-slot name="heading">Acceso a la aplicación suspendido</x-slot>
            <p>Activa una licencia válida para utilizar los módulos de gestión. Los datos se conservan y las herramientas de recuperación siguen disponibles.</p>
            <div style="display:flex;flex-wrap:wrap;gap:.75rem;margin-top:1rem">
                <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\DatabaseBackupsPage::getUrl(panel: 'admin')">Copias de seguridad</x-filament::button>
                <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\EnvironmentDiagnosticsPage::getUrl(panel: 'admin')">Diagnóstico del entorno</x-filament::button>
                <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\UpdatePage::getUrl(panel: 'admin')">Actualizar</x-filament::button>
            </div>
        </x-filament::section>
    @endunless

    <x-filament::section>
        <x-slot name="heading">Estado de la licencia</x-slot>
        <x-filament::badge :color="$licenseResult->valid() ? 'success' : ($licenseResult->status === \App\Services\Licensing\LicenseStatus::Missing ? 'warning' : 'danger')">
            {{ $licenseResult->status->label() }}
        </x-filament::badge>

        @if ($claims = $licenseResult->claims)
            <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem;margin-top:1rem;overflow-wrap:anywhere">
                <div><dt><strong>Titular</strong></dt><dd>{{ $claims['holder'] }}</dd></div>
                <div><dt><strong>Número de licencia</strong></dt><dd>{{ $claims['license_id'] }}</dd></div>
                <div><dt><strong>Tipo</strong></dt><dd>{{ $claims['type'] === 'trial' ? 'Temporal' : 'Permanente' }}</dd></div>
                <div><dt><strong>Dominio autorizado</strong></dt><dd>{{ $claims['domain'] }}</dd></div>
                <div><dt><strong>Fecha de emisión</strong></dt><dd>{{ gmdate('d/m/Y H:i', $claims['issued_at']) }} UTC</dd></div>
                <div><dt><strong>Vencimiento</strong></dt><dd>{{ $claims['expires_at'] === null ? 'Sin caducidad' : gmdate('d/m/Y H:i', $claims['expires_at']).' UTC' }}</dd></div>
            </dl>
        @endif

        @if ($expiresSoon)
            <p role="status" style="margin-top:1rem">La licencia temporal vence en los próximos siete días. Solicita una renovación o una licencia permanente.</p>
        @endif
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Datos para solicitar una licencia</x-slot>
        <p>Facilita estos dos datos al emisor. La licencia se emitirá exclusivamente para este dominio y esta instalación.</p>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem;margin-top:1rem">
            <div>
                <dt><strong>Dominio de la instalación</strong></dt>
                <dd style="overflow-wrap:anywhere;user-select:all">{{ $licenseDomain ?? 'No disponible' }}</dd>
            </div>
            <div>
                <dt><strong>Identificador de instalación</strong></dt>
                <dd style="overflow-wrap:anywhere;user-select:all;font-family:monospace">{{ $installationId ?? 'No disponible' }}</dd>
            </div>
        </dl>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ $licenseResult->valid() ? 'Renovar o sustituir licencia' : 'Activar licencia' }}</x-slot>
        @unless ($issuerConfigured)
            <p style="margin-bottom:1rem">Aún no se ha configurado una clave pública de emisión. La activación estará disponible cuando se configure el emisor.</p>
        @endunless

        <form method="POST" action="{{ route('asovec.license.activate') }}" enctype="multipart/form-data" autocomplete="off">
            @csrf
            <fieldset @disabled(!$issuerConfigured || $installationId === null) style="display:grid;gap:1rem">
                <p>Pega el código de licencia recibido o selecciona su archivo. No es necesario disponer de conexión a Internet.</p>
                <div>
                    <label for="license-code"><strong>Código de licencia</strong></label>
                    <x-filament::input.wrapper>
                        <textarea id="license-code" name="license_code" rows="4" maxlength="4096" class="fi-input" style="width:100%;font-family:monospace;overflow-wrap:anywhere" spellcheck="false" autocomplete="off" placeholder="AV1.…"></textarea>
                    </x-filament::input.wrapper>
                </div>
                <div class="asovec-external-picker" style="min-width:0">
                    <label for="license-file" style="display:block;margin-bottom:0.4rem"><strong>O seleccionar archivo de licencia</strong></label>
                    <input type="file" id="license-file" name="license_file" accept=".avlic,.txt,text/plain">
                </div>
                <div>
                    <x-filament::button type="submit" :disabled="!$issuerConfigured || $installationId === null">Activar licencia</x-filament::button>
                </div>
            </fieldset>
        </form>
    </x-filament::section>
</x-filament-panels::page>
