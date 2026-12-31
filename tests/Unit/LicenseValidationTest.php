<?php

use App\Services\Licensing\LicenseDomain;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseStatus;
use App\Services\Licensing\LicenseStorageException;
use App\Services\Licensing\LicenseStore;
use App\Services\Licensing\LicenseVerifier;

const ASOVEC_LICENSE_TEST_NOW = 1800000000;
const ASOVEC_LICENSE_TEST_DOMAIN = 'asovec180.test';
const ASOVEC_LICENSE_TEST_ID = '1234567890abcdef1234567890abcdef';

function licenseTestKeys(): array
{
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    $id = LicenseVerifier::keyId($public);

    return [
        'id' => $id,
        'public' => [$id => bin2hex($public)],
        'secret' => sodium_crypto_sign_secretkey($pair),
    ];
}

function licenseTestClaims(string $keyId, array $overrides = []): array
{
    return [
        'version' => 1,
        'product' => 'AsoVec',
        'key_id' => $keyId,
        'license_id' => 'AV-2027-0001',
        'holder' => 'Asociación de pruebas',
        'domain' => ASOVEC_LICENSE_TEST_DOMAIN,
        'installation_id' => ASOVEC_LICENSE_TEST_ID,
        'type' => 'trial',
        'issued_at' => ASOVEC_LICENSE_TEST_NOW,
        'expires_at' => ASOVEC_LICENSE_TEST_NOW + 15 * 86400,
        ...$overrides,
    ];
}

