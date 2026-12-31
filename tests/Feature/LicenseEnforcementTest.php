<?php

use App\Enums\UserType;
use App\Filament\Pages\DatabaseBackupsPage;
use App\Filament\Pages\EnvironmentDiagnosticsPage;
use App\Filament\Pages\HelpPage;
use App\Filament\Pages\LicensePage;
use App\Filament\Pages\UpdatePage;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Http\Middleware\ProtectLicenseAuxiliaryRoutes;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use App\Services\Licensing\LicenseAccess;
use App\Services\Licensing\LicenseManager;
use App\Services\Licensing\LicenseResult;
use App\Services\Licensing\LicenseStatus;
use App\Services\Licensing\LicenseStore;
use App\Services\Licensing\LicenseVerifier;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

beforeEach(function () {
    Association::factory()->create();
    $this->licenseDirectory = sys_get_temp_dir().'/asovec-enforcement-'.bin2hex(random_bytes(12));
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    $this->keyId = LicenseVerifier::keyId($public);
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $this->clock = time();
    $keys = [$this->keyId => bin2hex($public)];

    config(['app.url' => 'https://asovec180.test', 'asovec-license.public_keys' => $keys]);
    $this->licenses = new LicenseManager(
        new LicenseVerifier($keys),
        new LicenseStore($this->licenseDirectory),
        config('app.url'),
        fn (): int => $this->clock,
    );
    app()->instance(LicenseManager::class, $this->licenses);
    app()->instance(LicenseAccess::class, new LicenseAccess($this->licenses));

    $this->admin = User::factory()->create(['is_admin' => true]);
});

afterEach(function () {
    File::deleteDirectory($this->licenseDirectory);
});

function enforcementUrl(string $path, string $host = 'asovec180.test'): string
{
    return 'https://'.$host.'/'.ltrim((string) parse_url($path, PHP_URL_PATH), '/');
}

function enforcementToken(string $keyId, string $id, int $now, #[SensitiveParameter] string $secret, bool $permanent = false): string
{
    $payload = LicenseVerifier::encode(json_encode([
        'version' => 1,
        'product' => 'AsoVec',
        'key_id' => $keyId,
        'license_id' => 'AV-ENFORCEMENT-0001',
        'holder' => 'Asociación ficticia',
        'domain' => 'asovec180.test',
        'installation_id' => $id,
        'type' => $permanent ? 'permanent' : 'trial',
        'issued_at' => $now - 60,
        'expires_at' => $permanent ? null : $now + 600,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $signature = sodium_crypto_sign_detached(LicenseVerifier::SIGNATURE_CONTEXT.$payload, $secret);

    return LicenseVerifier::PREFIX.'.'.$payload.'.'.LicenseVerifier::encode($signature);
}

function enforcementSnapshot(string $html, string $path, string $componentClass): string
{
    // Livewire writes its signed snapshot as an HTML attribute. Accept
    // both quote styles and resolve the registered alias to its PHP class.
    preg_match_all('/\bwire:snapshot\s*=\s*(["\'])(.*?)\1/s', $html, $matches);
    $found = [];

    foreach ($matches[2] as $encoded) {
        $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $memo = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo'];
        $name = (string) ($memo['name'] ?? '');
        $originalPath = (string) ($memo['path'] ?? '');
        $found[] = $name.' @ '.$originalPath;

        if ($name !== ''
            && trim($originalPath, '/') === trim($path, '/')
            && Livewire::new($name) instanceof $componentClass) {
            return $snapshot;
        }
    }

    // Only list routing metadata from the synthetic test page, not the
    // serialized state or checksum.
    throw new RuntimeException('No se encontró el snapshot original de '.$componentClass.' en '.$path.'. Componentes encontrados: '.(implode(', ', $found) ?: 'ninguno'));
}

test('sin licencia el administrador conserva activación y recuperación pero no los módulos', function () {
    $this->actingAs($this->admin);

    foreach ([
        route('filament.admin.pages.dashboard'),
        MemberResource::getUrl('index', panel: 'admin'),
    ] as $url) {
        $this->get(enforcementUrl($url))->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));
    }

    foreach ([LicensePage::class, DatabaseBackupsPage::class, EnvironmentDiagnosticsPage::class, UpdatePage::class, HelpPage::class] as $page) {
        $this->get(enforcementUrl($page::getUrl(panel: 'admin')))->assertOk();
    }

    $this->get(enforcementUrl(LicensePage::getUrl(panel: 'admin')))
        ->assertSee('Acceso a la aplicación suspendido')
        ->assertSee('Sin licencia activada');

    $this->post(enforcementUrl(route('asovec.license.activate')), ['license_code' => 'no-valida'])
        ->assertRedirect()->assertSessionHas('asovec_license_feedback.success', false);
});

test('solo el administrador del sistema puede acceder a la recuperación con licencia inválida', function () {
    foreach ([UserType::Administrador, UserType::Vocal] as $type) {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => $type]));

        $this->get(enforcementUrl(route('filament.admin.pages.dashboard')))
            ->assertRedirect(route('asovec.license.blocked', [], false));
        $this->get(enforcementUrl(route('asovec.license.blocked')))
            ->assertOk()->assertSee('Contacta con el administrador')->assertSee('Cerrar sesión');

        foreach ([LicensePage::class, DatabaseBackupsPage::class, EnvironmentDiagnosticsPage::class, UpdatePage::class] as $page) {
            $this->get(enforcementUrl($page::getUrl(panel: 'admin')))->assertForbidden();
        }

        $this->post(enforcementUrl(route('asovec.restore.start')))->assertForbidden();
        $this->post(enforcementUrl(route('asovec.license.activate')))->assertForbidden();
    }

    $this->post(enforcementUrl(route('filament.admin.auth.logout')))->assertRedirect();
    $this->assertGuest();
    $this->get(enforcementUrl(route('filament.admin.auth.login')))->assertOk();
});

