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
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Pages\FirstMemberImport;
use App\Filament\Resources\DocumentTemplates\Pages\ListDocumentTemplates;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\RegistrationsRelationManager as EventRegistrationsRelationManager;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\QuotasRelationManager;
use App\Filament\Resources\Members\RelationManagers\RegistrationsRelationManager as MemberRegistrationsRelationManager;
use App\Filament\Resources\Quotas\Pages\ListQuotas;
use App\Filament\Resources\Quotas\Pages\ViewQuota;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Filament\Resources\Registrations\Pages\EditRegistration;
use App\Filament\Resources\Registrations\Pages\ListRegistrations;
use App\Filament\Resources\Registrations\Pages\ViewRegistration;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\Pages\ViewTransaction;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\Transaction;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    Association::factory()->create([
        'payment_methods' => [PaymentMethod::Efectivo],
        'use_email' => false,
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

/**
 * @param  array<Action|ActionGroup>  $actions
 * @return list<string>
 */
function visualActionOrder(array $actions): array
{
    return array_values(array_map(
        fn (Action|ActionGroup $action): string => $action instanceof ActionGroup
            ? 'grupo:'.$action->getLabel()
            : $action->getName(),
        $actions,
    ));
}

/**
 * @return list<string>
 */
function visualFlatActionOrder(array $actions): array
{
    $names = [];

    foreach ($actions as $action) {
        if ($action instanceof ActionGroup) {
            array_push($names, ...visualFlatActionOrder($action->getActions()));
        } else {
            $names[] = $action->getName();
        }
    }

    return $names;
}

function visualHeaderActions(string $page, array $parameters = []): array
{
    $component = Livewire::test($page, $parameters)->instance();

    return (new ReflectionMethod($page, 'getHeaderActions'))->invoke($component);
}

function visualEvent(): Event
{
    return Event::factory()->create([
        'event_type' => EventType::Evento,
        'status' => EventStatus::Abierto,
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
        'base_price' => 20,
        'member_discount' => 0,
    ]);
}

test('la ficha del evento deja exportar antes de editar y cancelar al final', function () {
    $event = visualEvent();
    $actions = visualHeaderActions(ViewEvent::class, ['record' => $event->id]);

    expect(visualActionOrder($actions))->toBe(['backToListing', 'exportEventRegistrations', 'edit', 'cancelEvent']);
    expect($actions[1]->getColor())->toBe('gray');

    Livewire::test(EventRegistrationsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => ViewEvent::class,
    ])
        ->assertTableHeaderActionsExistInOrder(['addRegistration', 'exportFilteredRegistrations'])
        ->assertActionHasColor(TestAction::make('exportFilteredRegistrations')->table(), 'gray');
});

test('la ficha de cuota sitúa pagar y enviar antes de imprimir, editar y cancelar', function () {
    $member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);
    $type = QuotaType::factory()->create([
        'period_type' => PaymentPeriod::Anual,
        'default_amount' => 20,
        'align_period_start' => false,
    ]);
    $quota = Quota::query()->create([
        'member_id' => $member->id,
        'quota_type_id' => $type->id,
        'period_start' => now()->startOfYear()->toDateString(),
        'period_end' => now()->endOfYear()->toDateString(),
        'due_date' => now()->addDays(10)->toDateString(),
        'amount' => 20,
        'status' => QuotaStatus::Pendiente,
    ]);

    $actions = visualHeaderActions(ViewQuota::class, ['record' => $quota->id]);

    expect(visualActionOrder($actions))->toBe(['backToListing', 'markAsPaid', 'sendEmail', 'sendWhatsApp', 'grupo:Imprimir', 'edit', 'cancel'])
        ->and(visualFlatActionOrder($actions[4]->getActions()))->toBe([
            'printReceiptFull', 'printReceiptAssociation', 'printReceiptMember', 'printRefundReceipt', 'printPendingNotice',
        ]);
});

test('la ficha de inscripción sitúa confirmar antes de imprimir, editar y cancelar', function () {
    $event = visualEvent();
    $member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);
    $registration = Registration::query()->create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);

    $actions = visualHeaderActions(ViewRegistration::class, ['record' => $registration->id]);

    expect(visualActionOrder($actions))->toBe(['backToListing', 'confirm', 'sendWhatsApp', 'grupo:Imprimir', 'edit', 'cancel'])
        ->and(visualFlatActionOrder($actions[3]->getActions()))->toBe([
            'printReceiptFull', 'printReceiptAssociation', 'printReceiptMember', 'printRefundReceipt',
        ]);
});

test('la ficha de transacción deja los movimientos relacionados antes de imprimir y editar', function () {
    $transaction = Transaction::factory()->create([
        'source_type' => TransactionSourceType::Manual,
        'type' => TransactionType::Ingreso,
        'amount' => 20,
        'payment_method' => PaymentMethod::Efectivo->value,
    ]);

    $actions = visualHeaderActions(ViewTransaction::class, ['record' => $transaction->id]);

    expect(visualActionOrder($actions))->toBe(['backToListing', 'grupo:Movimientos relacionados', 'grupo:Imprimir', 'edit'])
        ->and(visualFlatActionOrder($actions[2]->getActions()))->toBe([
            'printReceiptFull', 'printReceiptAssociation', 'printReceiptRecipient',
        ]);
});

