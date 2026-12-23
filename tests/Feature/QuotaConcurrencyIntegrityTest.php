<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->association = Association::factory()->create([
        'last_member_number' => 224,
        'last_receipt_number' => 64,
        'receipt_number_mask' => '{Y:2}-{N:4}',
    ]);
});

function quotaConcurrencyAuditCreate(): Quota
{
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
    ]);

    $quotaType = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'align_period_start' => false,
        'period_reference_date' => null,
        'default_amount' => 60,
    ]);

    return Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $quotaType->id,
        'period_start' => now()->startOfMonth()->toDateString(),
        'period_end' => now()->endOfMonth()->toDateString(),
        'due_date' => now()->endOfMonth()->toDateString(),
        'amount' => 60,
        'status' => QuotaStatus::Pendiente,
    ])->refresh();
}

test('no se puede cobrar una cuota con datos economicos desactualizados', function (
    string $method,
    string $field
) {
    $quota = quotaConcurrencyAuditCreate();

    $stale = Quota::findOrFail($quota->id);

    $value = match ($field) {
        'amount' => 75,
        'due_date' => now()->addMonth()->toDateString(),
    };

    if ($field === 'amount') {
        $quota->quotaType()->firstOrFail()->update([
            'default_amount' => $value,
        ]);
    } else {
        $quota->update([
            $field => $value,
        ]);
    }

    expect(function () use ($stale, $method) {
        if ($method === 'markAsPaid') {
            $stale->markAsPaid('Transferencia');

            return;
        }

        $stale->update([
            'status' => QuotaStatus::Pagada,
            'payment_method' => 'Transferencia',
        ]);
    })->toThrow(
        ValidationException::class,
        'Los datos económicos de la cuota han cambiado. Recarga la página antes de continuar.'
    );

    expect($quota->refresh()->status)
        ->toBe(QuotaStatus::Pendiente)
        ->and($quota->receipt_number)->toBeNull()
        ->and($quota->transactions()->count())->toBe(0)
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(64)
        ->and($this->association->last_member_number)
        ->toBe(224);
})->with([
    'importe mediante markAsPaid' => [
        'markAsPaid',
        'amount',
    ],
    'importe mediante update' => [
        'update',
        'amount',
    ],
    'vencimiento mediante markAsPaid' => [
        'markAsPaid',
        'due_date',
    ],
    'vencimiento mediante update' => [
        'update',
        'due_date',
    ],
]);

test('recargar la cuota permite cobrar el importe actualizado', function () {
    $quota = quotaConcurrencyAuditCreate();

    $stale = Quota::findOrFail($quota->id);

    $quota->quotaType()->firstOrFail()->update([
        'default_amount' => 75,
    ]);

    $stale->refresh();

    $stale->markAsPaid('Transferencia');

    $income = $stale->transactions()
        ->where('type', TransactionType::Ingreso->value)
        ->sole();

    expect($stale->status)
        ->toBe(QuotaStatus::Pagada)
        ->and((string) $stale->amount)->toBe('75.00')
        ->and((string) $income->amount)->toBe('75.00')
        ->and($income->receipt_number)
        ->toBe($stale->receipt_number)
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(65);
});