function signLicenseTestPayload(array $claims, #[SensitiveParameter] string $secret): string
{
    $payload = LicenseVerifier::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $signature = sodium_crypto_sign_detached(LicenseVerifier::SIGNATURE_CONTEXT.$payload, $secret);

    return LicenseVerifier::PREFIX.'.'.$payload.'.'.LicenseVerifier::encode($signature);
}

function checkLicenseTestToken(LicenseVerifier $verifier, string $token, array $overrides = []): LicenseStatus
{
    return $verifier->verify(
        $token,
        $overrides['domain'] ?? ASOVEC_LICENSE_TEST_DOMAIN,
        $overrides['id'] ?? ASOVEC_LICENSE_TEST_ID,
        $overrides['now'] ?? ASOVEC_LICENSE_TEST_NOW,
        $overrides['last_seen'] ?? null,
    )->status;
}

test('la extensión Sodium soporta la validación Ed25519', function () {
    expect(LicenseVerifier::supported())->toBeTrue();
});

test('la licencia admite dominios exactos y normaliza mayúsculas y punto DNS final', function () {
    expect(LicenseDomain::fromUrl('https://ASOVEC180.TEST.:8443/subdir'))->toBe(ASOVEC_LICENSE_TEST_DOMAIN)
        ->and(LicenseDomain::fromUrl('http://asovec180.test'))->toBe(ASOVEC_LICENSE_TEST_DOMAIN)
        ->and(LicenseDomain::normalize('miasovec.avbmi.com'))->toBe('miasovec.avbmi.com')
        ->and(LicenseDomain::normalize('xn--espaa-rta.test'))->toBe('xn--espaa-rta.test');
});

test('los dominios ambiguos o URLs no válidas se rechazan', function (string $url) {
    expect(LicenseDomain::fromUrl($url))->toBeNull();
})->with([
    'http://localhost',
    'http://127.0.0.1',
    'http://[::1]',
    'https://*.test',
    'ftp://asovec180.test',
    'https://user@asovec180.test',
    'https://asovec180.test?x=1',
    'https://asovec180.test#fragmento',
    'https://asovec180..test',
    'https://-asovec.test',
    'https://asovec180.test..',
    'asovec180.test',
]);

test('una licencia firmada permite el acceso exactamente hasta su vencimiento', function () {
    $keys = licenseTestKeys();
    $verifier = new LicenseVerifier($keys['public']);
    $claims = licenseTestClaims($keys['id']);
    $token = signLicenseTestPayload($claims, $keys['secret']);

    expect(checkLicenseTestToken($verifier, $token))->toBe(LicenseStatus::Valid)
        ->and(checkLicenseTestToken($verifier, $token, ['now' => $claims['expires_at'] - 1]))->toBe(LicenseStatus::Valid)
        ->and(checkLicenseTestToken($verifier, $token, ['now' => $claims['expires_at']]))->toBe(LicenseStatus::Expired)
        ->and(checkLicenseTestToken($verifier, $token, ['now' => ASOVEC_LICENSE_TEST_NOW - 301]))->toBe(LicenseStatus::NotYetValid)
        ->and($verifier->verify($token, ASOVEC_LICENSE_TEST_DOMAIN, ASOVEC_LICENSE_TEST_ID, ASOVEC_LICENSE_TEST_NOW)->expiresSoon(ASOVEC_LICENSE_TEST_NOW))->toBeFalse();

    $near = $verifier->verify($token, ASOVEC_LICENSE_TEST_DOMAIN, ASOVEC_LICENSE_TEST_ID, $claims['expires_at'] - 7 * 86400);
    expect($near->expiresSoon($claims['expires_at'] - 7 * 86400))->toBeTrue();
});

test('una licencia permanente no tiene fecha de vencimiento ni depende del marcador del reloj temporal', function () {
    $keys = licenseTestKeys();
    $verifier = new LicenseVerifier($keys['public']);
    $token = signLicenseTestPayload(licenseTestClaims($keys['id'], [
        'type' => 'permanent',
        'expires_at' => null,
    ]), $keys['secret']);

    expect(checkLicenseTestToken($verifier, $token, [
        'now' => ASOVEC_LICENSE_TEST_NOW + 3650 * 86400,
        'last_seen' => ASOVEC_LICENSE_TEST_NOW + 3660 * 86400,
    ]))->toBe(LicenseStatus::Valid);
});

test('la firma protege cualquier cambio de titular dominio instalación tipo o vencimiento', function (array $change) {
    $keys = licenseTestKeys();
    $verifier = new LicenseVerifier($keys['public']);
    $claims = licenseTestClaims($keys['id']);
    $parts = explode('.', signLicenseTestPayload($claims, $keys['secret']));
    $parts[1] = LicenseVerifier::encode(json_encode([...$claims, ...$change], JSON_THROW_ON_ERROR));

    $result = $verifier->verify(implode('.', $parts), ASOVEC_LICENSE_TEST_DOMAIN, ASOVEC_LICENSE_TEST_ID, ASOVEC_LICENSE_TEST_NOW);
    expect($result->status)->toBe(LicenseStatus::Invalid)
        ->and($result->claims)->toBeNull();
})->with([
    'titular' => [['holder' => 'Otro titular']],
    'dominio' => [['domain' => 'otro.test']],
    'instalación' => [['installation_id' => str_repeat('f', 32)]],
    'permanente' => [['type' => 'permanent', 'expires_at' => null]],
    'caducidad' => [['expires_at' => ASOVEC_LICENSE_TEST_NOW + 365 * 86400]],
]);

test('rechaza una firma de otra clave incluso si se indica el identificador de un emisor autorizado', function () {
    $keys = licenseTestKeys();
    $other = licenseTestKeys();
    $token = signLicenseTestPayload(licenseTestClaims($keys['id']), $other['secret']);

    expect(checkLicenseTestToken(new LicenseVerifier($keys['public']), $token))->toBe(LicenseStatus::Invalid)
        ->and(checkLicenseTestToken(new LicenseVerifier([]), $token))->toBe(LicenseStatus::Untrusted)
        ->and(checkLicenseTestToken(new LicenseVerifier([$keys['id'] => 'incorrecta']), $token))->toBe(LicenseStatus::ConfigurationError)
        ->and(checkLicenseTestToken(new LicenseVerifier([$keys['id'] => array_values($other['public'])[0]]), $token))->toBe(LicenseStatus::ConfigurationError);
});

test('una licencia auténtica no puede utilizarse en otro dominio o instalación', function () {
    $keys = licenseTestKeys();
    $verifier = new LicenseVerifier($keys['public']);
    $token = signLicenseTestPayload(licenseTestClaims($keys['id']), $keys['secret']);

    expect(checkLicenseTestToken($verifier, $token, ['domain' => 'otro.test']))->toBe(LicenseStatus::DomainMismatch)
        ->and(checkLicenseTestToken($verifier, $token, ['id' => str_repeat('f', 32)]))->toBe(LicenseStatus::InstallationMismatch)
        ->and(checkLicenseTestToken($verifier, $token, ['domain' => 'localhost']))->toBe(LicenseStatus::ConfigurationError);
});

test('se rechaza un contenido firmado pero fuera del contrato de licencia', function (array $change) {
    $keys = licenseTestKeys();
    $token = signLicenseTestPayload(licenseTestClaims($keys['id'], $change), $keys['secret']);

    expect(checkLicenseTestToken(new LicenseVerifier($keys['public']), $token))->toBe(LicenseStatus::Invalid);
})->with([
    'versión' => [['version' => 2]],
    'producto' => [['product' => 'Otro']],
    'campo adicional' => [['debug' => true]],
    'titular vacío' => [['holder' => '']],
    'titular de control' => [['holder' => "Nombre\nApellido"]],
    'host no canónico' => [['domain' => 'ASOVEC180.TEST']],
    'identificador' => [['installation_id' => 'inventado']],
    'temporal sin vencimiento' => [['expires_at' => null]],
    'fecha igual' => [['expires_at' => ASOVEC_LICENSE_TEST_NOW]],
    'fecha de texto' => [['issued_at' => (string) ASOVEC_LICENSE_TEST_NOW]],
    'permanente con vencimiento' => [['type' => 'permanent']],
    'tipo inválido' => [['type' => 'otra']],
]);

test('rechaza formatos de token malformados y tamaños excesivos', function (string $token) {
    $keys = licenseTestKeys();

    expect(checkLicenseTestToken(new LicenseVerifier($keys['public']), $token))->toBe(LicenseStatus::Invalid);
})->with([
    '',
    'AV1',
    'AV1.!@.abc',
    'AV1.YQ==.YQ',
    'AV1.YQ.YQ',
    'AV1.YQ.YQ.extra',
    str_repeat('a', 4097),
]);

test('detecta el retroceso del reloj temporal con margen de cinco minutos', function () {
    $keys = licenseTestKeys();
    $verifier = new LicenseVerifier($keys['public']);
    $token = signLicenseTestPayload(licenseTestClaims($keys['id']), $keys['secret']);

    expect(checkLicenseTestToken($verifier, $token, ['last_seen' => ASOVEC_LICENSE_TEST_NOW + 300]))->toBe(LicenseStatus::Valid)
        ->and(checkLicenseTestToken($verifier, $token, ['last_seen' => ASOVEC_LICENSE_TEST_NOW + 301]))->toBe(LicenseStatus::ClockRollback);
});

function withLicenseTestStore(callable $test): void
{
    $dir = sys_get_temp_dir().'/asovec-license-test-'.bin2hex(random_bytes(12));

    try {
        $test(new LicenseStore($dir), $dir);
    } finally {
        if (is_dir($dir)) {
            foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
                unlink($entry->getPathname());
            }

            rmdir($dir);
        }
    }
}

