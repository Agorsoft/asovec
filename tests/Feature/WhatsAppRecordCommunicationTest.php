<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\UserType;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\RegistrationsRelationManager as EventRegistrationsRelationManager;
use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\QuotasRelationManager;
use App\Filament\Resources\Members\RelationManagers\RegistrationsRelationManager as MemberRegistrationsRelationManager;
use App\Filament\Resources\Quotas\Pages\ListQuotas;
use App\Filament\Resources\Quotas\Pages\ViewQuota;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Registrations\Pages\ViewRegistration;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\Transaction;
use App\Models\User;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use App\Services\WhatsAppRecordCommunication;
use Carbon\Carbon;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
    $this->association = Association::factory()->create([
        'timezone' => 'Europe/Madrid',
        'payment_methods' => [PaymentMethod::Efectivo],
    ]);
    $this->administrator = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->administrator);
    $this->member = Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Activo,
        'phone' => '612 345 678',
        'whatsapp_opt_in' => true,
    ]);
    Http::fake();
});

function whatsAppContextQuota(Member $member): Quota
{
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'default_amount' => '25.50',
        'refund_days' => 5,
    ]);

    return Quota::createAtCurrentTariff([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-31',
        'due_date' => '2026-12-28',
        'amount' => '25.50',
        'status' => QuotaStatus::Pendiente,
    ])->refresh();
}

function whatsAppContextRegistration(Member $member, bool $invitation = false): Registration
{
    $event = Event::factory()->create([
        'name' => 'Cena de prueba',
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => '20.00',
        'member_discount' => '0.00',
        'companion_discount' => '0.00',
        'max_companions_per_member' => 1,
    ]);

    return Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
        'is_invitation' => $invitation,
    ])->refresh();
}

test('la cuota prepara el aviso o el justificante de participante según su estado', function (QuotaStatus $status, string $text, string $documentType) {
    $quota = whatsAppContextQuota($this->member);

    if (in_array($status, [QuotaStatus::Pagada, QuotaStatus::Cancelada], true)) {
        $quota->markAsPaid('Efectivo');
    }

    if ($status === QuotaStatus::Cancelada) {
        $quota->update(['status' => $status]);
    } elseif ($status === QuotaStatus::Vencida) {
        DB::table('quotas')->where('id', $quota->id)->update(['status' => $status->value, 'due_date' => '2026-12-22']);
    }

    $context = WhatsAppRecordCommunication::context($this->administrator, $quota->fresh());

    expect($context['message'])->toContain($text)
        ->and($context['phone'])->toBe('34612345678')
        ->and($context['document']['type'])->toBe($documentType)
        ->and($context['message'])->not->toContain($context['document']['url']);
})->with([
    'pendiente' => [QuotaStatus::Pendiente, '25,50 €', 'pending_notice'],
    'vencida' => [QuotaStatus::Vencida, '22/12/2026', 'pending_notice'],
    'pagada' => [QuotaStatus::Pagada, 'Hemos registrado el pago', 'member'],
    'devuelta' => [QuotaStatus::Cancelada, 'Se ha registrado la devolución', 'refund_member'],
]);

test('una cuota cancelada sin cobro no anuncia una devolución ni ofrece recibo', function () {
    $quota = whatsAppContextQuota($this->member);
    $quota->update(['status' => QuotaStatus::Cancelada]);

    $context = WhatsAppRecordCommunication::context($this->administrator, $quota->fresh());

    expect($context['message'])->toContain('ha sido cancelada')
        ->and($context['message'])->not->toContain('devolución')
        ->and($context['document'])->toBeNull();
});

test('la inscripción distingue pendiente, confirmada e invitación sin inventar cobros', function (bool $invitation, bool $confirmed) {
    $registration = whatsAppContextRegistration($this->member, $invitation);

    if ($confirmed) {
        $registration->confirm($invitation ? null : 'Efectivo');
    }

    $context = WhatsAppRecordCommunication::context($this->administrator, $registration->fresh());

    expect($context['message'])->toContain('CENA DE PRUEBA')
        ->and($context['message'])->toContain($confirmed ? 'está confirmada' : 'pendiente de confirmación')
        ->and($context['document']['type'] ?? null)->toBe($confirmed ? 'member' : null);

    if ($invitation && $confirmed) {
        expect($context['message'])->toContain('invitación gratuita')
            ->and($context['message'])->not->toContain('pago registrado')
            ->and($registration->transactions()->count())->toBe(0);
    }
})->with([
    'pendiente' => [false, false],
    'confirmada' => [false, true],
    'invitación pendiente' => [true, false],
    'invitación confirmada' => [true, true],
]);

test('la cancelación de una inscripción por invitación no anuncia una devolución', function () {
    $registration = whatsAppContextRegistration($this->member, true);
    $registration->confirm(null);
    $registration->refresh()->update(['status' => RegistrationStatus::Cancelada]);

    $context = WhatsAppRecordCommunication::context($this->administrator, $registration->fresh());

    expect($context['message'])->toContain('ha sido cancelada')
        ->and($context['message'])->not->toContain('devolución')
        ->and($context['document'])->toBeNull()
        ->and($registration->transactions()->count())->toBe(0);
});

