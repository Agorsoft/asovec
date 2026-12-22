<?php

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\CreateTransaction;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Association;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use App\Filament\Resources\Transactions\Pages\EditTransaction;

uses(RefreshDatabase::class);

test('se puede crear una transaccion desde el CRUD', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create([
        'payment_methods' => ['Transferencia'],
    ]);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Ingreso->value,
            'amount' => 30,
            'date' => '2026-01-15',
            'payment_method' => 'Transferencia',
            'description' => 'Cobro manual de cuota',
            'reference_type' => null,
            'reference_id' => null,
            'notes' => 'Creada desde test',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $transaction = Transaction::query()->first();

    expect($transaction)->not()->toBeNull()
        ->and($transaction->type)->toEqual(TransactionType::Ingreso)
        ->and((float) $transaction->amount)->toBe(30.0)
        ->and($transaction->source_type)->toEqual(TransactionSourceType::Manual)
        ->and($transaction->category_id)->toBeNull()
        ->and($transaction->description)->toBe('Cobro manual de cuota');
});

test('listado de transacciones incluye exportacion inmediata con columnas opcionales', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Transaction::factory()->create([
        'type' => TransactionType::Ingreso->value,
        'amount' => 100,
        'date' => now()->subDay(),
        'description' => 'Test transaction',
        'payment_method' => 'Transferencia',
        'receipt_number' => 'REC001',
        'notes' => 'Test notes',
    ]);

    Livewire::test(ListTransactions::class)
        ->assertTableHeaderActionsExistInOrder(['exportTransactions'])
        ->assertTableActionExists('exportTransactions')
        ->mountTableAction('exportTransactions')
        ->setTableActionData([
            'optional_columns' => [
                'payment_method',
                'receipt_number',
                'notes',
            ],
        ])
        ->callMountedTableAction();
});

test('solo se puede editar transacciones manuales desde el listado', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $manualTransaction = Transaction::factory()->create([
        'source_type' => TransactionSourceType::Manual,
    ]);

    $nonManualTransaction = Transaction::factory()->create([
        'source_type' => TransactionSourceType::Cuota,
    ]);

    expect(TransactionResource::canEdit($manualTransaction))->toBeTrue()
        ->and(TransactionResource::canEdit($nonManualTransaction))->toBeFalse()
        ->and(TransactionResource::canDelete($manualTransaction))->toBeTrue()
        ->and(TransactionResource::canDelete($nonManualTransaction))->toBeFalse();
});

test('editar transaccion no manual redirige a vista en lugar de devolver 403', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create();

    $nonManualTransaction = Transaction::factory()->create([
        'source_type' => TransactionSourceType::Cuota,
    ]);

    $this->get(TransactionResource::getUrl('edit', ['record' => $nonManualTransaction]))
        ->assertRedirect(TransactionResource::getUrl('view', ['record' => $nonManualTransaction]));
});
test('rechaza importes incorrectos en transacciones manuales', function ($amount) {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create([
        'payment_methods' => ['Transferencia'],
    ]);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Ingreso->value,
            'amount' => $amount,
            'date' => '2026-01-15',
            'payment_method' => 'Transferencia',
            'description' => 'Importe incorrecto',
        ])
        ->call('create')
        ->assertHasFormErrors(['amount']);

    expect(Transaction::query()->count())->toBe(0);
})->with([
    'importe negativo' => [-10],
    'importe cero' => [0],
    'tres decimales' => ['10.123'],
    'supera el máximo' => ['100000000.00'],
]);
test('acepta importes validos en ingresos y gastos manuales', function ($type, $amount) {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create([
        'payment_methods' => ['Transferencia'],
    ]);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => $type->value,
            'amount' => $amount,
            'date' => '2026-01-15',
            'payment_method' => 'Transferencia',
            'description' => 'Movimiento válido',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $transaction = Transaction::query()->sole();

    expect($transaction->type)->toBe($type)
        ->and($transaction->amount)->toBe($amount)
        ->and($transaction->source_type)
        ->toBe(TransactionSourceType::Manual);
})->with([
    'ingreso con decimales' => [
        TransactionType::Ingreso, '25.50',
    ],
    'gasto con decimales' => [
        TransactionType::Gasto, '15.25',
    ],
    'importe mínimo' => [
        TransactionType::Ingreso, '0.01',
    ],
    'importe máximo' => [
        TransactionType::Ingreso, '99999999.99',
    ],
]);
test('no se puede manipular el origen de una transaccion manual', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create([
        'payment_methods' => ['Transferencia'],
    ]);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Ingreso->value,
            'amount' => '30.00',
            'date' => '2026-01-15',
            'payment_method' => 'Transferencia',
            'description' => 'Intento de manipulación',
        ])
        ->set('data.source_type', TransactionSourceType::Cuota->value)
        ->set('data.reference_type', \App\Models\Quota::class)
        ->set('data.reference_id', 999)
        ->set('data.parent_transaction_id', 999)
        ->set('data.category_id', 999)
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    expect($transaction->source_type)
        ->toBe(TransactionSourceType::Manual)
        ->and($transaction->reference_type)->toBeNull()
        ->and($transaction->reference_id)->toBeNull()
        ->and($transaction->parent_transaction_id)->toBeNull()
        ->and($transaction->category_id)->toBeNull();
});
test('editar una transaccion manual no permite cambiar su origen', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Association::factory()->create([
        'payment_methods' => ['Transferencia'],
    ]);

    $transaction = Transaction::factory()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'amount' => '30.00',
        'description' => 'Movimiento original',
        'payment_method' => 'Transferencia',
        'reference_type' => null,
        'reference_id' => null,
        'parent_transaction_id' => null,
        'category_id' => null,
    ]);

    Livewire::test(EditTransaction::class, [
        'record' => $transaction->id,
    ])
        ->fillForm([
            'description' => 'Movimiento modificado',
            'amount' => '45.50',
        ])
        ->set('data.source_type', TransactionSourceType::Cuota->value)
        ->set('data.reference_type', \App\Models\Quota::class)
        ->set('data.reference_id', 999)
        ->set('data.parent_transaction_id', 999)
        ->call('save')
        ->assertHasNoFormErrors();

    $transaction->refresh();

    expect($transaction->description)->toBe('Movimiento modificado')
        ->and($transaction->amount)->toBe('45.50')
        ->and($transaction->source_type)
        ->toBe(TransactionSourceType::Manual)
        ->and($transaction->reference_type)->toBeNull()
        ->and($transaction->reference_id)->toBeNull()
        ->and($transaction->parent_transaction_id)->toBeNull();
});