test('la activación privada es persistente y una licencia rechazada no sustituye la anterior', function () {
    withLicenseTestStore(function (LicenseStore $store, string $dir) {
        $keys = licenseTestKeys();
        $manager = new LicenseManager(new LicenseVerifier($keys['public']), $store, 'https://asovec180.test', fn (): int => ASOVEC_LICENSE_TEST_NOW);
        $id = $manager->installationId();
        $claims = licenseTestClaims($keys['id'], ['installation_id' => $id]);
        $token = signLicenseTestPayload($claims, $keys['secret']);

        expect($id)->toMatch('/\A[0-9a-f]{32}\z/')
            ->and($manager->installationId())->toBe($id)
            ->and($manager->status()->status)->toBe(LicenseStatus::Missing)
            ->and($manager->activate($token)->valid())->toBeTrue()
            ->and($manager->activate('AV1.invalido.invalido')->valid())->toBeFalse()
            ->and(file_get_contents($dir.'/license.txt'))->toBe($token);

        $reopened = new LicenseManager(new LicenseVerifier($keys['public']), new LicenseStore($dir), 'http://asovec180.test:8080', fn (): int => ASOVEC_LICENSE_TEST_NOW);
        expect($reopened->installationId())->toBe($id)
            ->and($reopened->status()->valid())->toBeTrue()
            ->and($reopened->status('otro.test')->status)->toBe(LicenseStatus::DomainMismatch)
            ->and(fileperms($dir) & 0777)->toBe(0700)
            ->and(fileperms($dir.'/license.txt') & 0777)->toBe(0600)
            ->and(fileperms($dir.'/installation.id') & 0777)->toBe(0600);

        $permanent = signLicenseTestPayload([...$claims, 'type' => 'permanent', 'expires_at' => null], $keys['secret']);
        expect($reopened->activate($permanent)->valid())->toBeTrue()
            ->and($reopened->status()->claims['type'])->toBe('permanent');
    });
});

