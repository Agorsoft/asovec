<?php

namespace App\Livewire;

use App\Services\AppVersion;
use App\Services\UpdateHistory;
use App\Services\WebAppUpdate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class AppUpdater extends Component
{
    use WithFileUploads;

    public ?string $url = null;

    /** @var TemporaryUploadedFile|null */
    public $package = null;

    #[Locked]
    public bool $packageReady = false;

    #[Locked]
    public string $status = 'idle';

    #[Locked]
    public array $logs = [];

    #[Locked]
    public ?string $runId = null;

    public ?string $checksum = null;

    // Límite del paquete ZIP (256 MiB).
    protected $rules = [
        'package' => 'file|mimes:zip|max:262144',
        'url' => 'nullable|url:https',
        'checksum' => ['nullable', 'regex:/\A[0-9a-f]{64}\z/i'],
    ];

    public function render()
    {
        try {
            $version = AppVersion::installed();
        } catch (\Throwable) {
            $version = null;
        }

        return view('livewire.app-updater', [
            'installedVersion' => $version,
            'updateHistory' => (new UpdateHistory(storage_path('app/updates/history')))->recent(),
        ]);
    }

    public function mount(): void
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        $this->runId = WebAppUpdate::activeId();
        if ($this->runId) {
            $this->syncStatusFromLog();
        }
    }

    public function hydrate(): void
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
    }

    public function updatedPackage(): void
    {
        $this->packageReady = false;
        $this->resetValidation('package');
        if ($this->package !== null) {
            $this->validateOnly('package');
            $this->packageReady = true;
        }
    }

    public function startFromUpload(): void
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        if ($this->status === 'running') {
            return;
        }
        if ($this->package === null || ! $this->packageReady) {
            $this->addError('package', 'Seleccione un ZIP y espere a que termine la subida.');

            return;
        }

        $this->validate(['package' => 'required|file|mimes:zip|max:262144', 'checksum' => $this->rules['checksum']]);

        $filename = Str::random(24).'.zip';
        $relativePath = $this->package->storeAs('updates/uploads', $filename, 'local');
        $fullPath = $relativePath ? Storage::disk('local')->path($relativePath) : null;
        if (! $fullPath || ! is_file($fullPath)) {
            $this->addLog('Error: no se pudo guardar el ZIP en el disco local privado.');
            $this->status = 'failed';

            return;
        }

        $this->reset('package');
        $this->packageReady = false;
        $this->resetValidation('package');

        $this->runId = null;
        $this->logs = [];
        try {
            $this->runId = app(WebAppUpdate::class)->queue($fullPath, $this->checksum ?: null);
            $this->status = 'running';
            $this->logs = [];
            $this->addLog('Archivo recibido. Solicitud de actualización entregada a PHP CLI.');
        } catch (\Throwable $e) {
            @unlink($fullPath);
            $this->addLog('No se pudo iniciar: '.$e->getMessage());
            $this->status = 'failed';
        }
    }

    public function startFromUrl(): void
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        if ($this->status === 'running') {
            return;
        }
        $this->validate(['url' => 'required|url:https|max:2048', 'checksum' => ['required', 'regex:/\A[0-9a-f]{64}\z/i']]);
        $this->runId = null;
        $this->logs = [];
        try {
            $this->runId = app(WebAppUpdate::class)->queue((string) $this->url, $this->checksum ?: null);
            $this->status = 'running';
            $this->logs = [];
            $this->addLog('Solicitud de actualización entregada a PHP CLI.');
        } catch (\Throwable $e) {
            $this->addLog('No se pudo iniciar: '.$e->getMessage());
            $this->status = 'failed';
        }
    }

    public function pollLogs(): void
    {
        if (! $this->runId || in_array($this->status, ['completed', 'failed', 'recovery_required'])) {
            return;
        }

        $this->syncStatusFromLog();
    }

    protected function syncStatusFromLog(): void
    {
        if (! $this->runId) {
            return;
        }

        if (! preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $this->runId)) {
            return;
        }
        $result = WebAppUpdate::status($this->runId);
        $this->logs = $result['logs'];
        $this->status = $result['status'];
    }

    protected function addLog(string $line): void
    {
        $this->logs[] = '['.now()->toDateTimeString().'] '.$line;
    }
}
