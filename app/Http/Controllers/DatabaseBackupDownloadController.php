<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use Illuminate\Support\Facades\Auth;

final class DatabaseBackupDownloadController
{
    public function __invoke(string $name, DatabaseBackup $backups)
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        $path = $backups->path($name);
        abort_if($path === null, 404);
        $file = @fopen($path, 'rb');
        abort_unless(is_resource($file), 404);
        return response()->streamDownload(static function () use ($file): void {
            try { fpassthru($file); } finally { fclose($file); }
        }, $name, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
