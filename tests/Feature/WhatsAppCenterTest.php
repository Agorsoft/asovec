<?php

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\UserType;
use App\Filament\Pages\WhatsAppCenterPage;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\User;
use App\Services\WhatsAppCenter;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 12, 24)->setTime(12, 0));
    $this->association = Association::factory()->create(['name' => 'Asociación de prueba']);
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->admin);
    Http::fake();
});

function centerMember(array $attributes = []): Member
{
    return Member::factory()->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
        'first_name' => 'Ana',
        'last_name' => 'Prueba',
        'phone' => '612 345 678',
        'whatsapp_opt_in' => true,
        ...$attributes,
    ]);
}

function centerQuota(Member $member): Quota
{
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Mensual,
        'default_amount' => '25.50',
    ]);

    return Quota::createAtCurrentTariff([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-31',
        'due_date' => '2026-12-28',
        'amount' => '25.50',
        'status' => QuotaStatus::Pendiente,
    ]);
}

function centerEvent(): Event
{
    return Event::factory()->create([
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
}

test('el centro excluye a quienes no autorizan WhatsApp y no selecciona teléfonos inválidos', function () {
    $member = centerMember();
    $other = centerMember(['member_type' => MemberType::NoSocio, 'first_name' => 'Bruno']);
    $invalid = centerMember(['phone' => '1234', 'first_name' => 'Carmen']);
    centerMember(['whatsapp_opt_in' => false, 'first_name' => 'Sin permiso']);
    centerMember(['phone' => null, 'first_name' => 'Sin telefono']);

    Livewire::test(WhatsAppCenterPage::class)
        ->assertSee('ANA PRUEBA')
        ->assertSee('BRUNO PRUEBA')
        ->assertSee('Formato inválido')
        ->assertDontSee('SIN PERMISO')
        ->assertDontSee('SIN TELEFONO')
        ->call('selectRecipient', $invalid->id)
        ->assertHasErrors('selection')
        ->call('selectPage')
        ->assertSet('selected', [$member->id => '34612345678', $other->id => '34612345678'])
        ->call('selectRecipient', $member->id)
        ->assertSet('selected', [$member->id => '34612345678', $other->id => '34612345678'])
        ->call('removeRecipient', $member->id)
        ->assertSet('selected', [$other->id => '34612345678']);

    Http::assertNothingSent();
});

test('la búsqueda y los filtros se aplican conjuntamente y reinician la selección', function () {
    $member = centerMember(['first_name' => 'Ana', 'last_name' => 'Garcia']);
    $other = centerMember(['first_name' => 'Ana', 'last_name' => 'Garcia', 'member_type' => MemberType::NoSocio]);
    centerMember(['first_name' => 'Pedro', 'last_name' => 'Garcia']);

    Livewire::test(WhatsAppCenterPage::class)
        ->call('selectRecipient', $other->id)
        ->set('filters.type', MemberType::Socio->value)
        ->set('filters.status', MemberStatus::Pendiente->value)
        ->set('filters.search', 'ANA GARCIA')
        ->call('applyFilters')
        ->assertSet('selected', [])
        ->call('selectRecipient', $other->id)
        ->assertHasErrors('selection')
        ->call('selectPage')
        ->assertSet('selected', [$member->id => '34612345678']);
});

test('las cuotas y las inscripciones se filtran sin duplicar personas ni incluir canceladas', function () {
    $member = centerMember(['status' => MemberStatus::Activo]);
    $other = centerMember(['first_name' => 'Beatriz', 'status' => MemberStatus::Activo]);
    $event = centerEvent();
    $registration = Registration::create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);
    $cancelled = Registration::create([
        'event_id' => $event->id,
        'member_id' => $other->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);
    DB::table('registrations')->where('id', $cancelled->id)->update(['status' => RegistrationStatus::Cancelada->value]);
    $quota = centerQuota($member);
    $filters = ['quotas' => 'pending', 'event' => (string) $event->id];

    expect(WhatsAppCenter::query($this->admin, $filters)->pluck('id')->all())->toBe([$member->id])
        ->and(WhatsAppCenter::query($this->admin, ['event' => (string) $event->id])->pluck('id')->all())->toBe([$member->id])
        ->and(WhatsAppCenter::query($this->admin, [...$filters, 'registration' => RegistrationStatus::Confirmada->value])->count())->toBe(0);

    $ticket = WhatsAppOpenTicket::issueForSelection($this->admin, $member, $filters, '34612345678', 'Prueba', session()->getId());
    expect($ticket)->not->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->admin, $ticket, session()->getId()))->toBe('https://wa.me/34612345678?text=Prueba');

    DB::table('quotas')->where('id', $quota->id)->update(['status' => QuotaStatus::Cancelada->value]);
    expect(WhatsAppOpenTicket::resolve($this->admin, $ticket, session()->getId()))->toBeNull()
        ->and(WhatsAppCenter::query($this->admin, $filters)->count())->toBe(0);
    DB::table('registrations')->where('id', $registration->id)->update(['status' => RegistrationStatus::Cancelada->value]);
    expect(WhatsAppCenter::query($this->admin, ['event' => (string) $event->id])->count())->toBe(0);
});

