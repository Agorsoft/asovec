<?php

use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Association::factory()->create();

    $this->actingAs(User::factory()->create([
        'is_admin' => true,
    ]));
});

function deletionAuditQuota(Member $member): Quota
{
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'period_reference_date' => null,
        'align_period_start' => false,
    ]);

    return Quota::create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfMonth(),
        'period_end' => now()->endOfMonth(),
        'due_date' => now()->addMonth(),
        'amount' => 60,
        'status' => QuotaStatus::Pendiente,
    ]);
}

function deletionAuditRegistration(): Registration
{
    $event = Event::factory()->create([
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 25,
        'member_discount' => 0,
        'companion_discount' => 0,
        'companion_surcharge' => 0,
        'non_member_surcharge' => 0,
    ]);

    $member = Member::create([
        'first_name' => 'Persona',
        'last_name' => 'Prueba',
        'member_type' => MemberType::NoSocio,
    ]);

    return Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::NoSocio,
    ]);
}

function deletionAuditTransaction(array $attributes = []): Transaction
{
    return Transaction::create(array_merge([
        'type' => TransactionType::Ingreso,
        'source_type' => TransactionSourceType::Manual,
        'amount' => 25,
        'date' => now()->toDateString(),
        'description' => 'Movimiento de prueba',
        'payment_method' => 'Transferencia',
    ], $attributes));
}

test('las pruebas utilizan una base de datos aislada con claves foraneas activas', function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');

    $result = DB::selectOne('PRAGMA foreign_keys');

    expect((int) $result->foreign_keys)->toBe(1);
});

