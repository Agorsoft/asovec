<?php

use App\Models\Association;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->association = Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
});

function memberNumberingAuditMember(string $number): Member
{
    $member = Member::factory()->create([
        'member_number' => null,
    ]);

    DB::table('members')
        ->where('id', $member->id)
        ->update([
            'member_number' => $number,
        ]);

    return $member->refresh();
}

test('el generador conserva el contador aunque no existan numeros superiores', function () {
    memberNumberingAuditMember('200');

    expect(Association::nextMemberNumber())->toBe(225)
        ->and(Association::nextMemberNumber())->toBe(226)
        ->and($this->association->refresh()->last_member_number)
        ->toBe(226)
        ->and($this->association->last_receipt_number)
        ->toBe(64);
});

test('el generador recupera el maximo numerico historico', function () {
    memberNumberingAuditMember('000250');
    memberNumberingAuditMember('999-antiguo');

    expect(Association::nextMemberNumber())->toBe(251)
        ->and($this->association->refresh()->last_member_number)
        ->toBe(251);

    $this->assertDatabaseHas('members', [
        'member_number' => '000250',
    ]);

    $this->assertDatabaseHas('members', [
        'member_number' => '999-antiguo',
    ]);
});

test('una sincronizacion desactualizada no reduce el contador', function () {
    Association::syncLastMemberNumber('220');

    expect($this->association->refresh()->last_member_number)
        ->toBe(224);

    Association::syncLastMemberNumber('250');
    Association::syncLastMemberNumber('230');

    expect($this->association->refresh()->last_member_number)
        ->toBe(250)
        ->and(Association::nextMemberNumber())->toBe(251);
});

test('la sincronizacion recupera el maximo historico sin consumir numeracion', function () {
    memberNumberingAuditMember('270');

    Association::syncLastMemberNumber();

    expect($this->association->refresh()->last_member_number)
        ->toBe(270);

    Association::syncLastMemberNumber();

    expect($this->association->refresh()->last_member_number)
        ->toBe(270)
        ->and(Association::nextMemberNumber())->toBe(271);
});

test('sincronizar socios no modifica el contador de recibos', function () {
    Association::syncLastMemberNumber('300');

    expect($this->association->refresh()->last_member_number)
        ->toBe(300)
        ->and($this->association->last_receipt_number)
        ->toBe(64)
        ->and($this->association->receipt_number_mask)
        ->toBe('{Y:2}-{N:4}');
});

test('una operacion revertida no consume numeracion de socio', function () {
    expect(function () {
        DB::transaction(function () {
            expect(Association::nextMemberNumber())->toBe(225);

            throw new \RuntimeException('Fallo simulado');
        });
    })->toThrow(
        \RuntimeException::class,
        'Fallo simulado'
    );

    expect($this->association->refresh()->last_member_number)
        ->toBe(224)
        ->and(Association::nextMemberNumber())->toBe(225);
});

test('el agotamiento del contador impide generar numeros incorrectos', function () {
    DB::table('associations')
        ->where('id', $this->association->id)
        ->update([
            'last_member_number' => PHP_INT_MAX,
        ]);

    expect(fn () => Association::nextMemberNumber())
        ->toThrow(
            ValidationException::class,
            'Se ha alcanzado el límite de numeración de socios.'
        );

    expect($this->association->refresh()->last_member_number)
        ->toBe(PHP_INT_MAX);
});

test('un numero historico excesivo se detecta sin modificar el contador', function () {
    $number = (string) PHP_INT_MAX.'0';

    memberNumberingAuditMember($number);

    expect(fn () => Association::nextMemberNumber())
        ->toThrow(
            ValidationException::class,
            'Existe un número de socio o contador que supera el límite de numeración.'
        );

    expect(fn () => Association::syncLastMemberNumber())
        ->toThrow(ValidationException::class);

    expect($this->association->refresh()->last_member_number)
        ->toBe(224);

    $this->assertDatabaseHas('members', [
        'member_number' => $number,
    ]);
});
