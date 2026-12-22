<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionType;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Association::factory()->create();

    $this->event = Event::factory()->create([
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addDays(30),
        'end_date' => now()->addDays(31),
        'registration_deadline' => now()->addDays(20),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
    ]);

    $this->member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '15',
    ]);

    $this->registration = Registration::query()->create([
        'event_id' => $this->event->id,
        'member_id' => $this->member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'amount' => 25,
        'surcharge_amount' => 0,
    ]);
});

test('repetir una confirmacion conserva el cobro original', function () {
    $this->registration->confirm(
        'Transferencia',
        'Cobro original'
    );

    $original = $this->registration->fresh()->getAttributes();

    $this->travel(2)->days();

    $this->registration->confirm(
        'Efectivo',
        'Segundo intento'
    );

    expect($this->registration->fresh()->getAttributes())
        ->toBe($original)
        ->and(
            $this->registration->transactions()
                ->where('type', TransactionType::Ingreso->value)
                ->whereNull('parent_transaction_id')
                ->count()
        )->toBe(1);
});

test('dos instancias de una inscripcion no duplican el cobro', function () {
    $first = $this->registration->fresh();
    $second = $this->registration->fresh();

    $first->confirm('Transferencia', 'Primer cobro');
    $second->confirm('Efectivo', 'Segundo intento');

    expect($this->registration->fresh()->payment_method)
        ->toBe('Transferencia')
        ->and($this->registration->fresh()->notes)
        ->toBe('Primer cobro')
        ->and(
            $this->registration->transactions()
                ->whereNull('parent_transaction_id')
                ->count()
        )->toBe(1);
});