test('los menús de registros conservan sus acciones en el orden común', function (string $page, array $expected) {
    $component = Livewire::test($page)->instance();

    expect(visualFlatActionOrder($component->getTable()->getRecordActions()))->toBe($expected);
})->with([
    'socios' => [ListMembers::class, ['view', 'pasarASocio', 'sendWhatsApp', 'edit']],
    'cuotas' => [ListQuotas::class, [
        'view', 'markAsPaid', 'sendEmail', 'sendWhatsApp', 'printReceiptFull', 'printReceiptAssociation', 'printReceiptMember',
        'printRefundReceipt', 'printPendingNotice', 'edit', 'cancel',
    ]],
    'inscripciones' => [ListRegistrations::class, [
        'view', 'confirm', 'sendWhatsApp', 'printReceiptFull', 'printReceiptAssociation', 'printReceiptMember', 'printRefundReceipt', 'edit', 'cancel',
    ]],
    'transacciones' => [ListTransactions::class, [
        'view', 'viewRelatedTransaction', 'printReceiptFull', 'printReceiptAssociation', 'printReceiptRecipient', 'edit',
    ]],
]);

test('las relaciones de socios ordenan consultar, comunicar, imprimir y editar', function () {
    $member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);

    $quotaManager = Livewire::test(QuotasRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])->instance();
    $quotaActions = $quotaManager->getTable()->getRecordActions();

    expect(visualActionOrder($quotaActions))->toBe(['view', 'sendEmail', 'sendWhatsApp', 'grupo:Imprimir', 'edit'])
        ->and(visualFlatActionOrder($quotaActions))->toBe([
            'view', 'sendEmail', 'sendWhatsApp', 'printReceiptFull', 'printReceiptAssociation', 'printReceiptMember',
            'printRefundReceipt', 'printRefundReceiptAssociation', 'printRefundReceiptMember', 'printPendingNotice', 'edit',
        ]);

    $registrationManager = Livewire::test(MemberRegistrationsRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])->instance();
    $registrationActions = $registrationManager->getTable()->getRecordActions();

    expect(visualActionOrder($registrationActions))->toBe(['view', 'sendWhatsApp', 'grupo:Imprimir', 'edit'])
        ->and(visualFlatActionOrder($registrationActions))->toBe([
            'view', 'sendWhatsApp', 'printReceiptFull', 'printReceiptAssociation', 'printReceiptParticipant',
            'printRefundReceipt', 'printRefundReceiptAssociation', 'printRefundReceiptParticipant', 'edit',
        ]);
});

test('las acciones de avisos preceden a exportar cuotas', function () {
    $component = Livewire::test(ListQuotas::class)->instance();

    expect(visualActionOrder($component->getTable()->getHeaderActions()))->toBe(['grupo:Enviar avisos', 'exportQuotas']);
});

test('las exportaciones tienen un color secundario coherente', function (string $page, string $action) {
    Livewire::test($page)->assertActionHasColor(TestAction::make($action)->table(), 'gray');
})->with([
    [ListMembers::class, 'exportMembers'],
    [ListQuotas::class, 'exportQuotas'],
    [ListTransactions::class, 'exportTransactions'],
]);

test('las acciones principales preceden a la descarga de ejemplos', function () {
    expect(visualActionOrder(visualHeaderActions(ListDocumentTemplates::class)))->toBe(['create', 'download_sample']);

    $component = Livewire::test(FirstMemberImport::class)->instance();
    $actions = (new ReflectionMethod(FirstMemberImport::class, 'getFormActions'))->invoke($component);

    expect(visualActionOrder($actions))->toBe(['import', 'download_example'])
        ->and($actions[1]->getColor())->toBe('gray');
});

test('los formularios de alta y edición conservan la acción principal antes de cancelar', function () {
    $event = visualEvent();
    $member = Member::factory()->create(['member_type' => MemberType::Socio, 'status' => MemberStatus::Activo]);
    $registration = Registration::query()->create([
        'event_id' => $event->id,
        'member_id' => $member->id,
        'registration_type' => RegistrationType::Socio,
        'status' => RegistrationStatus::Pendiente,
    ]);

    $create = Livewire::test(CreateRegistration::class)->instance();
    $createActions = visualActionOrder((new ReflectionMethod(CreateRegistration::class, 'getFormActions'))->invoke($create));

    expect($createActions[0])->toBe('create')
        ->and(end($createActions))->toBe('cancel');

    $edit = Livewire::test(EditRegistration::class, ['record' => $registration->id])->instance();
    $editActions = visualActionOrder((new ReflectionMethod(EditRegistration::class, 'getFormActions'))->invoke($edit));

    expect($editActions[0])->toBe('save')
        ->and(end($editActions))->toBe('cancel');
});