test('el administrador de una instalación nueva puede activar antes de configurar la asociación', function () {
    Association::query()->delete();
    $this->actingAs($this->admin);

    $this->get(enforcementUrl(LicensePage::getUrl(panel: 'admin')))->assertOk();
    $setup = enforcementUrl(route('filament.admin.resources.associations.setup'));
    $this->get($setup)->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));

    $this->post(enforcementUrl(route('asovec.license.activate')), ['license_code' => 'no-valida'])
        ->assertRedirect(enforcementUrl(LicensePage::getUrl(panel: 'admin')))
        ->assertSessionHas('asovec_license_feedback.success', false);

    $token = enforcementToken($this->keyId, $this->licenses->installationId(), $this->clock, $this->secret, true);
    $this->post(enforcementUrl(route('asovec.license.activate')), ['license_code' => $token])
        ->assertRedirect($setup)
        ->assertSessionHas('asovec_license_feedback.success', true);

    $this->get($setup)->assertOk();
    expect(Association::query()->exists())->toBeFalse();
});

test('las rutas de documentos y comunicaciones no permiten eludir la licencia', function () {
    $this->actingAs($this->admin);
    $member = Member::factory()->create();

    foreach ([
        route('members.photo.show', $member),
        route('members.photo.download', $member),
        route('members.consent.print', $member),
        route('members.import.download-example'),
        route('members.whatsapp.open'),
        route('labels.print.generate'),
        route('document.template.generate'),
    ] as $url) {
        $this->get(enforcementUrl($url))->assertForbidden();
    }
});

test('las descargas auxiliares de paquetes también requieren licencia', function () {
    $this->actingAs($this->admin);

    // Resolve the HTTP kernel before inspecting the final middleware groups.
    $this->get(enforcementUrl(route('livewire.preview-file', ['filename' => 'prueba-ficticia.png'])))
        ->assertForbidden();

    $router = app('router');

    foreach (['filament.exports.download', 'filament.imports.failed-rows.download', 'livewire.upload-file', 'livewire.preview-file'] as $name) {
        $route = $router->getRoutes()->getByName($name);
        expect($route)->not->toBeNull()
            ->and($router->gatherRouteMiddleware($route))->toContain(ProtectLicenseAuxiliaryRoutes::class);
    }

});

test('una licencia temporal y después una permanente permiten trabajar en el dominio autorizado', function () {
    $this->actingAs($this->admin);
    $id = $this->licenses->installationId();
    $token = enforcementToken($this->keyId, $id, $this->clock, $this->secret);
    expect($this->licenses->activate($token)->valid())->toBeTrue();

    $dashboard = enforcementUrl(route('filament.admin.pages.dashboard'));
    $this->get($dashboard)->assertOk();
    $this->get(enforcementUrl(MemberResource::getUrl('index', panel: 'admin')))->assertOk();
    $this->get(enforcementUrl($dashboard, 'otro.test'))->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));

    $this->clock += 600;
    $this->get($dashboard)->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));
    expect($this->licenses->status()->status)->toBe(LicenseStatus::Expired);

    $permanent = enforcementToken($this->keyId, $id, $this->clock, $this->secret, true);
    $this->post(enforcementUrl(route('asovec.license.activate')), ['license_code' => $permanent])
        ->assertRedirect()->assertSessionHas('asovec_license_feedback.success', true);

    $this->clock += 365 * 86400;
    $this->get($dashboard)->assertOk();
});

