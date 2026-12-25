<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\UserType;
use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\Pages\ViewNonMember;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->association = Association::factory()->create();
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->admin);
    Http::fake();
});

function whatsAppTestMember(MemberType $type = MemberType::Socio, array $attributes = []): Member
{
    return Member::factory()->create([
        'member_type' => $type,
        'status' => MemberStatus::Pendiente,
        'member_number' => null,
        'first_name' => 'Persona',
        'last_name' => 'De prueba',
        'phone' => '612 345 678',
        'whatsapp_opt_in' => true,
        ...$attributes,
    ]);
}

test('la ficha prepara un mensaje manual y no modifica los datos del destinatario', function (MemberType $type, string $page) {
    $member = whatsAppTestMember($type);
    $original = $member->fresh()->getAttributes();
    $message = "Hola, ¿qué tal?\nPrueba & + 🙂";

    Livewire::test($page, ['record' => $member->id])
        ->assertActionVisible('sendWhatsApp')
        ->mountAction('sendWhatsApp')
        ->assertSchemaStateSet(['recipient_phone' => '34612345678'])
        ->assertMountedActionModalSee('+34612345678')
        ->fillForm(['recipient_phone' => '34612345678', 'message' => $message])
        ->callMountedAction()
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado');

    $ticket = WhatsAppOpenTicket::issue($this->admin, $member, '34612345678', $message, session()->getId());
    expect(WhatsAppOpenTicket::resolve($this->admin, $ticket, session()->getId()))
        ->toBe('https://wa.me/34612345678?text=Hola%2C%20%C2%BFqu%C3%A9%20tal%3F%0APrueba%20%26%20%2B%20%F0%9F%99%82');

    expect($member->fresh()->getAttributes())->toBe($original);
    Http::assertNothingSent();
})->with([
    'socio' => [MemberType::Socio, ViewMember::class],
    'no socio' => [MemberType::NoSocio, ViewNonMember::class],
]);

test('la acción de ambos listados utiliza exclusivamente el destinatario seleccionado', function (MemberType $type, string $tab) {
    $member = whatsAppTestMember($type, ['phone' => '+1 (202) 555-0101']);
    whatsAppTestMember($type, ['phone' => '699 111 222']);

    $action = TestAction::make('sendWhatsApp')->table($member);

    Livewire::test(ListMembers::class)
        ->set('activeTab', $tab)
        ->assertCanSeeTableRecords([$member])
        ->assertActionVisible($action)
        ->callAction($action, data: [
            'recipient_phone' => '12025550101',
            'message' => 'Mensaje de prueba',
        ])
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado');

    $ticket = WhatsAppOpenTicket::issue($this->admin, $member, '12025550101', 'Mensaje de prueba', session()->getId());
    expect(WhatsAppOpenTicket::resolve($this->admin, $ticket, session()->getId()))
        ->toBe('https://wa.me/12025550101?text=Mensaje%20de%20prueba');

    Http::assertNothingSent();
})->with([
    'socios' => [MemberType::Socio, 'socios'],
    'no socios' => [MemberType::NoSocio, 'no-socios'],
]);

test('la acción se oculta sin consentimiento o sin teléfono válido', function (?string $phone, bool $consent) {
    $member = whatsAppTestMember(attributes: ['phone' => $phone, 'whatsapp_opt_in' => $consent]);

    Livewire::test(ViewMember::class, ['record' => $member->id])
        ->assertActionHidden('sendWhatsApp');

    Livewire::test(ListMembers::class)
        ->assertTableActionHidden('sendWhatsApp', $member);

    expect(WhatsAppCommunication::prepareLink($this->admin, $member, '34612345678', 'Prueba'))->toBeNull();
    Http::assertNothingSent();
})->with([
    'sin consentimiento' => ['612 345 678', false],
    'sin teléfono' => [null, true],
    'teléfono ambiguo' => ['34612345678', true],
    'teléfono inválido' => ['12345', true],
]);

