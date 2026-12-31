<?php

namespace App\Services\Licensing;

final readonly class LicenseResult
{
    /**
     * Claims are returned only after signature and payload validation.
     * Their presence does not imply authorization: always check valid().
     */
    public function __construct(
        public LicenseStatus $status,
        public ?array $claims = null,
    ) {}

    public function valid(): bool
    {
        return $this->status === LicenseStatus::Valid;
    }

    public function expiresSoon(int $now): bool
    {
        return $this->valid()
            && ($this->claims['type'] ?? null) === 'trial'
            && 7 * 86400 >= $this->claims['expires_at'] - $now;
    }
}