test('un socio con cuotas no puede eliminarse', function () {
    $member = Member::factory()->create();

    $quota = deletionAuditQuota($member);

    expect(MemberResource::canDelete($member))->toBeFalse();

    expect(fn () => $member->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('members')
        ->where('id', $member->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('members', [
        'id' => $member->id,
    ]);

    $this->assertDatabaseHas('quotas', [
        'id' => $quota->id,
        'member_id' => $member->id,
    ]);
});

test('una cuota cancelada sigue protegiendo al socio', function () {
    $member = Member::factory()->create();

    $quota = deletionAuditQuota($member);

    $quota->update([
        'status' => QuotaStatus::Cancelada,
    ]);

    expect(MemberResource::canDelete($member))->toBeFalse();

    expect(fn () => $member->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('members')
        ->where('id', $member->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('quotas', [
        'id' => $quota->id,
        'status' => QuotaStatus::Cancelada->value,
        'member_id' => $member->id,
    ]);
});

test('un participante con inscripciones no puede eliminarse', function () {
    $registration = deletionAuditRegistration();

    $member = $registration->member;

    expect(MemberResource::canDelete($member))->toBeFalse();

    expect(fn () => $member->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('members')
        ->where('id', $member->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('registrations', [
        'id' => $registration->id,
        'member_id' => $member->id,
    ]);
});

test('un patrocinador con inscripciones relacionadas no puede eliminarse', function () {
    $registration = deletionAuditRegistration();

    $sponsor = Member::factory()->create();

    // Preparamos la relación histórica directamente para aislar
    // la prueba de las reglas de creación de acompañantes.
    DB::table('registrations')
        ->where('id', $registration->id)
        ->update([
            'sponsor_member_id' => $sponsor->id,
            'registration_type' => RegistrationType::Acompanante->value,
        ]);

    expect(MemberResource::canDelete($sponsor))->toBeFalse();

    expect(fn () => $sponsor->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('members')
        ->where('id', $sponsor->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('registrations', [
        'id' => $registration->id,
        'sponsor_member_id' => $sponsor->id,
    ]);
});

test('un evento con inscripciones no puede eliminarse', function () {
    $registration = deletionAuditRegistration();

    $event = $registration->event;

    expect(EventResource::canDelete($event))->toBeFalse();

    expect(fn () => $event->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('events')
        ->where('id', $event->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('registrations', [
        'id' => $registration->id,
        'event_id' => $event->id,
    ]);
});


test('una inscripcion cancelada sigue protegiendo al evento y al participante', function () {
    $registration = deletionAuditRegistration()->refresh();

    $member = $registration->member;
    $event = $registration->event;

    $registration->update([
        'status' => \App\Enums\RegistrationStatus::Cancelada,
    ]);

    $registration->refresh();

    expect($registration->status)
        ->toBe(\App\Enums\RegistrationStatus::Cancelada);

    expect(MemberResource::canDelete($member))->toBeFalse()
        ->and(EventResource::canDelete($event))->toBeFalse();

    expect(fn () => $member->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => $event->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('members')
        ->where('id', $member->id)
        ->delete())
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('events')
        ->where('id', $event->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('registrations', [
        'id' => $registration->id,
        'status' => \App\Enums\RegistrationStatus::Cancelada->value,
        'member_id' => $member->id,
        'event_id' => $event->id,
    ]);
});


test('una transaccion principal con partidas no puede eliminarse', function () {
    $parent = deletionAuditTransaction();

    $child = deletionAuditTransaction([
        'parent_transaction_id' => $parent->id,
    ]);

    expect(TransactionResource::canDelete($parent))->toBeFalse();

    expect(fn () => $parent->delete())
        ->toThrow(ValidationException::class);

    expect(fn () => DB::table('transactions')
        ->where('id', $parent->id)
        ->delete())
        ->toThrow(QueryException::class);

    $this->assertDatabaseHas('transactions', [
        'id' => $parent->id,
    ]);

    $this->assertDatabaseHas('transactions', [
        'id' => $child->id,
        'parent_transaction_id' => $parent->id,
    ]);
});

test('una partida secundaria no puede eliminarse mediante el modelo', function () {
    $parent = deletionAuditTransaction();

    $child = deletionAuditTransaction([
        'parent_transaction_id' => $parent->id,
    ]);

    expect(TransactionResource::canDelete($child))->toBeFalse();

    expect(fn () => $child->delete())
        ->toThrow(ValidationException::class);

    $this->assertDatabaseHas('transactions', [
        'id' => $child->id,
        'parent_transaction_id' => $parent->id,
    ]);
});

test('un movimiento automatico no puede eliminarse mediante el modelo', function () {
    $transaction = deletionAuditTransaction([
        'source_type' => TransactionSourceType::Cuota,
    ]);

    expect(TransactionResource::canDelete($transaction))->toBeFalse();

    expect(fn () => $transaction->delete())
        ->toThrow(ValidationException::class);

    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
    ]);
});

test('una persona sin historial puede eliminarse mediante el modelo', function () {
    $member = Member::factory()->create();

    expect($member->hasProtectedHistory())->toBeFalse();

    expect($member->delete())->toBeTrue();

    $this->assertDatabaseMissing('members', [
        'id' => $member->id,
    ]);
});

test('un evento sin inscripciones puede eliminarse', function () {
    $event = Event::factory()->create();

    expect(EventResource::canDelete($event))->toBeTrue();

    expect($event->delete())->toBeTrue();

    $this->assertDatabaseMissing('events', [
        'id' => $event->id,
    ]);
});

test('una transaccion manual independiente puede eliminarse', function () {
    $transaction = deletionAuditTransaction();

    expect(TransactionResource::canDelete($transaction))->toBeTrue();

    expect($transaction->delete())->toBeTrue();

    $this->assertDatabaseMissing('transactions', [
        'id' => $transaction->id,
    ]);
});

test('las eliminaciones masivas de registros contables no estan autorizadas', function () {
    expect(MemberResource::canDeleteAny())->toBeFalse()
        ->and(EventResource::canDeleteAny())->toBeFalse()
        ->and(TransactionResource::canDeleteAny())->toBeFalse();
});

test('una cuota pendiente o vencida con movimientos no puede eliminarse', function (
    \App\Enums\QuotaStatus $status
) {
    $member = \App\Models\Member::factory()->create();

    $quota = deletionAuditQuota($member);

    $quota->update([
        'status' => $status,
    ]);

    $transaction = $quota->transactions()->create([
        'type' => \App\Enums\TransactionType::Ingreso,
        'source_type' => \App\Enums\TransactionSourceType::Cuota,
        'amount' => $quota->amount,
        'date' => now()->toDateString(),
        'description' => 'Movimiento histórico de prueba',
        'payment_method' => 'Transferencia',
    ]);

    expect(fn () => $quota->delete())
        ->toThrow(
            \Illuminate\Validation\ValidationException::class,
            'No se puede eliminar una cuota con movimientos económicos asociados.'
        );

    $this->assertDatabaseHas('quotas', [
        'id' => $quota->id,
        'status' => $status->value,
    ]);

    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
        'reference_id' => $quota->id,
        'reference_type' => \App\Models\Quota::class,
    ]);
})->with([
    'pendiente' => [\App\Enums\QuotaStatus::Pendiente],
    'vencida' => [\App\Enums\QuotaStatus::Vencida],
]);

test('una cuota pendiente sin movimientos puede eliminarse mediante el modelo', function () {
    $member = \App\Models\Member::factory()->create();

    $quota = deletionAuditQuota($member);

    $id = $quota->id;

    expect($quota->transactions()->exists())->toBeFalse()
        ->and($quota->delete())->toBeTrue();

    $this->assertDatabaseMissing('quotas', [
        'id' => $id,
    ]);
});

test('una instancia desactualizada no permite eliminar una cuota que ha sido pagada', function () {
    $member = \App\Models\Member::factory()->create();

    $quota = deletionAuditQuota($member);

    $stale = \App\Models\Quota::findOrFail($quota->id);

    $quota->markAsPaid('Transferencia');

    expect($stale->status)
        ->toBe(\App\Enums\QuotaStatus::Pendiente);

    expect(fn () => $stale->delete())
        ->toThrow(
            \Illuminate\Validation\ValidationException::class,
            'No se pueden eliminar cuotas con estado Pagada o Cancelada.'
        );

    $this->assertDatabaseHas('quotas', [
        'id' => $quota->id,
        'status' => \App\Enums\QuotaStatus::Pagada->value,
    ]);

    expect($quota->transactions()->count())->toBe(1);
});

test('una instancia desactualizada no permite eliminar una cuota cancelada', function () {
    $member = \App\Models\Member::factory()->create();

    $quota = deletionAuditQuota($member);

    $stale = \App\Models\Quota::findOrFail($quota->id);

    $quota->update([
        'status' => \App\Enums\QuotaStatus::Cancelada,
    ]);

    expect($stale->status)
        ->toBe(\App\Enums\QuotaStatus::Pendiente);

    expect(fn () => $stale->delete())
        ->toThrow(
            \Illuminate\Validation\ValidationException::class,
            'No se pueden eliminar cuotas con estado Pagada o Cancelada.'
        );

    $this->assertDatabaseHas('quotas', [
        'id' => $quota->id,
        'status' => \App\Enums\QuotaStatus::Cancelada->value,
    ]);

    expect($quota->transactions()->exists())->toBeFalse();
});
