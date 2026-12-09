<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use Illuminate\Support\Facades\Auth;

final class DatabaseBackupDownloadController
{
    public function __invoke(string $name, DatabaseBackup $backups)
    {
        abort_unless(Auth::user()?->is_admin ?? false, 403);
        // Use an extensionless URL for SQL downloads; keep legacy links compatible.
        if (preg_match('/\Aasovec-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\z/', $name) === 1) {
            $name .= '.sql';
        }
        $manifest = str_ends_with($name, '.sql.json');
        $path = $backups->path($manifest ? substr($name, 0, -5) : $name);
        if ($manifest && $path !== null) {
            $path .= '.json';
            abort_if(is_link($path) || ! is_file($path), 404);
        }
        abort_if($path === null, 404);
        $file = @fopen($path, 'rb');
        abort_unless(is_resource($file), 404);

        return response()->streamDownload(static function () use ($file): void {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, $name, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