test('una firma manipulada o la desaparición del archivo impiden el acceso', function () {
    $this->actingAs($this->admin);
    $id = $this->licenses->installationId();
    $token = enforcementToken($this->keyId, $id, $this->clock, $this->secret, true);
    expect($this->licenses->activate($token)->valid())->toBeTrue();
    $dashboard = enforcementUrl(route('filament.admin.pages.dashboard'));

    file_put_contents($this->licenseDirectory.'/license.txt', 'AV1.alterado.sin-firma');
    $this->get($dashboard)->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));

    unlink($this->licenseDirectory.'/license.txt');
    $this->get($dashboard)->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));
    expect($this->licenses->installationId())->toBe($id);
});

test('una sesión Livewire abierta no permite continuar tras caducar la licencia', function () {
    // Observe actual invocations without replacing the real verifier.
    $access = new class($this->licenses) extends LicenseAccess
    {
        public array $observed = [];

        public function status(string $host): LicenseResult
        {
            $result = parent::status($host);
            $this->observed[] = $result->status;

            return $result;
        }
    };
    app()->instance(LicenseAccess::class, $access);

    $this->actingAs($this->admin);
    $token = enforcementToken($this->keyId, $this->licenses->installationId(), $this->clock, $this->secret);
    expect($this->licenses->activate($token)->valid())->toBeTrue();

    $members = enforcementUrl(MemberResource::getUrl('index', panel: 'admin'));
    $response = $this->get($members)->assertOk();
    $snapshot = enforcementSnapshot($response->getContent(), (string) parse_url($members, PHP_URL_PATH), ListMembers::class);
    $update = enforcementUrl(Livewire::getUpdateUri());
    $payload = ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) [],
        'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
    ]]];

    // Laravel HTTP tests reuse the application instance. Livewire normally
    // discards the route replay cache at the end of a real HTTP request.
    // Reset only its request-local state, not the license or its clock.
    Livewire::flushState();
    $access->observed = [];

    // Verify that this real update runs the licensing middleware.
    $updated = $this->postJson($update, $payload, ['X-Livewire' => 'true'])->assertOk();
    expect($access->observed)->toContain(LicenseStatus::Valid);
    $continuedSnapshot = $updated->json('components.0.snapshot');
    expect($continuedSnapshot)->toBeString()->not->toBeEmpty();
    $payload['components'][0]['snapshot'] = $continuedSnapshot;

    $this->clock += 600;
    expect($this->licenses->status()->status)->toBe(LicenseStatus::Expired);

    Livewire::flushState();
    $access->observed = [];

    $expired = $this->postJson($update, $payload, ['X-Livewire' => 'true']);
    expect($access->observed)->toContain(LicenseStatus::Expired);
    $expired->assertForbidden()
        ->assertJsonPath('message', 'AsoVec requiere una licencia válida. Contacta con el administrador de la aplicación.');

    // Recovery components mounted on an allowlisted route must still work.
    Livewire::flushState();
    $diagnostics = enforcementUrl(EnvironmentDiagnosticsPage::getUrl(panel: 'admin'));
    $response = $this->get($diagnostics)->assertOk();
    $payload['components'][0]['snapshot'] = enforcementSnapshot($response->getContent(), (string) parse_url($diagnostics, PHP_URL_PATH), EnvironmentDiagnosticsPage::class);
    Livewire::flushState();
    $this->postJson($update, $payload, ['X-Livewire' => 'true'])->assertOk();
});

test('el retroceso del reloj suspende una licencia temporal también desde la web', function () {
    $this->actingAs($this->admin);
    $token = enforcementToken($this->keyId, $this->licenses->installationId(), $this->clock, $this->secret);
    expect($this->licenses->activate($token)->valid())->toBeTrue();
    $dashboard = enforcementUrl(route('filament.admin.pages.dashboard'));

    $this->get($dashboard)->assertOk();
    $this->clock += 480;
    $this->get($dashboard)->assertOk();
    $this->clock -= 360;
    $this->get($dashboard)->assertRedirect(route(LicensePage::getRouteName(Filament::getPanel('admin')), [], false));
    expect($this->licenses->status()->status)->toBe(LicenseStatus::ClockRollback);
});
