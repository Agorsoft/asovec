<?php

namespace App\Filament\Pages;

use App\Services\Licensing\LicenseDomain;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseStatus;
use App\Services\Licensing\LicenseStorageException;
use App\Services\Licensing\LicenseVerifier;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class LicensePage extends Page
{
    protected static ?string $navigationLabel = 'Licencia';

    protected static ?string $title = 'Licencia de AsoVec';

    protected static string|UnitEnum|null $navigationGroup = 'Administración del sistema';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.license';

    public static function canAccess(): bool
    {
        return Auth::user()?->is_admin ?? false;
    }

    public function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);

        $licenses = app(LicenseManager::class);
        $domain = $licenses->domain();
        $host = request()->getHost();
        $result = $licenses->status($host);
        $installationId = null;

        if ($domain !== null
            && LicenseDomain::normalize($host) === $domain
            && LicenseVerifier::supported()
            && $result->status !== LicenseStatus::StorageError) {
            try {
                $installationId = $licenses->installationId();
            } catch (LicenseStorageException) {
                // Leave the request identifier unavailable if storage fails.
            }
        }

        return [
            'licenseResult' => $result,
            'licenseDomain' => $domain,
            'installationId' => $installationId,
            'expiresSoon' => $result->expiresSoon(time()),
            'issuerConfigured' => config('asovec-license.public_keys', []) !== [],
        ];
    }
}
