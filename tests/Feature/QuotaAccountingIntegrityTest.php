<?php

use App\Enums\MemberStatus;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->association = Association::factory()->create([
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_receipt_number' => 0,
        'last_member_number' => 0,
    ]);

    $this->quotaType = QuotaType::query()->create([
        'name' => 'Cuota integridad contable',
        'period_type' => PaymentPeriod::Anual->value,
        'default_amount' => 60,
        'grace_days' => 10,
        'refund_days' => 10,
        'sort_order' => 1,
        'align_period_start' => true,
    ]);

    $this->member = Member::query()->create([
        'member_number' => null,
        'first_name' => 'Socio',
        'last_name' => 'Pruebas',
        'status' => MemberStatus::Pendiente,
    ]);

    $this->quota = Quota::query()->create([
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
        'period_start' => now()->startOfYear()->toDateString(),
        'period_end' => now()->endOfYear()->toDateString(),
        'amount' => '60.00',
        'status' => QuotaStatus::Pendiente,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);
});

test('repetir el cobro conserva los datos originales', function () {
    $this->quota->markAsPaid(
        'Transferencia',
        'Pago original'
    );

    $original = $this->quota->getAttributes();

    $this->quota->markAsPaid(
        'Efectivo',
        'Segundo intento'
    );

    expect($this->quota->getAttributes())->toBe($original)
        ->and($this->quota->transactions()->count())->toBe(1)
        ->and((int) $this->association->fresh()->last_receipt_number)
        ->toBe(1);

    $income = $this->quota->transactions()->sole();

    expect($income->amount)->toBe('60.00')
        ->and($income->type)->toBe(TransactionType::Ingreso)
        ->and($income->source_type)->toBe(TransactionSourceType::Cuota)
        ->and($income->payment_method)->toBe('Transferencia')
        ->and($income->notes)->toBe('Pago original');
});

test('dos instancias de una cuota no duplican el cobro', function () {
    $first = Quota::query()->findOrFail($this->quota->id);
    $second = Quota::query()->findOrFail($this->quota->id);

    $first->markAsPaid('Transferencia');

    $second->markAsPaid('Efectivo');

    expect($second->status)->toBe(QuotaStatus::Pagada)
        ->and($second->receipt_number)->toBe($first->receipt_number)
        ->and($second->payment_method)->toBe('Transferencia')
        ->and($this->quota->transactions()->count())->toBe(1)
        ->and((int) $this->association->fresh()->last_receipt_number)
        ->toBe(1);
});

test('cambiar el numero del socio no duplica un ingreso', function () {
    $this->quota->markAsPaid('Transferencia');

    $income = $this->quota->transactions()->sole();
    $originalDescription = $income->description;

    $this->member->refresh()->update([
        'member_number' => '9001',
    ]);

    $this->quota->refresh()->markAsPaid('Transferencia');

    expect($this->quota->transactions()->count())->toBe(1)
        ->and($income->fresh()->description)->toBe($originalDescription)
        ->and((int) $this->association->fresh()->last_receipt_number)
        ->toBe(1);
});