test('modificar solamente las notas no impide un cobro valido', function () {
    $quota = quotaConcurrencyAuditCreate();

    $stale = Quota::findOrFail($quota->id);

    $quota->update([
        'notes' => 'Nota incorporada por otro usuario',
    ]);

    $stale->markAsPaid('Transferencia');

    expect($stale->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($stale->notes)
        ->toBe('Nota incorporada por otro usuario')
        ->and($stale->transactions()->count())
        ->toBe(1);
});

test('una cuota desactualizada no puede cancelarse sin recargar', function () {
    $quota = quotaConcurrencyAuditCreate();

    $stale = Quota::findOrFail($quota->id);

    $quota->quotaType()->firstOrFail()->update([
        'default_amount' => 75,
    ]);

    expect(fn () => $stale->update([
        'status' => QuotaStatus::Cancelada,
    ]))->toThrow(
        ValidationException::class,
        'Los datos económicos de la cuota han cambiado. Recarga la página antes de continuar.'
    );

    expect($quota->refresh()->status)
        ->toBe(QuotaStatus::Pendiente)
        ->and((string) $quota->amount)->toBe('75.00')
        ->and($quota->transactions()->count())->toBe(0);

    $stale->refresh();

    $stale->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($stale->refresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($stale->transactions()->count())
        ->toBe(0);
});

function quotaConcurrencyAuditSecondQuota(
    Quota $first,
    bool $future = false
): Quota {
    return Quota::create([
        'member_id' => $first->member_id,
        'quota_type_id' => $first->quota_type_id,
        'period_start' => $future
            ? now()->addMonthNoOverflow()
                ->startOfMonth()->toDateString()
            : now()->startOfMonth()
                ->subDay()->toDateString(),
        'period_end' => $future
            ? now()->addMonthNoOverflow()
                ->endOfMonth()->toDateString()
            : now()->endOfMonth()->toDateString(),
        'due_date' => now()->addMonthNoOverflow()
            ->endOfMonth()->toDateString(),
        'amount' => 75,
        'status' => QuotaStatus::Pendiente,
    ])->refresh();
}

test('pagar dos cuotas del mismo socio no consume dos numeros de socio', function () {
    $first = quotaConcurrencyAuditCreate();

    $second = quotaConcurrencyAuditSecondQuota($first);

    $first->markAsPaid('Transferencia');

    $member = $first->member()->firstOrFail();

    expect($member->status)
        ->toBe(MemberStatus::Activo)
        ->and($member->member_number)
        ->toBe('225');

    $second->markAsPaid('Transferencia');

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Activo)
        ->and($member->member_number)
        ->toBe('225')
        ->and($this->association->refresh()->last_member_number)
        ->toBe(225)
        ->and($this->association->last_receipt_number)
        ->toBe(66)
        ->and($first->transactions()->count())
        ->toBe(1)
        ->and($second->transactions()->count())
        ->toBe(1)
        ->and($first->receipt_number)
        ->not->toBe($second->receipt_number);
});

test('cancelar una cuota conserva al socio activo mientras tenga otra cobertura vigente', function () {
    $first = quotaConcurrencyAuditCreate();

    $second = quotaConcurrencyAuditSecondQuota($first);

    $first->markAsPaid('Transferencia');
    $second->markAsPaid('Transferencia');

    $member = $first->member()->firstOrFail();

    $first->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Activo)
        ->and($second->refresh()->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($first->transactions()->count())
        ->toBe(2);

    $second->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($member->member_number)
        ->toBe('225')
        ->and($second->transactions()->count())
        ->toBe(2)
        ->and($this->association->refresh()->last_member_number)
        ->toBe(225)
        ->and($this->association->last_receipt_number)
        ->toBe(66);
});

test('una cuota futura pagada no sustituye la cobertura vigente cancelada', function () {
    $first = quotaConcurrencyAuditCreate();

    $future = quotaConcurrencyAuditSecondQuota(
        $first,
        future: true
    );

    $first->markAsPaid('Transferencia');
    $future->markAsPaid('Transferencia');

    $member = $first->member()->firstOrFail();

    expect($member->status)
        ->toBe(MemberStatus::Activo);

    $first->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($future->refresh()->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($member->member_number)
        ->toBe('225')
        ->and($first->transactions()->count())
        ->toBe(2)
        ->and($future->transactions()->count())
        ->toBe(1);
});

test('la sincronizacion utiliza el estado actual del socio y no una relacion antigua', function () {
    $first = quotaConcurrencyAuditCreate();

    $second = quotaConcurrencyAuditSecondQuota($first);

    $oldMember = $second->member()->firstOrFail();

    expect($oldMember->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($oldMember->member_number)
        ->toBeNull();

    $first->markAsPaid('Transferencia');

    $second->setRelation('member', $oldMember);

    $second->update([
        'status' => QuotaStatus::Pagada,
        'payment_method' => 'Transferencia',
    ]);

    $member = $second->member()->firstOrFail();

    expect($member->status)
        ->toBe(MemberStatus::Activo)
        ->and($member->member_number)
        ->toBe('225')
        ->and($this->association->refresh()->last_member_number)
        ->toBe(225)
        ->and($this->association->last_receipt_number)
        ->toBe(66);
});

test('un fallo al crear una cuota pagada revierte tambien sus contadores', function () {
    $first = quotaConcurrencyAuditCreate();

    $member = $first->member()->firstOrFail();

    $joinedAtBefore = $member->getRawOriginal('joined_at');

    Transaction::creating(
        function (Transaction $transaction): void {
            if (
                $transaction->type === TransactionType::Ingreso
                && $transaction->reference_type === Quota::class
            ) {
                throw new RuntimeException(
                    'Fallo simulado al crear el ingreso'
                );
            }
        }
    );

    expect(fn () => Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $first->quota_type_id,
        'period_start' => now()->startOfMonth()
            ->subDay()->toDateString(),
        'period_end' => now()->endOfMonth()
            ->toDateString(),
        'due_date' => now()->endOfMonth()
            ->toDateString(),
        'amount' => 75,
        'status' => QuotaStatus::Pagada,
        'paid_at' => now(),
        'payment_method' => 'Transferencia',
    ]))->toThrow(
        RuntimeException::class,
        'Fallo simulado al crear el ingreso'
    );

    expect(Quota::query()
        ->where('member_id', $member->id)
        ->count())
        ->toBe(1)
        ->and($first->refresh()->status)
        ->toBe(QuotaStatus::Pendiente)
        ->and($member->refresh()->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($member->member_number)
        ->toBeNull()
        ->and($member->getRawOriginal('joined_at'))
        ->toBe($joinedAtBefore)
        ->and($this->association->refresh()->last_member_number)
        ->toBe(224)
        ->and($this->association->last_receipt_number)
        ->toBe(64)
        ->and(Transaction::query()->count())
        ->toBe(0);
});

test('una baja desactualizada no puede sobrescribir la activacion por cobro', function () {
    $quota = quotaConcurrencyAuditCreate();

    $staleMember = $quota->member()->firstOrFail();

    expect($staleMember->status)
        ->toBe(MemberStatus::Pendiente);

    $quota->markAsPaid('Transferencia');

    expect(fn () => $staleMember->update([
        'status' => MemberStatus::Baja,
    ]))->toThrow(
        ValidationException::class,
        'El estado del socio ha cambiado. Recarga la página antes de continuar.'
    );

    expect($staleMember->refresh()->status)
        ->toBe(MemberStatus::Activo)
        ->and($quota->refresh()->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($quota->transactions()->count())
        ->toBe(1);
});

test('la baja de un socio pendiente conserva las reglas de cancelacion existentes', function () {
    $first = quotaConcurrencyAuditCreate();

    $second = quotaConcurrencyAuditSecondQuota($first);

    $second->update([
        'status' => QuotaStatus::Vencida,
    ]);

    $member = $first->member()->firstOrFail();

    $member->update([
        'status' => MemberStatus::Baja,
    ]);

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Baja)
        ->and($first->refresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($second->refresh()->status)
        ->toBe(QuotaStatus::Vencida)
        ->and($first->transactions()->count())
        ->toBe(0)
        ->and($second->transactions()->count())
        ->toBe(0)
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(64);
});

test('una baja con movimientos en una cuota pendiente se revierte completamente', function () {
    $first = quotaConcurrencyAuditCreate();

    $second = quotaConcurrencyAuditSecondQuota($first);

    $member = $first->member()->firstOrFail();

    $transaction = $second->transactions()->create([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Cuota,
        'amount' => 75,
        'date' => now()->toDateString(),
        'description' => 'Movimiento histórico anómalo de prueba',
        'payment_method' => 'Transferencia',
    ]);

    expect(fn () => $member->update([
        'status' => MemberStatus::Baja,
    ]))->toThrow(
        ValidationException::class,
        'No se puede dar de baja al socio porque tiene cuotas pendientes con movimientos económicos asociados.'
    );

    expect($member->refresh()->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($first->refresh()->status)
        ->toBe(QuotaStatus::Pendiente)
        ->and($second->refresh()->status)
        ->toBe(QuotaStatus::Pendiente)
        ->and($second->transactions()->count())
        ->toBe(1)
        ->and($this->association->refresh()->last_receipt_number)
        ->toBe(64);

    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
        'reference_id' => $second->id,
    ]);
});

test('la baja automatica no afecta a un candidato que ya ha pagado', function () {
    $quota = quotaConcurrencyAuditCreate();

    $quota->update([
        'due_date' => now()->subDay()->toDateString(),
    ]);

    $candidate = $quota->member()->firstOrFail();

    $quota->markAsPaid('Transferencia');

    expect($candidate->applyOverdueBaja(
        now()->toDateString()
    ))->toBeFalse();

    expect($candidate->refresh()->status)
        ->toBe(MemberStatus::Activo)
        ->and($quota->refresh()->status)
        ->toBe(QuotaStatus::Pagada)
        ->and($quota->transactions()->count())
        ->toBe(1);
});

test('la baja automatica comprueba nuevamente la fecha de vencimiento', function () {
    $quota = quotaConcurrencyAuditCreate();

    $quota->update([
        'due_date' => now()->subDay()->toDateString(),
    ]);

    $candidate = $quota->member()->firstOrFail();

    $quota->update([
        'due_date' => now()->addDay()->toDateString(),
    ]);

    expect($candidate->applyOverdueBaja(
        now()->toDateString()
    ))->toBeFalse();

    expect($candidate->refresh()->status)
        ->toBe(MemberStatus::Pendiente)
        ->and($quota->refresh()->status)
        ->toBe(QuotaStatus::Pendiente);

    $quota->update([
        'due_date' => now()->subDay()->toDateString(),
    ]);

    expect($candidate->applyOverdueBaja(
        now()->toDateString()
    ))->toBeTrue();

    expect($candidate->refresh()->status)
        ->toBe(MemberStatus::Baja)
        ->and($quota->refresh()->status)
        ->toBe(QuotaStatus::Cancelada)
        ->and($quota->transactions()->count())
        ->toBe(0);
});

test('el comando de sincronizacion recupera el contador sin permitir retrocesos', function () {
    $quota = quotaConcurrencyAuditCreate();

    $member = $quota->member()->firstOrFail();

    $member->update([
        'member_number' => '270',
    ]);

    $this->artisan('members:sync-last-number')
        ->assertSuccessful();

    expect($this->association->refresh()->last_member_number)
        ->toBe(270);

    Association::syncLastMemberNumber('300');

    $this->artisan('members:sync-last-number')
        ->assertSuccessful();

    expect($this->association->refresh()->last_member_number)
        ->toBe(300)
        ->and($this->association->last_receipt_number)
        ->toBe(64);
});