test('la ficha prepara un mensaje contextual sin modificar el registro ni la contabilidad', function (string $kind, string $page) {
    $record = $kind === 'quota' ? whatsAppContextQuota($this->member) : whatsAppContextRegistration($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $record->fresh());
    $original = $record->fresh()->getAttributes();
    $transactions = Transaction::query()->count();

    Livewire::test($page, ['record' => $record->id])
        ->assertActionVisible('sendWhatsApp')
        ->mountAction('sendWhatsApp')
        ->assertSchemaStateSet([
            'recipient_phone' => '34612345678',
            'context_snapshot' => $context['fingerprint'],
            'message' => $context['message'],
        ])
        ->fillForm([
            'recipient_phone' => '34612345678',
            'context_snapshot' => $context['fingerprint'],
            'message' => 'Mensaje revisado',
        ])
        ->callMountedAction()
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado');

    expect($record->fresh()->getAttributes())->toBe($original)
        ->and(Transaction::query()->count())->toBe($transactions);
    Http::assertNothingSent();
})->with([
    'cuota' => ['quota', ViewQuota::class],
    'inscripción' => ['registration', ViewRegistration::class],
]);

test('WhatsApp se ofrece en los listados y relaciones sin sustituir el destinatario', function (string $kind, string $component, ?string $owner) {
    $record = $kind === 'quota' ? whatsAppContextQuota($this->member) : whatsAppContextRegistration($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $record->fresh());
    $parameters = match ($owner) {
        'member' => ['ownerRecord' => $this->member, 'pageClass' => ViewMember::class],
        'event' => ['ownerRecord' => $record->event, 'pageClass' => ViewEvent::class],
        default => [],
    };
    $action = TestAction::make('sendWhatsApp')->table($record);

    Livewire::test($component, $parameters)
        ->assertCanSeeTableRecords([$record])
        ->assertActionVisible($action)
        ->callAction($action, data: [
            'recipient_phone' => '34612345678',
            'context_snapshot' => $context['fingerprint'],
            'message' => 'Prueba',
        ])
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado');
    Http::assertNothingSent();
})->with([
    'listado cuotas' => ['quota', ListQuotas::class, null],
    'listado inscripciones' => ['registration', ListRegistrations::class, null],
    'cuotas del socio' => ['quota', QuotasRelationManager::class, 'member'],
    'inscripciones del socio' => ['registration', MemberRegistrationsRelationManager::class, 'member'],
    'inscripciones del evento' => ['registration', EventRegistrationsRelationManager::class, 'event'],
]);

test('el borrador contextual se invalida si cambia el registro desde la preparación o antes de abrir', function () {
    $quota = whatsAppContextQuota($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $quota->fresh());
    $prepared = WhatsAppOpenTicket::issueForRecord($this->administrator, $quota, $context['fingerprint'], $context['phone'], 'Recordatorio', 'sesion');
    expect($prepared)->not->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->administrator, $prepared['ticket'], 'sesion'))->toBe('https://wa.me/34612345678?text=Recordatorio');

    $quota->markAsPaid('Efectivo');

    expect(WhatsAppOpenTicket::issueForRecord($this->administrator, $quota, $context['fingerprint'], $context['phone'], 'Recordatorio', 'sesion'))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->administrator, $prepared['ticket'], 'sesion'))->toBeNull();
});

test('la revocación del permiso del módulo invalida el enlace contextual aunque siga permitido el WhatsApp individual', function (string $kind, string $permission) {
    $record = $kind === 'quota' ? whatsAppContextQuota($this->member) : whatsAppContextRegistration($this->member);
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);

    expect(WhatsAppRecordCommunication::context($user, $record->fresh()))->toBeNull()
        ->and(WhatsAppCommunication::canAccess($user))->toBeTrue();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION, $permission]]]);
    $context = WhatsAppRecordCommunication::context($user, $record->fresh());
    $prepared = WhatsAppOpenTicket::issueForRecord($user, $record, $context['fingerprint'], $context['phone'], 'Prueba', 'sesion');
    expect($prepared)->not->toBeNull();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);
    expect(WhatsAppOpenTicket::resolve($user, $prepared['ticket'], 'sesion'))->toBeNull();
})->with([
    'cuotas' => ['quota', 'quotas.view'],
    'inscripciones' => ['registration', 'registrations.view'],
]);

