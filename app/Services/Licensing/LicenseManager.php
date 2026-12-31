<?php

namespace App\Services\Licensing;

use Closure;

final class LicenseManager
{
    public function __construct(
        private readonly LicenseVerifier $verifier,
        private readonly LicenseStore $store,
        private readonly string $appUrl,
        private readonly Closure $clock,
    ) {}

    public function domain(): ?string
    {
        return LicenseDomain::fromUrl($this->appUrl);
    }

    public function installationId(): string
    {
        return $this->store->exclusive(fn (): string => $this->store->identity());
    }

    public function status(?string $requestHost = null): LicenseResult
    {
        return $this->process($requestHost, null);
    }

    /**
     * Validate before replacing anything. A rejected token never replaces
     * an existing license, and no unsigned flag can confer validity.
     */
    public function activate(string $token, ?string $requestHost = null): LicenseResult
    {
        return $this->process($requestHost, $token);
    }

    private function process(?string $requestHost, ?string $candidate): LicenseResult
    {
        $domain = $this->domain();

        if ($domain === null) {
            return new LicenseResult(LicenseStatus::ConfigurationError);
        }

        if ($requestHost !== null && LicenseDomain::normalize($requestHost) !== $domain) {
            return new LicenseResult(LicenseStatus::DomainMismatch);
        }

        if (! LicenseVerifier::supported()) {
            return new LicenseResult(LicenseStatus::Unsupported);
        }

        try {
            return $this->store->exclusive(function () use ($domain, $candidate): LicenseResult {
                $id = $this->store->identity();
                $token = $candidate ?? $this->store->token();

                if ($token === null) {
                    return new LicenseResult(LicenseStatus::Missing);
                }

                $now = ($this->clock)();
                $result = $this->verifier->verify($token, $domain, $id, $now);

                // Only authentic, applicable trial licenses use the local
                // anti-rollback marker. Permanent licenses do not depend on it.
                $isTrial = ($result->claims['type'] ?? null) === 'trial'
                    && in_array($result->status, [LicenseStatus::Valid, LicenseStatus::Expired], true);

                if ($isTrial) {
                    $lastSeen = $this->store->lastSeen();

                    // A stored trial has already established the marker.
                    // Do not silently recreate it after deletion, even when
                    // the same trial is presented again for activation.
                    if ($lastSeen === null) {
                        $existing = $candidate === null ? $token : $this->store->token();

                        if ($existing !== null) {
                            $previous = $this->verifier->verify($existing, $domain, $id, $now);

                            if (($previous->claims['type'] ?? null) === 'trial') {
                                return new LicenseResult(LicenseStatus::StorageError);
                            }
                        }
                    }

                    $result = $this->verifier->verify($token, $domain, $id, $now, $lastSeen);

                    if ($result->valid() || ($candidate === null && $result->status === LicenseStatus::Expired)) {
                        $this->store->recordSeen($now);
                    }
                }

                if ($candidate !== null && $result->valid()) {
                    $this->store->saveToken(trim($candidate, " \t\r\n"));
                }

                return $result;
            });
        } catch (LicenseStorageException) {
            return new LicenseResult(LicenseStatus::StorageError);
        }
    }
}