test('la persistencia del reloj detecta una vuelta atrás incluso después de observar el vencimiento', function () {
    withLicenseTestStore(function (LicenseStore $store) {
        $keys = licenseTestKeys();
        $now = ASOVEC_LICENSE_TEST_NOW;
        $clock = function () use (&$now): int {
            return $now;
        };
        $manager = new LicenseManager(new LicenseVerifier($keys['public']), $store, 'https://asovec180.test', $clock);
        $claims = licenseTestClaims($keys['id'], ['installation_id' => $manager->installationId()]);
        $token = signLicenseTestPayload($claims, $keys['secret']);
        expect($manager->activate($token)->valid())->toBeTrue();

        $now = $claims['expires_at'];
        expect($manager->status()->status)->toBe(LicenseStatus::Expired);

        $now -= 600;
        expect($manager->status()->status)->toBe(LicenseStatus::ClockRollback);
    });
});

test('no se regenera la identidad si se pierde o se daña tras activar una licencia', function () {
    withLicenseTestStore(function (LicenseStore $store, string $dir) {
        $keys = licenseTestKeys();
        $manager = new LicenseManager(new LicenseVerifier($keys['public']), $store, 'https://asovec180.test', fn (): int => ASOVEC_LICENSE_TEST_NOW);
        $claims = licenseTestClaims($keys['id'], ['installation_id' => $manager->installationId()]);
        $token = signLicenseTestPayload($claims, $keys['secret']);
        expect($manager->activate($token)->valid())->toBeTrue();

        file_put_contents($dir.'/installation.id', 'dañado');
        expect($manager->status()->status)->toBe(LicenseStatus::StorageError);
        unlink($dir.'/installation.id');
        expect(fn () => $manager->installationId())->toThrow(LicenseStorageException::class)
            ->and(file_exists($dir.'/installation.id'))->toBeFalse()
            ->and(file_get_contents($dir.'/license.txt'))->toBe($token);
    });
});

test('rechaza archivos de licencia enlazados sin leer o sobrescribir su destino', function () {
    withLicenseTestStore(function (LicenseStore $store, string $dir) {
        $keys = licenseTestKeys();
        $manager = new LicenseManager(new LicenseVerifier($keys['public']), $store, 'https://asovec180.test', fn (): int => ASOVEC_LICENSE_TEST_NOW);
        $claims = licenseTestClaims($keys['id'], ['installation_id' => $manager->installationId()]);
        file_put_contents($dir.'/otro-archivo', 'intacto');
        symlink($dir.'/otro-archivo', $dir.'/license.txt');

        expect($manager->status()->status)->toBe(LicenseStatus::StorageError)
            ->and($manager->activate(signLicenseTestPayload($claims, $keys['secret']))->status)->toBe(LicenseStatus::StorageError)
            ->and(file_get_contents($dir.'/otro-archivo'))->toBe('intacto');
    });
});

test('la pérdida del marcador no restablece una licencia temporal pero admite una permanente válida', function () {
    withLicenseTestStore(function (LicenseStore $store, string $dir) {
        $keys = licenseTestKeys();
        $manager = new LicenseManager(new LicenseVerifier($keys['public']), $store, 'https://asovec180.test', fn (): int => ASOVEC_LICENSE_TEST_NOW);
        $claims = licenseTestClaims($keys['id'], ['installation_id' => $manager->installationId()]);
        $token = signLicenseTestPayload($claims, $keys['secret']);
        expect($manager->activate($token)->valid())->toBeTrue();

        unlink($dir.'/last-seen');
        expect($manager->status()->status)->toBe(LicenseStatus::StorageError)
            ->and($manager->activate($token)->status)->toBe(LicenseStatus::StorageError)
            ->and(file_exists($dir.'/last-seen'))->toBeFalse();

        $permanent = signLicenseTestPayload([...$claims, 'type' => 'permanent', 'expires_at' => null], $keys['secret']);
        expect($manager->activate($permanent)->valid())->toBeTrue()
            ->and($manager->status()->valid())->toBeTrue();
    });
});
