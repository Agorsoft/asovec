<?php

use App\Enums\UserType;
use App\Filament\Pages\LicensePage;
use App\Models\Association;
use App\Models\User;
use App\Services\Licensing\LicenseAccess;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseStatus;
use App\Services\Licensing\LicenseStore;
use App\Services\Licensing\LicenseVerifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    Association::factory()->create();

    $this->licenseDirectory = sys_get_temp_dir().'/asovec-license-web-'.bin2hex(random_bytes(12));
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    $this->licenseKeyId = LicenseVerifier::keyId($public);
    $this->licenseSecret = sodium_crypto_sign_secretkey($pair);
    $keys = [$this->licenseKeyId => bin2hex($public)];

    config(['app.url' => 'https://asovec180.test', 'asovec-license.public_keys' => $keys]);

    $this->licenseNow = time();
    $this->licenses = new LicenseManager(
        new LicenseVerifier($keys),
        new LicenseStore($this->licenseDirectory),
        config('app.url'),
        fn (): int => $this->licenseNow,
    );
    app()->instance(LicenseManager::class, $this->licenses);
    app()->instance(LicenseAccess::class, new LicenseAccess($this->licenses));

    $this->activationUrl = 'https://asovec180.test'.route('asovec.license.activate', [], false);
    $this->licensePageUrl = 'https://asovec180.test'.parse_url(LicensePage::getUrl(panel: 'admin'), PHP_URL_PATH);
});

afterEach(function () {
    File::deleteDirectory($this->licenseDirectory);
});

function webLicenseToken(array $claims, #[SensitiveParameter] string $secret): string
{
    $payload = LicenseVerifier::encode(json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $signature = sodium_crypto_sign_detached(LicenseVerifier::SIGNATURE_CONTEXT.$payload, $secret);

    return LicenseVerifier::PREFIX.'.'.$payload.'.'.LicenseVerifier::encode($signature);
}

function webLicenseClaims(string $keyId, string $installationId, int $now, array $overrides = []): array
{
    return [
        'version' => 1,
        'product' => 'AsoVec',
        'key_id' => $keyId,
        'license_id' => 'AV-WEB-0001',
        'holder' => 'Asociación de pruebas',
        'domain' => 'asovec180.test',
        'installation_id' => $installationId,
        'type' => 'trial',
        'issued_at' => $now - 60,
        'expires_at' => $now + 5 * 86400,
        ...$overrides,
    ];
}

test('la página autorizada muestra el estado y los datos de solicitud sin revelar el código', function () {
    $id = $this->licenses->installationId();
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get($this->licensePageUrl)
        ->assertOk()
        ->assertSee('Sin licencia activada')
        ->assertSee('Datos para solicitar una licencia')
        ->assertSee('class="asovec-external-picker"', false)
        ->assertSee('::file-selector-button', false)
        ->assertSee('name="license_file"', false)
        ->assertSee('accept=".avlic,.txt,text/plain"', false)
        ->assertSee('asovec180.test')
        ->assertSee($id);

    $token = webLicenseToken(webLicenseClaims($this->licenseKeyId, $id, $this->licenseNow), $this->licenseSecret);

    $this->post($this->activationUrl, ['license_code' => $token])
        ->assertRedirect($this->licensePageUrl)
        ->assertSessionHas('asovec_license_feedback.success', true)
        ->assertSessionMissing('_old_input.license_code');

    expect($this->licenses->status()->valid())->toBeTrue();

    $this->get($this->licensePageUrl)
        ->assertOk()
        ->assertSee('Licencia válida')
        ->assertSee('AV-WEB-0001')
        ->assertSee('Asociación de pruebas')
        ->assertSee('Temporal')
        ->assertSee('vence en los próximos siete días')
        ->assertDontSee($token);
});

test('la activación mediante archivo permite sustituir una licencia temporal por una permanente', function () {
    $id = $this->licenses->installationId();
    $claims = webLicenseClaims($this->licenseKeyId, $id, $this->licenseNow);
    expect($this->licenses->activate(webLicenseToken($claims, $this->licenseSecret))->valid())->toBeTrue();

    $permanent = webLicenseToken([
        ...$claims,
        'license_id' => 'AV-WEB-0002',
        'type' => 'permanent',
        'expires_at' => null,
    ], $this->licenseSecret);

    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->post($this->activationUrl, ['license_file' => UploadedFile::fake()->createWithContent('licencia.avlic', $permanent.PHP_EOL)])
        ->assertRedirect($this->licensePageUrl)
        ->assertSessionHas('asovec_license_feedback.success', true);

    expect($this->licenses->status()->claims['type'])->toBe('permanent');

    $this->get($this->licensePageUrl)
        ->assertOk()
        ->assertSee('AV-WEB-0002')
        ->assertSee('Permanente')
        ->assertSee('Sin caducidad')
        ->assertDontSee('vence en los próximos siete días')
        ->assertDontSee($permanent);
});

test('los visitantes y usuarios sin administración del sistema no pueden acceder ni activar', function () {
    $this->get($this->licensePageUrl)->assertRedirect();
    $this->post($this->activationUrl, ['license_code' => 'no-valida'])->assertRedirect();

    foreach ([UserType::Vocal, UserType::Administrador] as $type) {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => $type]));
        $this->get($this->licensePageUrl)->assertForbidden();
        $this->post($this->activationUrl, ['license_code' => 'no-valida'])->assertForbidden();
    }

    expect(is_dir($this->licenseDirectory))->toBeFalse();
});