test('el permiso específico es independiente de la edición y de la consulta', function () {
    $member = whatsAppTestMember();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->actingAs($user);

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', 'members.edit']]]);

    Livewire::test(ViewMember::class, ['record' => $member->id])
        ->assertActionHidden('sendWhatsApp');

    expect(WhatsAppCommunication::prepareLink($user, $member, '34612345678', 'Prueba'))->toBeNull()
        ->and(UserType::allPermissionKeys())->toContain(WhatsAppCommunication::PERMISSION);

    $this->association->update(['role_permissions' => [UserType::Vocal->value => [WhatsAppCommunication::PERMISSION]]]);

    expect(WhatsAppCommunication::canAccess($user))->toBeFalse()
        ->and(WhatsAppCommunication::prepareLink($user, $member, '34612345678', 'Prueba'))->toBeNull();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);

    Livewire::test(ViewMember::class, ['record' => $member->id])
        ->assertActionVisible('sendWhatsApp')
        ->callAction('sendWhatsApp', data: [
            'recipient_phone' => '34612345678',
            'message' => 'Prueba',
        ])
        ->assertNoRedirect()
        ->assertNotified('Mensaje preparado');

    expect($user->hasPermission('members.edit'))->toBeFalse();
    Http::assertNothingSent();
});

test('la preparación rechaza un usuario ajeno a la asociación o una sesión ausente', function () {
    $member = whatsAppTestMember();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => null]);

    expect(WhatsAppCommunication::prepareLink($user, $member, '34612345678', 'Prueba'))->toBeNull()
        ->and(WhatsAppCommunication::prepareLink(null, $member, '34612345678', 'Prueba'))->toBeNull();
});

test('el formulario no permite sustituir el teléfono del destinatario', function () {
    $member = whatsAppTestMember();

    Livewire::test(ViewMember::class, ['record' => $member->id])
        ->callAction('sendWhatsApp', data: [
            'recipient_phone' => '12025550101',
            'message' => 'Prueba',
        ])
        ->assertNoRedirect()
        ->assertNotNotified('Mensaje preparado');

    expect($member->fresh()->phone)->toBe('612 345 678');
    Http::assertNothingSent();
});

test('antes de abrir WhatsApp se comprueban de nuevo el teléfono y el consentimiento', function (array $changes) {
    $member = whatsAppTestMember();
    $component = Livewire::test(ViewMember::class, ['record' => $member->id])
        ->mountAction('sendWhatsApp')
        ->fillForm(['recipient_phone' => '34612345678', 'message' => 'Prueba']);

    Member::query()->whereKey($member->id)->update($changes);

    expect(WhatsAppCommunication::prepareLink($this->admin, $member, '34612345678', 'Prueba'))->toBeNull();

    $component->callMountedAction()->assertNoRedirect()->assertNotNotified('Mensaje preparado');
    Http::assertNothingSent();
})->with([
    'consentimiento revocado' => [['whatsapp_opt_in' => false]],
    'teléfono sustituido' => [['phone' => '699 111 222']],
]);

test('la revocación del permiso bloquea la preparación aunque el destinatario siga autorizado', function () {
    $member = whatsAppTestMember();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);
    expect(WhatsAppCommunication::prepareLink($user, $member, '34612345678', 'Prueba'))->not->toBeNull();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view']]]);
    expect(WhatsAppCommunication::prepareLink($user, $member, '34612345678', 'Prueba'))->toBeNull();
});

test('un mensaje no válido no abre WhatsApp desde el formulario', function (string $message) {
    $member = whatsAppTestMember();

    Livewire::test(ViewMember::class, ['record' => $member->id])
        ->callAction('sendWhatsApp', data: [
            'recipient_phone' => '34612345678',
            'message' => $message,
        ])
        ->assertHasFormErrors(['message'])
        ->assertNoRedirect()
        ->assertNotNotified('Mensaje preparado');

    Http::assertNothingSent();
})->with([
    'vacío' => [''],
    'demasiados caracteres' => [str_repeat('a', 1001)],
    'demasiado largo al codificar' => [str_repeat('🙂', 200)],
]);

