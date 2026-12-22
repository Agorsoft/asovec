<?php

use App\Support\Iban;

test('acepta IBAN con espacios y minusculas y los normaliza', function () {
    expect(Iban::isValid('es66 2100 0418 4012 3456 7891'))->toBeTrue()
        ->and(Iban::normalize('es66 2100 0418 4012 3456 7891'))->toBe('ES6621000418401234567891')
        ->and(Iban::display('ES6621000418401234567891'))->toBe('ES66 2100 0418 4012 3456 7891');
});

test('admite IBAN de diferentes longitudes oficiales', function (string $iban) {
    expect(Iban::isValid($iban))->toBeTrue();
})->with([
    'ES9121000418450200051332',
    'DE89370400440532013000',
    'GB82WEST12345698765432',
    'NO9386011117947',
]);

test('rechaza IBAN incorrectos', function (string $iban) {
    expect(Iban::isValid($iban))->toBeFalse()
        ->and(Iban::accepts($iban))->toBeFalse();
})->with([
    'ES6721000418401234567891',
    'ES662100041840123456789',
    'ES66-2100-0418-4012-3456-7891',
    'XX6621000418401234567891',
    'ES662100041840123456789A',
]);

test('el IBAN es opcional y no modifica un dato historico invalido sin cambios', function () {
    expect(Iban::accepts(null))->toBeTrue()
        ->and(Iban::accepts('   '))->toBeTrue()
        ->and(Iban::forStorage('   '))->toBeNull()
        ->and(Iban::accepts('IBAN anterior', 'IBAN anterior'))->toBeTrue()
        ->and(Iban::display('IBAN anterior'))->toBe('IBAN anterior')
        ->and(Iban::forStorage('IBAN anterior', 'IBAN anterior'))->toBe('IBAN anterior')
        ->and(Iban::accepts('IBAN distinto', 'IBAN anterior'))->toBeFalse()
        ->and(Iban::forStorage('es66 2100 0418 4012 3456 7891', 'IBAN anterior'))->toBe('ES6621000418401234567891');
});
