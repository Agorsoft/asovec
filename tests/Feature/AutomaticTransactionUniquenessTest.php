<?php

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Quota;
use App\Models\Registration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function automaticAuditInsert(array $attributes = []): int
{
    return DB::table('transactions')->insertGetId(array_merge([
        'type' => TransactionType::Ingreso->value,
        'source_type' => TransactionSourceType::Manual->value,
        'amount' => 25,
        'date' => now()->toDateString(),
        'description' => 'Movimiento ficticio de auditoría',
        'payment_method' => 'Transferencia',
        'reference_type' => null,
        'reference_id' => null,
        'parent_transaction_id' => null,
        'receipt_number' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

test('no se puede duplicar un movimiento principal automatico', function (
    string $reference,
    TransactionType $type,
    TransactionSourceType $source
) {
    $attributes = [
        'reference_type' => $reference,
        'reference_id' => 1001,
        'type' => $type->value,
        'source_type' => $source->value,
    ];

    automaticAuditInsert($attributes);

    expect(fn () => automaticAuditInsert($attributes))
        ->toThrow(
            QueryException::class,
            'UNIQUE constraint failed: transactions.reference_type, transactions.reference_id, transactions.type'
        );

    expect(DB::table('transactions')->count())->toBe(1);
})->with([
    'ingreso cuota' => [
        Quota::class,
        TransactionType::Ingreso,
        TransactionSourceType::Cuota,
    ],
    'devolucion cuota' => [
        Quota::class,
        TransactionType::Gasto,
        TransactionSourceType::ReembolsoCuota,
    ],
    'ingreso inscripcion' => [
        Registration::class,
        TransactionType::Ingreso,
        TransactionSourceType::InscripcionEvento,
    ],
    'devolucion inscripcion' => [
        Registration::class,
        TransactionType::Gasto,
        TransactionSourceType::ReembolsoInscripcionEvento,
    ],
    'ingreso venta especial' => [
        Registration::class,
        TransactionType::Ingreso,
        TransactionSourceType::InscripcionEspecial,
    ],
    'devolucion venta especial' => [
        Registration::class,
        TransactionType::Gasto,
        TransactionSourceType::ReembolsoEspecial,
    ],
]);

test('cambiar el origen no permite duplicar un ingreso principal', function () {
    $attributes = [
        'reference_type' => Registration::class,
        'reference_id' => 1001,
        'type' => TransactionType::Ingreso->value,
        'source_type' => TransactionSourceType::InscripcionEvento->value,
    ];

    automaticAuditInsert($attributes);

    expect(fn () => automaticAuditInsert(array_merge(
        $attributes,
        [
            'source_type' =>
                TransactionSourceType::InscripcionEspecial->value,
        ]
    )))->toThrow(
        QueryException::class,
        'UNIQUE constraint failed: transactions.reference_type, transactions.reference_id, transactions.type'
    );

    expect(DB::table('transactions')->count())->toBe(1);
});

test('se permiten ingresos devoluciones y referencias independientes', function () {
    automaticAuditInsert([
        'reference_type' => Quota::class,
        'reference_id' => 1001,
        'source_type' => TransactionSourceType::Cuota->value,
    ]);

    automaticAuditInsert([
        'reference_type' => Quota::class,
        'reference_id' => 1001,
        'type' => TransactionType::Gasto->value,
        'source_type' => TransactionSourceType::ReembolsoCuota->value,
    ]);

    automaticAuditInsert([
        'reference_type' => Quota::class,
        'reference_id' => 1002,
        'source_type' => TransactionSourceType::Cuota->value,
    ]);

    automaticAuditInsert([
        'reference_type' => Registration::class,
        'reference_id' => 1001,
        'source_type' => TransactionSourceType::InscripcionEvento->value,
    ]);

    expect(DB::table('transactions')->count())->toBe(4);
});

test('los movimientos manuales independientes siguen permitidos', function () {
    automaticAuditInsert();
    automaticAuditInsert();

    automaticAuditInsert([
        'type' => TransactionType::Gasto->value,
    ]);

    expect(DB::table('transactions')->count())->toBe(3);
});

test('no se pueden duplicar partidas automaticas dentro del mismo movimiento', function () {
    $attributes = [
        'reference_type' => Registration::class,
        'reference_id' => 1001,
    ];

    $parent = automaticAuditInsert(array_merge($attributes, [
        'source_type' =>
            TransactionSourceType::InscripcionEvento->value,
    ]));

    $base = array_merge($attributes, [
        'parent_transaction_id' => $parent,
        'source_type' =>
            TransactionSourceType::BaseInscripcionEvento->value,
    ]);

    automaticAuditInsert($base);

    automaticAuditInsert(array_merge($base, [
        'source_type' =>
            TransactionSourceType::RecargoEvento->value,
    ]));

    expect(fn () => automaticAuditInsert($base))
        ->toThrow(
            QueryException::class,
            'UNIQUE constraint failed: transactions.parent_transaction_id, transactions.source_type, transactions.type'
        );

    expect(DB::table('transactions')
        ->where('parent_transaction_id', $parent)
        ->count())->toBe(2);
});

test('se permiten desgloses de devoluciones y de movimientos distintos', function () {
    foreach ([1001, 1002] as $referenceId) {
        $attributes = [
            'reference_type' => Registration::class,
            'reference_id' => $referenceId,
            'type' => TransactionType::Gasto->value,
            'source_type' =>
                TransactionSourceType::ReembolsoInscripcionEvento->value,
        ];

        $parent = automaticAuditInsert($attributes);

        automaticAuditInsert(array_merge($attributes, [
            'parent_transaction_id' => $parent,
        ]));

        automaticAuditInsert(array_merge($attributes, [
            'parent_transaction_id' => $parent,
            'source_type' =>
                TransactionSourceType::ReembolsoRecargoEvento->value,
        ]));
    }

    expect(DB::table('transactions')->count())->toBe(6)
        ->and(DB::table('transactions')
            ->whereNull('parent_transaction_id')
            ->count())->toBe(2)
        ->and(DB::table('transactions')
            ->whereNotNull('parent_transaction_id')
            ->count())->toBe(4);
});

test('no se puede modificar un movimiento para duplicar otra referencia', function () {
    $attributes = [
        'reference_type' => Quota::class,
        'source_type' => TransactionSourceType::Cuota->value,
    ];

    automaticAuditInsert(array_merge($attributes, [
        'reference_id' => 1001,
    ]));

    $second = automaticAuditInsert(array_merge($attributes, [
        'reference_id' => 1002,
    ]));

    expect(fn () => DB::table('transactions')
        ->where('id', $second)
        ->update([
            'reference_id' => 1001,
        ]))->toThrow(QueryException::class);

    $this->assertDatabaseHas('transactions', [
        'id' => $second,
        'reference_id' => 1002,
    ]);
});