test('los ingresos y gastos manuales generan recibos correlativos', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $association = Association::factory()->create([
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_receipt_number' => 40,
        'payment_methods' => ['Transferencia'],
    ]);

    foreach ([
        TransactionType::Ingreso,
        TransactionType::Gasto,
    ] as $type) {
        Livewire::test(CreateTransaction::class)
            ->fillForm([
                'type' => $type->value,
                'amount' => '30.00',
                'date' => now()->toDateString(),
                'payment_method' => 'Transferencia',
                'description' => 'Movimiento manual de prueba',
            ])
            ->call('create')
            ->assertHasNoFormErrors();
    }

    $transactions = Transaction::query()
        ->orderBy('id')
        ->get();

    $year = now()->format('y');

    expect($transactions)->toHaveCount(2)
        ->and($transactions[0]->receipt_number)
        ->toBe($year.'-0041')
        ->and($transactions[1]->receipt_number)
        ->toBe($year.'-0042')
        ->and((int) $association->fresh()->last_receipt_number)
        ->toBe(42);
});

test('no se puede manipular el numero de recibo al crear una transaccion', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $association = Association::factory()->create([
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_receipt_number' => 0,
        'payment_methods' => ['Transferencia'],
    ]);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Ingreso->value,
            'amount' => '30.00',
            'date' => now()->toDateString(),
            'payment_method' => 'Transferencia',
            'description' => 'Recibo manipulado',
        ])
        ->set('data.receipt_number', 'RECIBO-FALSO')
        ->call('create')
        ->assertHasNoFormErrors();

    $transaction = Transaction::query()->sole();

    expect($transaction->receipt_number)
        ->toBe(now()->format('y').'-0001')
        ->and((int) $association->fresh()->last_receipt_number)
        ->toBe(1);
});

test('editar una transaccion conserva su numero de recibo', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $association = Association::factory()->create([
        'last_receipt_number' => 15,
        'payment_methods' => ['Transferencia'],
    ]);

    $receiptNumber = now()->format('y').'-0015';

    $transaction = Transaction::factory()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'amount' => '30.00',
        'description' => 'Movimiento original',
        'payment_method' => 'Transferencia',
        'receipt_number' => $receiptNumber,
    ]);

    Livewire::test(EditTransaction::class, [
        'record' => $transaction->id,
    ])
        ->fillForm([
            'description' => 'Concepto modificado',
        ])
        ->set('data.receipt_number', 'RECIBO-MODIFICADO')
        ->call('save')
        ->assertHasNoFormErrors();

    $transaction->refresh();

    expect($transaction->description)
        ->toBe('Concepto modificado')
        ->and($transaction->receipt_number)
        ->toBe($receiptNumber)
        ->and((int) $association->fresh()->last_receipt_number)
        ->toBe(15);
});

test('un fallo al guardar una transaccion manual no consume numeracion', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));

    $association = Association::factory()->create([
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_receipt_number' => 10,
        'payment_methods' => ['Transferencia'],
    ]);

    $simulateFailure = true;

    Transaction::creating(function (Transaction $transaction) use (&$simulateFailure): void {
        if ($simulateFailure
            && $transaction->source_type === TransactionSourceType::Manual) {
            throw new \RuntimeException('Fallo de guardado simulado');
        }
    });

    try {
        expect(fn () => Livewire::test(CreateTransaction::class)
            ->fillForm([
                'type' => TransactionType::Ingreso->value,
                'amount' => '30.00',
                'date' => now()->toDateString(),
                'payment_method' => 'Transferencia',
                'description' => 'Movimiento fallido',
            ])
            ->call('create')
        )->toThrow(
            \RuntimeException::class,
            'Fallo de guardado simulado'
        );
    } finally {
        $simulateFailure = false;
    }

    expect(Transaction::query()->count())->toBe(0)
        ->and((int) $association->fresh()->last_receipt_number)
        ->toBe(10);

    Livewire::test(CreateTransaction::class)
        ->fillForm([
            'type' => TransactionType::Ingreso->value,
            'amount' => '30.00',
            'date' => now()->toDateString(),
            'payment_method' => 'Transferencia',
            'description' => 'Movimiento correcto',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Transaction::query()->sole()->receipt_number)
        ->toBe(now()->format('y').'-0011')
        ->and((int) $association->fresh()->last_receipt_number)
        ->toBe(11);
});