test('la notificación permite abrir la conversación en otra pestaña sin mostrar el mensaje en la URL local', function () {
    $member = whatsAppTestMember();
    $message = 'Mensaje de prueba privado';
    $this->withSession(['whatsapp_test' => true]);
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session);

    $ticket = WhatsAppOpenTicket::issue($this->admin, $member, '34612345678', $message, $session);
    expect($ticket)->toBeString();

    $notification = WhatsAppMemberAction::preparedNotification($ticket, '34612345678')->toArray();
    $action = array_values($notification['actions'])[0];
    $url = route('members.whatsapp.open', ['ticket' => $ticket]);

    expect($action['url'])->toBe($url)
        ->and($action['shouldOpenUrlInNewTab'])->toBeTrue()
        ->and($url)->not->toContain('34612345678')
        ->and($url)->not->toContain(rawurlencode($message));

    $response = $this->get($url)
        ->assertRedirect('https://wa.me/34612345678?text=Mensaje%20de%20prueba%20privado')
        ->assertHeader('Referrer-Policy', 'no-referrer');

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    Http::assertNothingSent();
});

test('el enlace temporal solo se admite para el mismo usuario y sesión y dentro de su vigencia', function () {
    $member = whatsAppTestMember();
    $ticket = WhatsAppOpenTicket::issue($this->admin, $member, '34612345678', 'Prueba', 'sesion-original');
    $other = User::factory()->create(['is_admin' => true]);

    expect(WhatsAppOpenTicket::resolve($this->admin, $ticket, 'sesion-original'))
        ->toBe('https://wa.me/34612345678?text=Prueba')
        ->and(WhatsAppOpenTicket::resolve($other, $ticket, 'sesion-original'))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->admin, $ticket, 'otra-sesion'))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve(null, $ticket, 'sesion-original'))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->admin, 'ticket-manipulado', 'sesion-original'))->toBeNull()
        ->and(WhatsAppOpenTicket::resolve($this->admin, [], 'sesion-original'))->toBeNull();

    $this->travel(5)->minutes();
    expect(WhatsAppOpenTicket::resolve($this->admin, $ticket, 'sesion-original'))->toBeNull();
    $this->travelBack();
});

test('la apertura desde la notificación verifica otra vez el consentimiento y el teléfono', function (array $changes) {
    $member = whatsAppTestMember();
    $this->withSession(['whatsapp_test' => true]);
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session);
    $ticket = WhatsAppOpenTicket::issue($this->admin, $member, '34612345678', 'Prueba', $session);
    expect($ticket)->toBeString();

    Member::query()->whereKey($member->id)->update($changes);

    $this->get(route('members.whatsapp.open', ['ticket' => $ticket]))
        ->assertForbidden()
        ->assertHeader('Referrer-Policy', 'no-referrer');
    Http::assertNothingSent();
})->with([
    'consentimiento revocado' => [['whatsapp_opt_in' => false]],
    'teléfono sustituido' => [['phone' => '699 111 222']],
]);

test('al abrir en otra pestaña la revocación del permiso invalida el enlace ya preparado', function () {
    $member = whatsAppTestMember();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);
    $this->actingAs($user);
    $this->withSession(['whatsapp_test' => true]);
    $session = session()->getId();
    $this->withCookie(config('session.cookie'), $session);
    $ticket = WhatsAppOpenTicket::issue($user, $member, '34612345678', 'Prueba', $session);
    expect($ticket)->toBeString();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view']]]);

    $this->get(route('members.whatsapp.open', ['ticket' => $ticket]))->assertForbidden();
    Http::assertNothingSent();
});
