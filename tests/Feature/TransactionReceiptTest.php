<?php

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->association = Association::factory()->create([
        'last_receipt_number' => 42,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);

    $this->admin = User::factory()->create([
        'is_admin' => true,
    ]);

    $this->transaction = Transaction::factory()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'amount' => '150.00',
        'description' => 'Ingreso manual de prueba',
        'date' => now()->toDateString(),
        'payment_method' => 'Transferencia',
        'receipt_number' => now()->format('y').'-0042',
        'parent_transaction_id' => null,
        'reference_type' => null,
        'reference_id' => null,
        'category_id' => null,
    ]);
});

test('se pueden imprimir los justificantes manuales en los tres formatos', function ($type, $format) {
    $this->transaction->update([
        'type' => $type,
    ]);

    $this->actingAs($this->admin);

    $response = $this->get(route(
        'transactions.receipt.show',
        [
            'transaction' => $this->transaction->id,
            'type' => $format,
        ]
    ));

    $response->assertOk();

    $response->assertHeader(
        'Content-Type',
        'application/pdf'
    );

    expect($response->getContent())
        ->toStartWith('%PDF-');

    expect(
        (string) $response->headers->get('Content-Disposition')
    )->toContain(
        $type === TransactionType::Ingreso
            ? 'justificante_ingreso_'
            : 'justificante_gasto_'
    );
})->with([
    'ingreso A4' => [TransactionType::Ingreso, 'full'],
    'ingreso original A5' => [TransactionType::Ingreso, 'association'],
    'ingreso copia A5' => [TransactionType::Ingreso, 'recipient'],
    'gasto A4' => [TransactionType::Gasto, 'full'],
    'gasto original A5' => [TransactionType::Gasto, 'association'],
    'gasto copia A5' => [TransactionType::Gasto, 'recipient'],
]);

test('reimprimir un justificante no modifica la transaccion ni consume numeracion', function () {
    $this->actingAs($this->admin);

    $original = $this->transaction->fresh()->getAttributes();

    foreach (['full', 'association', 'recipient'] as $format) {
        $this->get(route(
            'transactions.receipt.show',
            [
                'transaction' => $this->transaction->id,
                'type' => $format,
            ]
        ))->assertOk();
    }

    expect($this->transaction->fresh()->getAttributes())
        ->toBe($original)
        ->and((int) $this->association->fresh()->last_receipt_number)
        ->toBe(42);
});

test('no se puede imprimir un justificante manual de una transaccion automatica', function () {
    $this->transaction->update([
        'source_type' => TransactionSourceType::Cuota,
    ]);

    $this->actingAs($this->admin);

    $this->get(route(
        'transactions.receipt.show',
        ['transaction' => $this->transaction->id]
    ))->assertNotFound();
});

test('no se puede imprimir un justificante sin numero de recibo', function () {
    $this->transaction->update([
        'receipt_number' => null,
    ]);

    $this->actingAs($this->admin);

    $this->get(route(
        'transactions.receipt.show',
        ['transaction' => $this->transaction->id]
    ))->assertNotFound();

    expect((int) $this->association->fresh()->last_receipt_number)
        ->toBe(42);
});

test('un usuario no autenticado no puede imprimir justificantes', function () {
    $this->get(route(
        'transactions.receipt.show',
        ['transaction' => $this->transaction->id]
    ))->assertRedirect();
});

test('una partida secundaria no puede generar un justificante independiente', function () {
    $child = Transaction::factory()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'parent_transaction_id' => $this->transaction->id,
        'receipt_number' => $this->transaction->receipt_number,
        'amount' => '10.00',
    ]);

    $this->actingAs($this->admin);

    $this->get(route(
        'transactions.receipt.show',
        ['transaction' => $child->id]
    ))->assertNotFound();
});
test('el servicio selecciona los tres formatos de justificantes manuales', function () {
    $this->actingAs($this->admin);

    foreach (['full', 'association', 'recipient'] as $format) {
        expect(
            \App\Services\TransactionReceiptService::url(
                $this->transaction,
                $format
            )
        )->toBe(route('transactions.receipt.show', [
            'transaction' => $this->transaction->id,
            'type' => $format,
        ]));
    }
});
test('una transaccion automatica sin registro original no permite imprimir', function () {
    $this->actingAs($this->admin);

    $this->transaction->update([
        'source_type' => TransactionSourceType::Cuota,
        'reference_type' => null,
        'reference_id' => null,
    ]);

    expect(
        \App\Services\TransactionReceiptService::canPrint(
            $this->transaction->fresh()
        )
    )->toBeFalse();
});
test('el servicio de impresion excluye las partidas secundarias', function () {
    $this->actingAs($this->admin);

    $child = Transaction::factory()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'parent_transaction_id' => $this->transaction->id,
        'receipt_number' => $this->transaction->receipt_number,
        'amount' => '10.00',
    ]);

    expect(
        \App\Services\TransactionReceiptService::canPrint($child)
    )->toBeFalse();
});
test('el servicio no ofrece impresion para manuales sin recibo', function () {
    $this->actingAs($this->admin);

    $this->transaction->update([
        'receipt_number' => null,
    ]);

    expect(
        \App\Services\TransactionReceiptService::url(
            $this->transaction->fresh()
        )
    )->toBeNull();
});
