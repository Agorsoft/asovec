<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Filament\Resources\Associations\Pages\EditAssociation;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Filament\Resources\Members\Pages\EditNonMember;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Association::factory()->create([
        'payment_methods' => [PaymentMethod::Domiciliacion, PaymentMethod::Transferencia],
    ]);
});

test('guarda nombre y apellidos en mayusculas y el IBAN sin espacios', function () {
    Livewire::test(CreateMember::class)
        ->fillForm([
            'first_name' => 'María José',
            'last_name' => 'García López',
            'payment_method_id' => PaymentMethod::Domiciliacion->value,
            'bank_account_holder' => 'MARÍA JOSÉ GARCÍA LÓPEZ',
            'bank_iban' => 'es66 2100 0418 4012 3456 7891',
            'phone' => '612345678',
            'email' => 'socio@example.test',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $member = Member::query()->sole();

    expect($member->first_name)->toBe('MARÍA JOSÉ')
        ->and($member->last_name)->toBe('GARCÍA LÓPEZ')
        ->and($member->bank_iban)->toBe('ES6621000418401234567891')
        ->and($member->phone)->toBe('612345678')
        ->and($member->email)->toBe('socio@example.test');
});

test('rechaza un IBAN nuevo con control incorrecto sin crear el socio', function () {
    Livewire::test(CreateMember::class)
        ->fillForm([
            'first_name' => 'Ana',
            'last_name' => 'García',
            'payment_method_id' => PaymentMethod::Domiciliacion->value,
            'bank_iban' => 'ES67 2100 0418 4012 3456 7891',
        ])
        ->call('create')
        ->assertHasFormErrors(['bank_iban']);

    expect(Member::query()->count())->toBe(0);
});

test('editar otros datos no impide conservar un IBAN historico incorrecto', function () {
    $member = Member::factory()->create([
        'status' => MemberStatus::Pendiente,
        'payment_method_id' => PaymentMethod::Domiciliacion,
        'bank_iban' => 'IBAN anterior',
    ]);

    Livewire::test(EditMember::class, ['record' => $member->id])
        ->fillForm(['notes' => 'Observaciones actualizadas'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($member->fresh()->bank_iban)->toBe('IBAN anterior')
        ->and($member->fresh()->notes)->toBe('Observaciones actualizadas');
});

test('editar no socios normaliza los nombres a mayusculas', function () {
    $member = Member::factory()->create([
        'member_type' => MemberType::NoSocio,
        'member_number' => null,
        'photo_path' => null,
        'bank_iban' => null,
    ]);

    Livewire::test(EditNonMember::class, ['record' => $member->id])
        ->fillForm(['first_name' => 'LAURA', 'last_name' => 'GARCÍA López'])
        ->call('save')
        ->assertHasNoFormErrors();

    $member->refresh();

    expect($member->first_name)->toBe('LAURA')
        ->and($member->last_name)->toBe('GARCÍA LÓPEZ')
        ->and($member->photo_path)->toBeNull()
        ->and($member->bank_iban)->toBeNull();
});

test('la asociacion admite el IBAN agrupado y guarda el valor normalizado', function () {
    $association = Association::query()->sole();

    Livewire::test(EditAssociation::class, ['record' => $association->id])
        ->fillForm(['iban' => 'ES66 2100 0418 4012 3456 7891', 'creditor_identifier' => 'ES81000B00000000'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($association->fresh()->iban)->toBe('ES6621000418401234567891')
        ->and($association->fresh()->creditor_identifier)->toBe('ES81000B00000000');
});
