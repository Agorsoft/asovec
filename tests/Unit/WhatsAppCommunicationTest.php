<?php

use App\Services\WhatsAppCommunication;

test('normaliza teléfonos nacionales e internacionales sin modificar el original', function (string $phone, string $expected) {
    expect(WhatsAppCommunication::normalizePhone($phone))->toBe($expected);
})->with([
    'España móvil' => ['612 345 678', '34612345678'],
    'España fijo' => ['93 123 45 67', '34931234567'],
    'España con prefijo' => ['+34 (612) 345-678', '34612345678'],
    'España con 00' => ['0034 612.345.678', '34612345678'],
    'espacios no separables' => ["+34\u{00A0}612\u{202F}345 678", '34612345678'],
    'internacional con prefijo' => ['+1 (202) 555-0101', '12025550101'],
    'internacional con 00' => ['0044 7700 900123', '447700900123'],
]);

test('rechaza teléfonos ausentes, ambiguos o mal formados', function (?string $phone) {
    expect(WhatsAppCommunication::normalizePhone($phone))->toBeNull();
})->with([
    [null],
    [''],
    ['   '],
    ['123456789'],
    ['61234567'],
    ['6123456789'],
    ['34612345678'],
    ['+3461234567'],
    ['+34123456789'],
    ['+0012025550101'],
    ['+123456'],
    ['+1234567890123456'],
    ['612345678 ext. 1'],
    ['+34+612345678'],
    ['https://wa.me/34612345678'],
    ['612345678?text=hola'],
    ["612345678\n"],
]);

test('admite mensajes de texto con tildes, saltos de línea y signos', function () {
    expect(WhatsAppCommunication::messageError("Hola, ¿qué tal?\nGracias & saludos + 🙂"))->toBeNull()
        ->and(WhatsAppCommunication::messageError(str_repeat('a', 1000)))->toBeNull();
});

test('rechaza mensajes vacíos, inválidos o demasiado extensos', function (mixed $message) {
    expect(WhatsAppCommunication::messageError($message))->not->toBeNull();
})->with([
    [null],
    [[]],
    [''],
    [" \n\t "],
    ["\u{00A0}"],
    ["Hola\x00"],
    [str_repeat('a', 1001)],
    [str_repeat('🙂', 200)],
]);