test('el acceso al centro y a filtros de módulos requiere permisos independientes', function () {
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->actingAs($user);
    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view']]]);

    expect(WhatsAppCenterPage::canAccess())->toBeFalse();
    $this->get(WhatsAppCenterPage::getUrl())->assertForbidden();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);

    expect(WhatsAppCenterPage::canAccess())->toBeTrue()
        ->and(WhatsAppCenter::query($user, ['quotas' => 'pending']))->toBeNull()
        ->and(WhatsAppCenter::query($user, ['event' => '1']))->toBeNull();

    Livewire::test(WhatsAppCenterPage::class)
        ->assertDontSee('Con cuotas pendientes o vencidas')
        ->assertDontSee('Sin filtro de evento')
        ->set('filters.quotas', 'pending')
        ->call('applyFilters')
        ->assertHasErrors('filters');
});

test('la revisión personaliza texto por destinatario y prepara solo un mensaje sin enviarlo', function () {
    $member = centerMember();
    $other = centerMember(['first_name' => 'Beatriz']);
    $original = $member->fresh()->getAttributes();

    Livewire::test(WhatsAppCenterPage::class)
        ->call('selectPage')
        ->set('draft', 'Hola {nombre_completo}, desde {asociacion}.')
        ->call('reviewRecipient', $member->id)
        ->assertSet('reviewId', $member->id)
        ->assertSet('message', 'Hola ANA PRUEBA, desde Asociación de prueba.')
        ->set('message', 'Mensaje revisado')
        ->call('prepareMessage')
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado')
        ->assertSet('prepared', [$member->id => true])
        ->assertSet('reviewId', null)
        ->call('reviewRecipient', $other->id)
        ->assertSet('message', 'Hola BEATRIZ PRUEBA, desde Asociación de prueba.');

    expect($member->fresh()->getAttributes())->toBe($original);
    Http::assertNothingSent();
});

test('los cambios de consentimiento o teléfono invalidan una selección previamente revisada', function (array $change) {
    $member = centerMember();
    $page = Livewire::test(WhatsAppCenterPage::class)
        ->call('selectRecipient', $member->id)
        ->call('reviewRecipient', $member->id);

    $member->update($change);

    $page->call('prepareMessage')
        ->assertHasErrors('selection')
        ->assertSet('prepared', []);

    Http::assertNothingSent();
})->with([
    'consentimiento' => [['whatsapp_opt_in' => false]],
    'teléfono' => [['phone' => '623456789']],
]);

test('se rechazan variables desconocidas y mensajes inválidos', function () {
    $member = centerMember();

    Livewire::test(WhatsAppCenterPage::class)
        ->call('selectRecipient', $member->id)
        ->set('draft', 'Hola {desconocido}')
        ->call('reviewRecipient', $member->id)
        ->assertHasErrors('draft')
        ->call('loadTemplate')
        ->call('reviewRecipient', $member->id)
        ->set('message', '')
        ->call('prepareMessage')
        ->assertHasErrors('message')
        ->assertSet('prepared', []);
});

test('la selección está limitada a cincuenta personas y no prepara destinatarios ajenos', function () {
    $members = Member::factory()->count(51)->create([
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
        'phone' => '612345678',
        'whatsapp_opt_in' => true,
    ]);
    $page = Livewire::test(WhatsAppCenterPage::class)
        ->call('reviewRecipient', $members->last()->id)
        ->assertHasErrors('selection');

    $page->call('selectPage')
        ->call('changePage', 2)
        ->call('selectPage')
        ->call('changePage', 3)
        ->call('selectPage')
        ->call('changePage', 4)
        ->call('selectPage')
        ->assertHasErrors('selection');

    $remaining = $members->reject(fn (Member $member) => isset($page->get('selected')[$member->id]))->values();

    expect($remaining)->toHaveCount(6);

    foreach ($remaining->take(5) as $member) {
        $page->call('selectRecipient', $member->id);
    }

    $page->call('selectRecipient', $remaining->last()->id)
        ->assertHasErrors('selection');
    expect(count($page->get('selected')))->toBe(50);
});

test('la revocación del permiso de cuotas después de preparar impide abrir el enlace filtrado', function () {
    $member = centerMember();
    centerQuota($member);
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->actingAs($user);
    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION, 'quotas.view']]]);
    $ticket = WhatsAppOpenTicket::issueForSelection($user, $member, ['quotas' => 'pending'], '34612345678', 'Prueba', session()->getId());

    expect($ticket)->not->toBeNull();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);

    $this->get(route('members.whatsapp.open', ['ticket' => $ticket]))->assertForbidden();
});