test('una cuota cancelada no se puede volver a cobrar', function () {
    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect(fn () => $this->quota->markAsPaid('Efectivo'))
        ->toThrow(ValidationException::class);

    expect($this->quota->fresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($this->quota->transactions()->count())->toBe(2)
        ->and((int) $this->association->fresh()->last_receipt_number)
        ->toBe(1);
});

test('un fallo contable revierte el cobro completo', function () {
    $simulateFailure = true;

    Transaction::creating(function (Transaction $transaction) use (&$simulateFailure): void {
        if ($simulateFailure
            && $transaction->source_type === TransactionSourceType::Cuota) {
            throw new \RuntimeException('Fallo contable simulado');
        }
    });

    try {
        expect(fn () => $this->quota->markAsPaid('Transferencia'))
            ->toThrow(\RuntimeException::class, 'Fallo contable simulado');
    } finally {
        $simulateFailure = false;
    }

    $this->quota->refresh();
    $this->member->refresh();
    $this->association->refresh();

    expect($this->quota->status)->toBe(QuotaStatus::Pendiente)
        ->and($this->quota->receipt_number)->toBeNull()
        ->and($this->quota->paid_at)->toBeNull()
        ->and($this->quota->transactions()->count())->toBe(0)
        ->and($this->member->status)->toBe(MemberStatus::Pendiente)
        ->and($this->member->member_number)->toBeNull()
        ->and((int) $this->association->last_receipt_number)->toBe(0)
        ->and((int) $this->association->last_member_number)->toBe(0);

    // Después del fallo, el cobro debe poder realizarse normalmente.
    $this->quota->markAsPaid('Transferencia');

    expect($this->quota->status)->toBe(QuotaStatus::Pagada)
        ->and($this->quota->transactions()->count())->toBe(1);
});
test('una cuota pagada no permite modificar sus datos historicos', function ($field, $value) {
    $this->quota->markAsPaid('Transferencia');

    $original = $this->quota->getAttributes();

    expect(fn () => $this->quota->update([
        $field => $value,
    ]))->toThrow(ValidationException::class);

    expect($this->quota->fresh()->getAttributes())
        ->toBe($original)
        ->and($this->quota->transactions()->count())
        ->toBe(1);
})->with([
    'importe' => ['amount', '90.00'],
    'inicio del periodo' => ['period_start', '2030-01-01'],
    'fin del periodo' => ['period_end', '2030-12-31'],
    'fecha de pago' => ['paid_at', '2030-01-01'],
    'numero de recibo' => ['receipt_number', 'REC-MODIFICADO'],
    'metodo de pago' => ['payment_method', 'Efectivo'],
]);
test('una cuota pagada permite modificar notas sin alterar su ingreso', function () {
    $this->quota->markAsPaid(
        'Transferencia',
        'Pago original'
    );

    $income = $this->quota->transactions()->sole();
    $originalIncome = $income->getAttributes();

    $this->quota->update([
        'notes' => 'Observaciones administrativas',
    ]);

    expect($this->quota->fresh()->notes)
        ->toBe('Observaciones administrativas')
        ->and($income->fresh()->getAttributes())
        ->toBe($originalIncome)
        ->and($this->quota->transactions()->count())
        ->toBe(1);
});
test('una cuota pagada no puede volver a pendiente o vencida', function ($status) {
    $this->quota->markAsPaid('Transferencia');

    expect(fn () => $this->quota->update([
        'status' => $status,
    ]))->toThrow(ValidationException::class);

    expect($this->quota->fresh()->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($this->quota->transactions()->count())
        ->toBe(1);
})->with([
    QuotaStatus::Pendiente,
    QuotaStatus::Vencida,
]);
test('repetir una cancelacion no duplica la devolucion', function () {
    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($this->quota->fresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($this->quota->transactions()->count())
        ->toBe(2);

    $refund = $this->quota->transactions()
        ->where('source_type', TransactionSourceType::ReembolsoCuota->value)
        ->sole();

    expect($refund->amount)->toBe('60.00')
        ->and($refund->type)->toBe(TransactionType::Gasto);
});
test('un fallo al generar la devolucion revierte la cancelacion', function () {
    $this->quota->markAsPaid('Transferencia');

    $simulateFailure = true;

    Transaction::creating(function (Transaction $transaction) use (&$simulateFailure): void {
        if ($simulateFailure
            && $transaction->source_type === TransactionSourceType::ReembolsoCuota) {
            throw new \RuntimeException('Fallo de devolución simulado');
        }
    });

    try {
        expect(fn () => $this->quota->update([
            'status' => QuotaStatus::Cancelada,
        ]))->toThrow(
            \RuntimeException::class,
            'Fallo de devolución simulado'
        );
    } finally {
        $simulateFailure = false;
    }

    $this->quota->refresh();
    $this->member->refresh();

    expect($this->quota->status)->toBe(QuotaStatus::Pagada)
        ->and($this->member->status)->toBe(MemberStatus::Activo)
        ->and($this->quota->transactions()->count())->toBe(1);

    // Después del fallo, la devolución debe funcionar.
    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($this->quota->fresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($this->quota->transactions()->count())
        ->toBe(2)
        ->and($this->member->fresh()->status)
        ->toBe(MemberStatus::Pendiente);
});
test('cambiar directamente una cuota a pagada genera su ingreso', function () {
    $this->quota->update([
        'status' => QuotaStatus::Pagada,
        'payment_method' => 'Transferencia',
    ]);

    $this->quota->refresh();

    expect($this->quota->status)->toBe(QuotaStatus::Pagada)
        ->and($this->quota->paid_at)->not()->toBeNull()
        ->and($this->quota->receipt_number)->not()->toBeNull()
        ->and($this->member->fresh()->status)
        ->toBe(MemberStatus::Activo);

    $income = $this->quota->transactions()->sole();

    expect($income->amount)->toBe('60.00')
        ->and($income->source_type)->toBe(TransactionSourceType::Cuota)
        ->and($income->type)->toBe(TransactionType::Ingreso);
});
test('una cuota cancelada conserva su importe historico', function () {
    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect(fn () => $this->quota->update([
        'amount' => '100.00',
    ]))->toThrow(ValidationException::class);

    expect($this->quota->fresh()->amount)->toBe('60.00')
        ->and($this->quota->transactions()->count())
        ->toBe(2);
});
test('una instancia desactualizada no duplica una devolucion', function () {
    $this->quota->markAsPaid('Transferencia');

    $first = Quota::query()->findOrFail($this->quota->id);
    $second = Quota::query()->findOrFail($this->quota->id);

    $first->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect(fn () => $second->update([
        'status' => QuotaStatus::Cancelada,
    ]))->toThrow(ValidationException::class);

    expect($second->fresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($this->quota->transactions()->count())
        ->toBe(2);
});
test('una cuota pendiente no permite cambiar de socio', function () {
    $otherMember = Member::query()->create([
        'member_number' => '9002',
        'first_name' => 'Otro',
        'last_name' => 'Socio',
        'status' => MemberStatus::Pendiente,
    ]);

    expect(fn () => $this->quota->update([
        'member_id' => $otherMember->id,
    ]))->toThrow(ValidationException::class);

    expect($this->quota->fresh()->member_id)
        ->toBe($this->member->id)
        ->and($this->quota->transactions()->count())
        ->toBe(0);
});
test('las cuotas canceladas se ocultan por defecto pero se pueden consultar', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $pending = Quota::query()->create([
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
        'period_start' => now()->startOfYear()->toDateString(),
        'period_end' => now()->endOfYear()->toDateString(),
        'amount' => '60.00',
        'status' => QuotaStatus::Pendiente,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);

    \Livewire\Livewire::test(
        \App\Filament\Resources\Quotas\Pages\ListQuotas::class
    )
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$this->quota])
        ->filterTable('status', QuotaStatus::Cancelada->value)
        ->assertCanSeeTableRecords([$this->quota])
        ->assertCanNotSeeTableRecords([$pending])
        ->filterTable('status', 'todas')
        ->assertCanSeeTableRecords([$pending, $this->quota]);
});
test('desde transacciones se pueden imprimir cobros y devoluciones de cuotas', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $income = $this->quota->transactions()
        ->where('source_type', TransactionSourceType::Cuota->value)
        ->sole();

    foreach ([
        'full' => 'full',
        'association' => 'association',
        'recipient' => 'member',
    ] as $format => $expected) {
        expect(
            \App\Services\TransactionReceiptService::url(
                $income,
                $format
            )
        )->toBe(route('quotas.receipt.show', [
            'quota' => $this->quota->id,
            'type' => $expected,
        ]));
    }

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $refund = $this->quota->transactions()
        ->where(
            'source_type',
            TransactionSourceType::ReembolsoCuota->value
        )
        ->sole();

    foreach ([
        'full' => 'refund',
        'association' => 'refund_association',
        'recipient' => 'refund_member',
    ] as $format => $expected) {
        expect(
            \App\Services\TransactionReceiptService::url(
                $refund,
                $format
            )
        )->toBe(route('quotas.receipt.show', [
            'quota' => $this->quota->id,
            'type' => $expected,
        ]));
    }
});
test('un ingreso de cuota y su devolucion permiten navegacion bidireccional', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $income = $this->quota->transactions()
        ->where('type', TransactionType::Ingreso->value)
        ->sole();

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $refund = $this->quota->transactions()
        ->where('type', TransactionType::Gasto->value)
        ->sole();

    $relatedIncome =
        \App\Services\TransactionRelationsService::related($refund);

    $relatedRefund =
        \App\Services\TransactionRelationsService::related($income);

    expect($relatedIncome)->toHaveCount(1)
        ->and($relatedIncome->first()->id)->toBe($income->id)
        ->and($relatedRefund)->toHaveCount(1)
        ->and($relatedRefund->first()->id)->toBe($refund->id);
});
test('un ingreso sin devolucion no tiene movimientos relacionados', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $income = $this->quota->transactions()->sole();

    expect(
        \App\Services\TransactionRelationsService::related($income)
    )->toHaveCount(0);
});
test('una devolucion con referencia inexistente no genera un enlace incorrecto', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $refund = $this->quota->transactions()
        ->where('type', TransactionType::Gasto->value)
        ->sole();

    // Simular una referencia histórica incorrecta.
    $refund->update([
        'notes' => 'Reembolso de transacción #999999999',
    ]);

    expect(
        \App\Services\TransactionRelationsService::related($refund)
    )->toHaveCount(0);
});
test('una devolucion no puede enlazar con el ingreso de otra cuota', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $refund = $this->quota->transactions()
        ->where('type', TransactionType::Gasto->value)
        ->sole();

    $otherQuota = Quota::query()->create([
        'member_id' => $this->member->id,
        'quota_type_id' => $this->quotaType->id,
        'period_start' => now()->startOfYear()->toDateString(),
        'period_end' => now()->endOfYear()->toDateString(),
        'amount' => '60.00',
        'status' => QuotaStatus::Pendiente,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);

    $otherQuota->markAsPaid('Transferencia');

    $otherIncome = $otherQuota->transactions()->sole();

    $refund->update([
        'notes' => "Reembolso de transacción #{$otherIncome->id}",
    ]);

    expect(
        \App\Services\TransactionRelationsService::related($refund)
    )->toHaveCount(0);

    expect(
        \App\Services\TransactionRelationsService::related($otherIncome)
    )->toHaveCount(0);
});
test('consultar movimientos relacionados no modifica datos contables', function () {
    $this->actingAs(
        \App\Models\User::factory()->create([
            'is_admin' => true,
        ])
    );

    $this->quota->markAsPaid('Transferencia');

    $this->quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    $original = $this->quota->transactions()
        ->orderBy('id')
        ->get()
        ->map(fn (Transaction $record): array =>
            $record->getAttributes()
        )
        ->all();

    foreach ($this->quota->transactions()->get() as $transaction) {
        \App\Services\TransactionRelationsService::related($transaction);
    }

    $after = $this->quota->transactions()
        ->orderBy('id')
        ->get()
        ->map(fn (Transaction $record): array =>
            $record->getAttributes()
        )
        ->all();

    expect($after)->toBe($original);
});