test('una inscripcion cancelada no se puede confirmar', function () {
    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    expect(fn () =>
        $this->registration->confirm('Transferencia')
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('una instancia desactualizada no puede confirmar una inscripcion cancelada', function () {
    $stale = $this->registration->fresh();

    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    expect(fn () =>
        $stale->confirm('Transferencia')
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('repetir la confirmacion de una inscripcion gratuita conserva sus datos', function () {
    $this->event->update([
        'base_price' => 0,
    ]);

    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    $this->registration = Registration::query()->create([
        'event_id' => $this->event->id,
        'member_id' => $this->member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);

    expect((float) $this->registration->total_amount)
        ->toBe(0.0);

    $this->registration->confirm(
        'Transferencia',
        'Confirmacion original'
    );

    $original = $this->registration->fresh()->getAttributes();

    $this->travel(2)->days();

    $this->registration->confirm(
        'Efectivo',
        'Segundo intento'
    );

    expect($this->registration->fresh()->getAttributes())
        ->toBe($original)
        ->and($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('no se puede confirmar una inscripcion con importe desactualizado', function () {
    $stale = $this->registration->fresh();

    // Simular una alteración externa de la base de datos.
    Registration::query()
        ->whereKey($this->registration->id)
        ->update([
            'amount' => 30,
        ]);

    expect(fn () =>
        $stale->confirm('Transferencia')
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('un fallo al generar el desglose contable revierte la confirmacion completa', function () {
    Transaction::creating(function (Transaction $transaction): void {
        if ($transaction->parent_transaction_id !== null) {
            throw new RuntimeException('Fallo contable simulado');
        }
    });

    expect(fn () =>
        $this->registration->confirm('Transferencia')
    )->toThrow(RuntimeException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and($this->registration->fresh()->paid_at)
        ->toBeNull()
        ->and($this->registration->transactions()->count())
        ->toBe(0);
});

test('una inscripcion confirmada no permite modificar sus datos historicos', function (
    string $field,
    mixed $value
) {
    $this->registration->confirm('Transferencia');

    $original = $this->registration->fresh()->getAttributes();

    expect(fn () =>
        $this->registration->update([
            $field => $value,
        ])
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->getAttributes())
        ->toBe($original);
})->with([
    'importe' => ['amount', 100],
    'recargo' => ['surcharge_amount', 10],
    'bonificacion' => ['discount_amount', 5],
    'metodo de pago' => ['payment_method', 'Efectivo'],
    'fecha de pago' => ['paid_at', '2025-01-01'],
    'numero de inscripcion' => ['registration_number', 'MODIFICADO'],
    'secuencia' => ['registration_sequence', 9999],
    'participante' => ['member_id', 999999],
    'evento' => ['event_id', 999999],
    'tipo de inscripcion' => [
        'registration_type',
        RegistrationType::NoSocio,
    ],
]);

test('una inscripcion confirmada no puede volver a pendiente', function () {
    $this->registration->confirm('Transferencia');

    expect(fn () =>
        $this->registration->update([
            'status' => RegistrationStatus::Pendiente,
        ])
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada)
        ->and(
            $this->registration->transactions()
                ->whereNull('parent_transaction_id')
                ->count()
        )->toBe(1);
});

test('una inscripcion cancelada no puede cambiar de estado directamente', function (
    RegistrationStatus $status
) {
    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    expect(fn () =>
        $this->registration->update([
            'status' => $status,
        ])
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
})->with([
    RegistrationStatus::Pendiente,
    RegistrationStatus::Confirmada,
]);

test('una inscripcion cancelada conserva su importe historico', function () {
    $this->registration->confirm('Transferencia');

    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    expect(fn () =>
        $this->registration->update([
            'amount' => 999,
        ])
    )->toThrow(ValidationException::class);

    expect((float) $this->registration->fresh()->amount)
        ->toBe(25.0);
});

test('las notas de una inscripcion cerrada se pueden modificar sin alterar la contabilidad', function (
    bool $cancelled
) {
    $this->registration->confirm(
        'Transferencia',
        'Notas originales'
    );

    if ($cancelled) {
        $this->registration->update([
            'status' => RegistrationStatus::Cancelada,
        ]);
    }

    $originalTransactions = $this->registration
        ->transactions()
        ->orderBy('id')
        ->get()
        ->map(fn (Transaction $transaction): array =>
            $transaction->getAttributes()
        )
        ->all();

    $this->registration->update([
        'notes' => 'Observaciones administrativas',
    ]);

    expect($this->registration->fresh()->notes)
        ->toBe('Observaciones administrativas')
        ->and(
            $this->registration
                ->transactions()
                ->orderBy('id')
                ->get()
                ->map(fn (Transaction $transaction): array =>
                    $transaction->getAttributes()
                )
                ->all()
        )->toBe($originalTransactions);
})->with([
    'confirmada' => [false],
    'cancelada' => [true],
]);

test('confirmar directamente una inscripcion genera su ingreso', function () {
    $this->registration->update([
        'status' => RegistrationStatus::Confirmada,
        'payment_method' => 'Transferencia',
    ]);

    $registration = $this->registration->fresh();

    expect($registration->status)
        ->toBe(RegistrationStatus::Confirmada)
        ->and($registration->paid_at)
        ->not->toBeNull();

    $income = $registration->transactions()
        ->where('type', TransactionType::Ingreso->value)
        ->whereNull('parent_transaction_id')
        ->sole();

    expect((float) $income->amount)
        ->toBe(25.0)
        ->and($income->payment_method)
        ->toBe('Transferencia');
});

test('una instancia desactualizada no puede modificar una inscripcion ya confirmada', function () {
    $stale = $this->registration->fresh();

    $this->registration->confirm('Transferencia');

    expect(fn () =>
        $stale->update([
            'amount' => 99,
        ])
    )->toThrow(ValidationException::class);

    expect((float) $this->registration->fresh()->amount)
        ->toBe(25.0)
        ->and($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada);
});

test('repetir una cancelacion no duplica las devoluciones', function () {
    $this->registration->confirm('Transferencia');

    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    $original = $this->registration->transactions()
        ->orderBy('id')
        ->get()
        ->map(fn (Transaction $transaction): array =>
            $transaction->getAttributes()
        )
        ->all();

    $this->registration->update([
        'status' => RegistrationStatus::Cancelada,
    ]);

    expect(
        $this->registration->transactions()
            ->orderBy('id')
            ->get()
            ->map(fn (Transaction $transaction): array =>
                $transaction->getAttributes()
            )
            ->all()
    )->toBe($original);

    expect(
        $this->registration->transactions()
            ->where('type', TransactionType::Gasto->value)
            ->whereNull('parent_transaction_id')
            ->count()
    )->toBe(1);
});

test('un fallo en el desglose de devolucion revierte la cancelacion individual', function () {
    $this->registration->confirm('Transferencia');

    $originalCount = $this->registration
        ->transactions()
        ->count();

    Transaction::creating(function (Transaction $transaction): void {
        if (
            $transaction->type === TransactionType::Gasto
            && $transaction->parent_transaction_id !== null
        ) {
            throw new RuntimeException(
                'Fallo simulado en el desglose de devolucion'
            );
        }
    });

    expect(fn () =>
        $this->registration->update([
            'status' => RegistrationStatus::Cancelada,
        ])
    )->toThrow(RuntimeException::class);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada)
        ->and($this->registration->transactions()->count())
        ->toBe($originalCount)
        ->and(
            $this->registration->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->count()
        )->toBe(0);
});

test('un fallo en una devolucion revierte la cancelacion completa del evento', function () {
    $this->registration->confirm('Transferencia');

    $secondMember = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '16',
    ]);

    $secondRegistration = Registration::query()->create([
        'event_id' => $this->event->id,
        'member_id' => $secondMember->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'amount' => 25,
        'surcharge_amount' => 0,
    ]);

    $secondRegistration->confirm('Efectivo');

    $originalTransactions = Transaction::query()
        ->orderBy('id')
        ->get()
        ->map(fn (Transaction $transaction): array =>
            $transaction->getAttributes()
        )
        ->all();

    $refundCount = 0;

    Transaction::creating(function (Transaction $transaction) use (&$refundCount): void {
        if (
            $transaction->type === TransactionType::Gasto
            && $transaction->parent_transaction_id === null
        ) {
            $refundCount++;

            if ($refundCount === 2) {
                throw new RuntimeException(
                    'Fallo simulado en la segunda devolucion'
                );
            }
        }
    });

    expect(fn () =>
        $this->event->update([
            'status' => EventStatus::Cancelado,
            'cancellation_reason' => 'Cancelacion de prueba',
        ])
    )->toThrow(RuntimeException::class);

    expect($refundCount)
        ->toBe(2)
        ->and($this->event->fresh()->status)
        ->toBe(EventStatus::Abierto)
        ->and($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada)
        ->and($secondRegistration->fresh()->status)
        ->toBe(RegistrationStatus::Confirmada);

    expect(
        Transaction::query()
            ->orderBy('id')
            ->get()
            ->map(fn (Transaction $transaction): array =>
                $transaction->getAttributes()
            )
            ->all()
    )->toBe($originalTransactions);
});

test('cancelar nuevamente un evento no duplica sus devoluciones', function () {
    $this->registration->confirm('Transferencia');

    $this->event->update([
        'status' => EventStatus::Cancelado,
        'cancellation_reason' => 'Cancelacion de prueba',
    ]);

    $originalCount = $this->registration
        ->transactions()
        ->count();

    $this->event->update([
        'status' => EventStatus::Cancelado,
    ]);

    expect($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($this->registration->transactions()->count())
        ->toBe($originalCount)
        ->and(
            $this->registration->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->whereNull('parent_transaction_id')
                ->count()
        )->toBe(1);
});

test('cancelar una inscripcion sin cobro no genera devoluciones', function (
    bool $confirmed
) {
    if ($confirmed) {
        $this->event->update([
            'base_price' => 0,
        ]);

        $this->registration->update([
            'status' => RegistrationStatus::Cancelada,
        ]);

        $this->registration = Registration::query()->create([
            'event_id' => $this->event->id,
            'member_id' => $this->member->id,
            'registration_type' => RegistrationType::Socio,
            'status' => RegistrationStatus::Pendiente,
        ]);

        expect((float) $this->registration->total_amount)
            ->toBe(0.0);

        $this->registration->confirm('Transferencia');
    }

    $this->event->update([
        'status' => EventStatus::Cancelado,
        'cancellation_reason' => 'Cancelacion de prueba',
    ]);

    expect($this->event->fresh()->status)
        ->toBe(EventStatus::Cancelado)
        ->and($this->registration->fresh()->status)
        ->toBe(RegistrationStatus::Cancelada)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
})->with([
    'pendiente' => [false],
    'gratuita confirmada' => [true],
]);
test('una inscripcion ordinaria utiliza las tarifas del evento y no los importes enviados', function () {
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '30',
    ]);

    $registration = Registration::query()->create([
        'event_id' => $this->event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'amount' => 0.01,
        'surcharge_amount' => 50,
        'discount_amount' => 25,
    ]);

    expect((float) $registration->amount)
        ->toBe(25.0)
        ->and((float) $registration->surcharge_amount)
        ->toBe(0.0)
        ->and((float) $registration->discount_amount)
        ->toBe(0.0)
        ->and((float) $registration->total_amount)
        ->toBe(25.0);
});

test('una inscripcion no se puede eliminar ni perder su historial contable', function (
    RegistrationStatus $status
) {
    if ($status !== RegistrationStatus::Pendiente) {
        $this->registration->confirm('Transferencia');
    }

    if ($status === RegistrationStatus::Cancelada) {
        $this->registration->update([
            'status' => RegistrationStatus::Cancelada,
        ]);
    }

    $originalCount = $this->registration
        ->transactions()
        ->count();

    expect(fn () =>
        $this->registration->delete()
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh())
        ->not->toBeNull()
        ->and($this->registration->fresh()->status)
        ->toBe($status)
        ->and($this->registration->transactions()->count())
        ->toBe($originalCount);
})->with([
    RegistrationStatus::Pendiente,
    RegistrationStatus::Confirmada,
    RegistrationStatus::Cancelada,
]);

test('una inscripcion ordinaria pendiente no permite modificar sus datos originales', function (
    string $field,
    mixed $value
) {
    $original = $this->registration->fresh()->getAttributes();

    expect(fn () =>
        $this->registration->update([
            $field => $value,
        ])
    )->toThrow(ValidationException::class);

    expect($this->registration->fresh()->getAttributes())
        ->toBe($original)
        ->and($this->registration->transactions()->count())
        ->toBe(0);
})->with([
    'importe' => ['amount', 100],
    'importe negativo' => ['amount', -10],
    'recargo' => ['surcharge_amount', 10],
    'bonificacion' => ['discount_amount', 5],
    'participante' => ['member_id', 999999],
    'evento' => ['event_id', 999999],
    'tipo de inscripcion' => [
        'registration_type',
        RegistrationType::NoSocio,
    ],
    'patrocinador' => ['sponsor_member_id', 999999],
    'numero de inscripcion' => ['registration_number', 'MANIPULADO'],
    'secuencia' => ['registration_sequence', 9999],
    'cantidad de venta' => ['member_quantity', 5],
]);

test('una inscripcion pendiente conserva su precio aunque cambien las tarifas del evento', function () {
    $this->event->update([
        'base_price' => 40,
    ]);

    $this->registration->update([
        'notes' => 'Observaciones administrativas',
    ]);

    expect((float) $this->registration->fresh()->total_amount)
        ->toBe(25.0);

    $this->registration->confirm('Transferencia');

    $income = $this->registration->transactions()
        ->where('type', TransactionType::Ingreso->value)
        ->whereNull('parent_transaction_id')
        ->sole();

    expect((float) $income->amount)
        ->toBe(25.0)
        ->and((float) $this->registration->fresh()->total_amount)
        ->toBe(25.0);
});

test('no se puede manipular la numeracion al crear una inscripcion', function () {
    $member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'member_number' => '31',
    ]);

    $event = $this->event->fresh();

    $expectedSequence = (int) $event->last_registration_sequence + 1;

    $expectedNumber = sprintf(
        '%s-%04d',
        $event->event_code,
        $expectedSequence
    );

    $registration = Registration::query()->create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'registration_sequence' => 9999,
        'registration_number' => 'NUMERO-MANIPULADO',
    ]);

    expect((int) $registration->registration_sequence)
        ->toBe($expectedSequence)
        ->and($registration->registration_number)
        ->toBe($expectedNumber)
        ->and((int) $event->fresh()->last_registration_sequence)
        ->toBe($expectedSequence);
});

test('una inscripcion pendiente permite modificar notas y metodo de pago', function () {
    $this->registration->update([
        'notes' => 'Pago previsto en efectivo',
        'payment_method' => 'Efectivo',
    ]);

    $registration = $this->registration->fresh();

    expect($registration->notes)
        ->toBe('Pago previsto en efectivo')
        ->and($registration->payment_method)
        ->toBe('Efectivo')
        ->and($registration->status)
        ->toBe(RegistrationStatus::Pendiente)
        ->and((float) $registration->total_amount)
        ->toBe(25.0)
        ->and($registration->transactions()->count())
        ->toBe(0);
});
