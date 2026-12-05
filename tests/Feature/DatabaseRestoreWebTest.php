<?php

use App\Models\User;
use App\Services\DatabaseBackupManifest;
use App\Services\DatabaseRestore;
use App\Services\WebRestoreGate;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->oldStorage = app()->storagePath();
    $this->restoreStorage = sys_get_temp_dir().'/asovec-restore-web-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->restoreStorage);
});

afterEach(function () {
    app()->useStoragePath($this->oldStorage);
    File::deleteDirectory($this->restoreStorage);
});

it('requires an administrator and a correct password before queuing a web restoration', function () {
    $url = route('asovec.restore.start');
    $form = ['name' => 'asovec-20261204-120000-0123456789abcdef.sql', 'confirmation' => 'RESTAURAR test', 'password' => 'incorrect', 'writers_stopped' => '1'];
    $this->post($url, $form)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->post($url, $form)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->from('/admin')->post($url, $form)->assertRedirect('/admin')->assertSessionHasErrors('restore');
    expect(WebRestoreGate::active())->toBeFalse();
    $form['password'] = 'password';
    unset($form['writers_stopped']);
    $this->from('/admin')->post($url, $form)->assertRedirect('/admin')->assertSessionHasErrors('restore');
    expect(WebRestoreGate::active())->toBeFalse();
});

it('blocks normal routes but serves only authorized read-only progress during restoration', function () {
    $id = str_repeat('a', 32);
    $token = str_repeat('b', 64);
    DatabaseBackupManifest::write(WebRestoreGate::directory().'/.web-restore-'.$id.'.json', [
        'id' => $id,
        'token_hash' => hash('sha256', $token),
        'created_at' => time(),
        'updated_at' => time(),
        'phase' => 'importing',
        'name' => 'asovec-20261204-120000-0123456789abcdef.sql',
        'target' => 'private-target',
    ]);
    DatabaseBackupManifest::write(WebRestoreGate::activePath(), ['id' => $id]);
    $this->get('/admin')->assertStatus(503);
    $url = '/asovec/restauracion/estado';
    $this->get($url)->assertOk()->assertSee('Restauración de Asovec');
    $this->getJson($url, ['X-Asovec-Status' => $id.'.'.str_repeat('c', 64)])->assertNotFound();
    $this->getJson($url, ['X-Asovec-Status' => $id.'.'.$token])->assertOk()->assertJsonPath('phase', 'importing')->assertJsonMissingPath('token_hash')->assertJsonMissingPath('target')->assertJsonMissingPath('name');
    $this->post($url)->assertStatus(405);
});

it('allows only explicitly approved version compatibility', function () {
    expect(DatabaseRestore::compatibleVersion('1.5.0', '1.5.1'))->toBeTrue()
        ->and(DatabaseRestore::compatibleVersion('1.5.1', '1.5.1'))->toBeTrue()
        ->and(DatabaseRestore::compatibleVersion('1.4.0', '1.5.1'))->toBeFalse()
        ->and(DatabaseRestore::compatibleVersion('1.5.1', '1.5.0'))->toBeFalse()
        ->and(DatabaseRestore::compatibleVersion(null, null))->toBeFalse();
});
