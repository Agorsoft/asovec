<?php

namespace App\Livewire;

use App\Jobs\RunAppUpdate;
use App\Services\AppVersion;
use App\Services\UpdateHistory;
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

        $originalName = basename($this->package->getClientOriginalName());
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

        $this->runId = date('YmdHis').'_'.bin2hex(random_bytes(4));
        $this->status = 'running';
        $this->addLog("Archivo recibido: {$originalName}. Iniciando actualización... runId: {$this->runId}");

        try {
            RunAppUpdate::dispatch($fullPath, $this->runId, $this->checksum);
        } catch (\Throwable $e) {
            $this->addLog('Error al despachar el job: '.$e->getMessage());
            $this->status = 'failed';
        }

        // Con QUEUE_CONNECTION=sync el job ya terminó. Leer log final ahora
        // para evitar depender del polling y reducir tiempo en estado 'running'.
        $this->syncStatusFromLog();
    }

    public function startFromUrl(): void
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        if ($this->status === 'running') {
            return;
        }
        $this->validate(['url' => 'required|url:https', 'checksum' => $this->rules['checksum']]);
        $this->runId = date('YmdHis').'_'.bin2hex(random_bytes(4));
        $this->status = 'running';
        $this->addLog("Actualización solicitada desde URL: {$this->url}. runId: {$this->runId}");

        try {
            RunAppUpdate::dispatch($this->url, $this->runId, $this->checksum);
        } catch (\Throwable $e) {
            $this->addLog('Error al despachar el job: '.$e->getMessage());
            $this->status = 'failed';
        }

        $this->syncStatusFromLog();
    }

    public function pollLogs(): void
    {
        if (! $this->runId || in_array($this->status, ['completed', 'failed'])) {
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
        $run = storage_path('app/updates/runs/run_'.$this->runId);
        $logPath = $run.'/log.txt';
        if (! file_exists($logPath)) {
            return;
        }

        $content = @file_get_contents($logPath);
        if ($content === false) {
            return;
        }

        $this->logs = explode("\n", trim($content));
        $lc = strtolower($content);

        if (is_file($run.'/success')) {
            $this->status = 'completed';
        } elseif (is_file($run.'/failed')) {
            $this->status = 'failed';
        } elseif (is_file($run.'/started')) {
            $this->status = 'running';
        } elseif (str_contains($lc, 'actualización aplicada con éxito')) {
            $this->status = 'completed';
        } elseif (
            str_contains($lc, 'error durante la actualización') ||
            str_contains($lc, 'comando falló') ||
            str_contains($lc, 'falló con código')
        ) {
            $this->status = 'failed';
        }
    }

    protected function addLog(string $line): void
    {
        $this->logs[] = '['.now()->toDateTimeString().'] '.$line;
    }
}