test('una solicitud inválida no sustituye una licencia válida ni conserva el código en sesión', function () {
    $id = $this->licenses->installationId();
    $claims = webLicenseClaims($this->licenseKeyId, $id, $this->licenseNow);
    $original = webLicenseToken($claims, $this->licenseSecret);
    expect($this->licenses->activate($original)->valid())->toBeTrue();

    $this->actingAs(User::factory()->create(['is_admin' => true]));

    foreach ([
        [],
        ['license_code' => ['a']],
        ['license_code' => str_repeat('a', LicenseVerifier::MAX_TOKEN_BYTES + 1)],
        ['license_code' => 'codigo-alterado'],
        ['license_code' => $original, 'license_file' => UploadedFile::fake()->createWithContent('licencia.avlic', $original)],
        ['license_file' => UploadedFile::fake()->createWithContent('demasiado-grande.avlic', str_repeat('a', LicenseVerifier::MAX_TOKEN_BYTES + 1))],
        ['license_code' => webLicenseToken([...$claims, 'domain' => 'otro.test'], $this->licenseSecret)],
        ['license_code' => webLicenseToken([...$claims, 'installation_id' => str_repeat('f', 32)], $this->licenseSecret)],
        ['license_code' => webLicenseToken([...$claims, 'issued_at' => $this->licenseNow - 86400, 'expires_at' => $this->licenseNow], $this->licenseSecret)],
    ] as $input) {
        $this->post($this->activationUrl, $input)
            ->assertRedirect()
            ->assertSessionHas('asovec_license_feedback.success', false)
            ->assertSessionMissing('_old_input.license_code');

        expect($this->licenses->status()->valid())->toBeTrue()
            ->and(file_get_contents($this->licenseDirectory.'/license.txt'))->toBe($original);
    }
});

test('el dominio HTTP debe coincidir y no puede reemplazarse con un campo del formulario', function () {
    $id = $this->licenses->installationId();
    $token = webLicenseToken(webLicenseClaims($this->licenseKeyId, $id, $this->licenseNow), $this->licenseSecret);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->post('https://otro.test'.route('asovec.license.activate', [], false), [
        'license_code' => $token,
        'domain' => 'asovec180.test',
    ])->assertRedirect()->assertSessionHas('asovec_license_feedback.success', false);

    expect($this->licenses->status()->status)->toBe(LicenseStatus::Missing);
});

test('la página explica la falta de emisor configurado y no activa claves desconocidas', function () {
    config(['asovec-license.public_keys' => []]);
    $manager = new LicenseManager(new LicenseVerifier([]), new LicenseStore($this->licenseDirectory), config('app.url'), fn (): int => $this->licenseNow);
    app()->instance(LicenseManager::class, $manager);
    app()->instance(LicenseAccess::class, new LicenseAccess($manager));

    $id = $manager->installationId();
    $token = webLicenseToken(webLicenseClaims($this->licenseKeyId, $id, $this->licenseNow), $this->licenseSecret);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get($this->licensePageUrl)->assertOk()->assertSee('Aún no se ha configurado una clave pública');

    $this->post($this->activationUrl, ['license_code' => $token])
        ->assertRedirect()
        ->assertSessionHas('asovec_license_feedback.success', false);

    expect($manager->status()->status)->toBe(LicenseStatus::Missing);
});
