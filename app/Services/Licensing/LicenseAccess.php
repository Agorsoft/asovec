<?php

namespace App\Services\Licensing;

/**
 * The web access decision always uses the signed, locally stored license.
 */
class LicenseAccess
{
    public function __construct(private readonly LicenseManager $licenses) {}

    public function status(string $host): LicenseResult
    {
        return $this->licenses->status($host);
    }
}
