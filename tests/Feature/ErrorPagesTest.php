<?php

use Illuminate\Support\Facades\Route;

test('las paginas de error conservan su codigo HTTP y muestran el mensaje personalizado', function (
    int $code,
    string $message
) {
    config(['app.debug' => false]);

    Route::get('/__test/error/'.$code, function () use ($code) {
        abort($code);
    });

    $this->get('/__test/error/'.$code)
        ->assertStatus($code)
        ->assertSee($message)
        ->assertSee('ASOVEC');
})->with([
    '403 acceso no autorizado' => [
        403,
        'Acceso no autorizado',
    ],
    '404 pagina no encontrada' => [
        404,
        'Página no encontrada',
    ],
    '419 sesion expirada' => [
        419,
        'Sesión o página expirada',
    ],
    '500 error interno' => [
        500,
        'Error interno del servidor',
    ],
    '503 servicio no disponible' => [
        503,
        'Servicio temporalmente no disponible',
    ],
]);
