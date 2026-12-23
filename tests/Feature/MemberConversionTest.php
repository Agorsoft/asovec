<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Filament\Resources\Members\Pages\ConvertNonMember;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(
        User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->association = Association::factory()->create([
        'last_member_number' => 10,
        'last_receipt_number' => 20,
    ]);

    $this->nonMember = Member::factory()->create([
        'member_type' => MemberType::NoSocio,
        'member_number' => null,
        'status' => MemberStatus::Pendiente,
        'first_name' => 'Persona',
        'last_name' => 'De prueba',
        'joined_at' => null,
        'left_at' => null,
    ]);
});

test('abrir el formulario de conversion no modifica al no socio', function () {
    $original = $this->nonMember->fresh()->getAttributes();

    Livewire::test(ConvertNonMember::class, [
        'record' => $this->nonMember->id,
    ])->assertStatus(200);

    expect($this->nonMember->fresh()->getAttributes())
        ->toBe($original)
        ->and(
            (int) $this->association->fresh()->last_member_number
        )->toBe(10)
        ->and(
            (int) $this->association->fresh()->last_receipt_number
        )->toBe(20)
        ->and($this->nonMember->quotas()->count())
        ->toBe(0);
});

test('abandonar el formulario de conversion conserva al no socio', function () {
    Livewire::test(ConvertNonMember::class, [
        'record' => $this->nonMember->id,
    ])->set('data.first_name', 'Nombre modificado');

    $member = $this->nonMember->fresh();

    expect($member->member_type)
        ->toBe(MemberType::NoSocio)
        ->and($member->first_name)
        ->toBe('PERSONA')
        ->and($member->member_number)
        ->toBeNull()
        ->and(
            (int) $this->association->fresh()->last_member_number
        )->toBe(10);
});

test('una conversion con errores de validacion no modifica al no socio', function () {
    Livewire::test(ConvertNonMember::class, [
        'record' => $this->nonMember->id,
    ])
        ->fillForm([
            'first_name' => null,
        ])
        ->call('save')
        ->assertHasFormErrors(['first_name']);

    expect($this->nonMember->fresh()->member_type)
        ->toBe(MemberType::NoSocio)
        ->and(
            (int) $this->association->fresh()->last_member_number
        )->toBe(10);
});

test('no se puede abrir el formulario de conversion de un socio existente', function () {
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
    ]);

    Livewire::test(ConvertNonMember::class, [
        'record' => $member->id,
    ])->assertForbidden();
});
