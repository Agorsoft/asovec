<?php

use App\Models\User;
use App\Services\DatabaseBackup;
use App\Services\FullBackupProtection;
use App\Services\ProtectedFullBackup;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->oldStorage = app()->storagePath();
    $this->zipStorage = sys_get_temp_dir().'/asovec-protected-test-'.bin2hex(random_bytes(8));
    app()->useStoragePath($this->zipStorage);
});
afterEach(function () {
    app()->useStoragePath($this->oldStorage);
    File::deleteDirectory($this->zipStorage);
});
it('lists only private protected envelopes separately and rejects unsafe names', function () {
    $dir = app(DatabaseBackup::class)->directory();
    $name = 'asovec-completa-20261220-120000-0123456789abcdef-0123456789abcdef.asovec';
    $p = $dir.'/'.$name;
    file_put_contents($p, FullBackupProtection::MAGIC.str_repeat('x', 64));
    chmod($p, 0600);
    $other = $dir.'/'.str_replace('120000', '120001', $name);
    symlink($p, $other);
    $bad = $dir.'/'.str_replace('120000', '120002', $name);
    file_put_contents($bad, 'not an envelope');
    chmod($bad, 0600);
    $wide = $dir.'/'.str_replace('120000', '120003', $name);
    file_put_contents($wide, FullBackupProtection::MAGIC.str_repeat('x', 64));
    chmod($wide, 0644);
    $service = app(ProtectedFullBackup::class);
    expect(array_column($service->listing(), 'name'))->toBe([$name]);
    expect($service->path('../'.$name))->toBeNull();
    expect($service->delete('../'.$name))->toBeFalse();
    expect($service->delete($name))->toBeTrue();
    expect(is_link($other))->toBeTrue();
    expect(is_file($wide))->toBeTrue();
});
it('restricts protection and protected downloads and requires fresh admin password', function () {
    $name = 'asovec-completa-20261220-120000-0123456789abcdef-0123456789abcdef.asovec';
    $p = app(DatabaseBackup::class)->directory().'/'.$name;
    file_put_contents($p, FullBackupProtection::MAGIC.str_repeat('x', 64));
    chmod($p, 0600);
    $download = route('asovec.protected-backups.download', ['name' => $name]);
    $protect = route('asovec.protected-backups.protect');
    $create = route('asovec.full-backups.create');
    $this->get($download)->assertRedirect();
    $this->post($protect)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->get($download)->assertForbidden();
    $this->post($protect)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->get($download)->assertOk()->assertDownload($name);
    $this->get(route('asovec.protected-backups.download', ['name' => 'invalid.asovec']))->assertNotFound();
    $this->post($protect, ['password' => 'wrong-unique-password', 'recovery_acknowledged' => '1'])->assertRedirect()->assertSessionHasErrors('full_backup');
    $this->post($create, ['protected' => '1', 'password' => 'wrong-unique-password', 'writers_stopped' => '1', 'recovery_acknowledged' => '1'])->assertRedirect()->assertSessionHasErrors('full_backup');
    expect(session()->getOldInput('password'))->toBeNull();
    expect(count(app(ProtectedFullBackup::class)->listing()))->toBe(1);
});