test('el contexto no permite enviar a otro teléfono ni después de revocar el consentimiento', function () {
    $quota = whatsAppContextQuota($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $quota->fresh());
    expect(WhatsAppOpenTicket::issueForRecord($this->administrator, $quota, $context['fingerprint'], '34699111222', 'Prueba', 'sesion'))->toBeNull();

    $prepared = WhatsAppOpenTicket::issueForRecord($this->administrator, $quota, $context['fingerprint'], $context['phone'], 'Prueba', 'sesion');
    expect($prepared)->not->toBeNull();

    $this->member->update(['whatsapp_opt_in' => false]);

    expect(WhatsAppRecordCommunication::context($this->administrator, $quota->fresh()))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->administrator, $prepared['ticket'], 'sesion'))->toBeNull();

    Livewire::test(ViewQuota::class, ['record' => $quota->id])->assertActionHidden('sendWhatsApp');
});

test('un documento de cobro incoherente no ofrece una confirmación por WhatsApp', function (string $kind) {
    $record = $kind === 'quota' ? whatsAppContextQuota($this->member) : whatsAppContextRegistration($this->member);

    if ($record instanceof Quota) {
        $record->markAsPaid('Efectivo');
    } else {
        $record->confirm('Efectivo');
    }

    $context = WhatsAppRecordCommunication::context($this->administrator, $record->fresh());
    $prepared = WhatsAppOpenTicket::issueForRecord($this->administrator, $record, $context['fingerprint'], $context['phone'], 'Prueba', 'sesion');
    expect($prepared)->not->toBeNull();

    DB::table('transactions')->where('id', $record->transactions()->firstOrFail()->id)->update(['amount' => '0.01']);

    expect(WhatsAppRecordCommunication::context($this->administrator, $record->fresh()))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->administrator, $prepared['ticket'], 'sesion'))->toBeNull();
})->with(['quota', 'registration']);

test('el PDF interno se abre separadamente y no se introduce en el enlace de WhatsApp', function () {
    $quota = whatsAppContextQuota($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $quota->fresh());
    $this->withSession(['whatsapp_test' => true]);
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session);
    $prepared = WhatsAppOpenTicket::issueForRecord($this->administrator, $quota, $context['fingerprint'], $context['phone'], 'Prueba', $session);
    $notification = WhatsAppMemberAction::preparedNotification($prepared['ticket'], $context['phone'], $prepared['document'])->toArray();
    $actions = collect($notification['actions'])->keyBy('name');

    expect($actions['openWhatsAppDocument']['url'])->toBe(route('quotas.receipt.show', ['quota' => $quota->id, 'type' => 'pending_notice']))
        ->and($actions['openWhatsAppDocument']['shouldOpenUrlInNewTab'])->toBeTrue()
        ->and($actions['openWhatsApp']['shouldOpenUrlInNewTab'])->toBeTrue();

    $this->get($actions['openWhatsApp']['url'])->assertRedirect('https://wa.me/34612345678?text=Prueba');
    Http::assertNothingSent();
});

test('una inscripción de acompañante usa solo el teléfono autorizado del participante y no el del patrocinador', function () {
    $sponsorRegistration = whatsAppContextRegistration($this->member);
    $companion = Member::factory()->create([
        'member_type' => MemberType::NoSocio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
        'phone' => '699 111 222',
        'whatsapp_opt_in' => false,
    ]);
    $registration = Registration::create([
        'event_id' => $sponsorRegistration->event_id,
        'member_id' => $companion->id,
        'sponsor_member_id' => $this->member->id,
        'registration_type' => RegistrationType::Acompanante,
        'status' => RegistrationStatus::Pendiente,
    ]);

    expect(WhatsAppRecordCommunication::context($this->administrator, $registration->fresh()))->toBeNull();

    $companion->update(['whatsapp_opt_in' => true]);

    $context = WhatsAppRecordCommunication::context($this->administrator, $registration->fresh());

    expect($context['phone'])->toBe('34699111222')
        ->and($context['member']->id)->toBe($companion->id);
});

test('la apertura vuelve a verificar la inscripción si el evento cambia después de preparar el mensaje', function () {
    $registration = whatsAppContextRegistration($this->member);
    $context = WhatsAppRecordCommunication::context($this->administrator, $registration->fresh());
    $prepared = WhatsAppOpenTicket::issueForRecord($this->administrator, $registration, $context['fingerprint'], $context['phone'], 'Prueba', 'sesion');
    expect($prepared)->not->toBeNull();

    DB::table('events')->where('id', $registration->event_id)->update(['name' => 'EVENTO MODIFICADO']);
    expect(WhatsAppOpenTicket::resolve($this->administrator, $prepared['ticket'], 'sesion'))->toBeNull();
});

test('una inscripción cancelada con devolución coherente ofrece la nota del participante', function () {
    $registration = whatsAppContextRegistration($this->member);
    $registration->confirm('Efectivo');
    $registration->refresh()->update(['status' => RegistrationStatus::Cancelada]);

    $context = WhatsAppRecordCommunication::context($this->administrator, $registration->fresh());

    expect($context['message'])->toContain('ha sido cancelada')
        ->and($context['message'])->toContain('Se ha registrado la devolución')
        ->and($context['document']['type'])->toBe('refund_member')
        ->and($registration->transactions()->count())->toBeGreaterThan(1);
});
