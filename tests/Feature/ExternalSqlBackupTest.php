<?php

use App\Models\User;
use App\Services\ExternalSqlBackup;
use App\Services\WebRestoreGate;

it('always resets imported authentication secrets while preserving password hashes', function () {
    $row = ['id' => '1', 'password' => 'original-hash', 'is_admin' => '1', 'remember_token' => 'old', 'two_factor_secret' => 'invalid-ciphertext', 'two_factor_recovery_codes' => 'old', 'two_factor_confirmed_at' => '2026-01-01'];
    expect(ExternalSqlBackup::resetImportedAuthentication($row))->toBe([...$row, 'remember_token' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
});

it('requires admin access and password for external SQL preview', function () {
    $url = route('asovec.sql.preview');
    $this->post($url)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->post($url)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->from('/admin')->post($url, ['password' => 'incorrect', 'source_app_key' => 'synthetic-key'])
        ->assertRedirect()->assertSessionHasErrors('external_sql');
    expect(session()->getOldInput('source_app_key'))->toBeNull();
});

it('protects transfer credential issuance with administrator authentication and password', function () {
    $url = route('asovec.sql.credential');
    $this->post($url)->assertRedirect();
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->post($url)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->post($url, ['password' => 'incorrect', 'transfer_acknowledged' => '1'])
        ->assertRedirect()->assertSessionHasErrors('credential_general');
    expect(session()->getOldInput('password'))->toBeNull();
});

it('separates the credential error for a selected backup from external import errors', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $name = 'asovec-20261208-000000-0123456789abcdef.sql';
    $this->post(route('asovec.sql.credential'), ['name' => $name, 'password' => 'incorrect', 'transfer_acknowledged' => '1'])
        ->assertRedirect()->assertSessionHasErrors('credential_'.hash('sha256', $name))->assertSessionDoesntHaveErrors('external_sql');
});

it('returns a safe JSON verification failure without flashing secrets', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->postJson(route('asovec.sql.preview'), ['password' => 'incorrect', 'source_app_key' => 'synthetic-key'])
        ->assertStatus(422)->assertJsonPath('not_started', true)->assertJsonPath('message', 'Contraseña del administrador incorrecta.');
    expect(session()->getOldInput('source_app_key'))->toBeNull();
});

it('rejects unauthorized external confirmation without creating a web restoration', function () {
    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->postJson(route('asovec.sql.start'), [])->assertForbidden();
    expect(WebRestoreGate::active())->toBeFalse();
});
