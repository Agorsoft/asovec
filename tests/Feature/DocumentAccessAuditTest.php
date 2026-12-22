<?php

use App\Enums\MemberType;
use App\Enums\PaymentPeriod;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationType;
use App\Enums\UserType;
use App\Filament\Pages\GenerateDocumentPage;
use App\Filament\Pages\PrintLabelsPage;
use App\Filament\Resources\Associations\AssociationResource;
use App\Filament\Resources\DocumentTemplates\DocumentTemplateResource;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\RegistrationsRelationManager as EventRegistrationsRelationManager;
use App\Filament\Resources\LabelTemplates\LabelTemplateResource;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\QuotasRelationManager;
use App\Filament\Resources\Members\RelationManagers\RegistrationsRelationManager as MemberRegistrationsRelationManager;
use App\Filament\Resources\Quotas\QuotaResource;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\Association;
use App\Models\DocumentGeneration;
use App\Models\DocumentTemplate;
use App\Models\Event;
use App\Models\LabelTemplate;
use App\Models\Member;
use App\Models\Quota;
use App\Models\QuotaType;
use App\Models\Registration;
use App\Models\User;
use App\Services\Documents\DocxTemplateRenderer;
use App\Services\PdfService;
use Livewire\Livewire;

// Regression tests: unlike the provisional audit, these assert the intended policy.
beforeEach(function () {
    Association::factory()->create(['role_permissions' => [UserType::Vocal->value => ['members.view']]]);
});

function auditDocumentQuota(Member $member): Quota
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

function auditDocumentRegistration(): Registration
{
    $event = Event::factory()->create([
        'start_date' => now()->addWeek(),
        'end_date' => now()->addWeek()->addHours(2),
        'registration_deadline' => now()->addDays(3),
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

function auditDocumentUrls(): array
{
    $member = Member::factory()->create();
    $quota = auditDocumentQuota($member);
    $registration = auditDocumentRegistration();
    $template = DocumentTemplate::factory()->create();
    $label = LabelTemplate::factory()->create();

    return [
        route('members.consent.print', $member),
        route('associations.sepa.print', Association::firstOrFail()),
        route('quotas.receipt.show', ['quota' => $quota, 'type' => 'pending_notice']),
        route('registrations.receipt.show', $registration),
        route('labels.print.generate', ['template_id' => $label->id, 'fields' => 'full_name']),
        route('document.template.generate', ['template_id' => $template->id, 'member_id' => $member->id]),
    ];
}

test('A02: una visita anonima no obtiene ninguno de los seis tipos de documentos', function () {
    foreach (auditDocumentUrls() as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }
});

test('A02: una cuenta sin rol no obtiene documentos ni accede a las pantallas de impresion', function () {
    $urls = auditDocumentUrls();
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => null]));

    $this->mock(DocxTemplateRenderer::class, function ($mock) {
        $mock->shouldNotReceive('render');
    });
    $this->partialMock(PdfService::class, function ($mock) {
        $mock->shouldNotReceive('renderView');
    });

    foreach ($urls as $url) {
        $this->get($url)->assertForbidden();
    }

    expect(DocumentGeneration::count())->toBe(0)
        ->and(GenerateDocumentPage::canAccess())->toBeFalse()
        ->and(PrintLabelsPage::canAccess())->toBeFalse();
});

test('A02: los roles autorizados conservan la impresion de consentimientos y etiquetas sin administrar plantillas', function (UserType $role) {
    $member = Member::factory()->create(['email' => 'socio-auditoria@example.test']);
    $label = LabelTemplate::factory()->create();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => $role]);
    $this->actingAs($user);

    expect($user->hasPermission('labels.view'))->toBeFalse()
        ->and(LabelTemplateResource::canView($label))->toBeFalse()
        ->and(GenerateDocumentPage::canAccess())->toBeTrue()
        ->and(PrintLabelsPage::canAccess())->toBeTrue();

    $this->get(route('members.consent.print', $member))
        ->assertOk()->assertSee('socio-auditoria@example.test');
    $this->get(route('labels.print.generate', ['template_id' => $label->id, 'fields' => 'full_name', 'test' => 1]))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
})->with([UserType::Presidente, UserType::Secretario, UserType::Vocal]);

test('A02: el vocal sin permiso de cuotas o inscripciones no llega al generador PDF', function () {
    $quota = auditDocumentQuota(Member::factory()->create());
    $registration = auditDocumentRegistration();
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    $this->partialMock(PdfService::class, function ($mock) {
        $mock->shouldNotReceive('renderView');
    });

    foreach (['full', 'pending_notice', 'refund'] as $type) {
        $this->get(route('quotas.receipt.show', ['quota' => $quota, 'type' => $type]))->assertForbidden();
    }
    foreach (['full', 'refund'] as $type) {
        $this->get(route('registrations.receipt.show', ['registration' => $registration, 'type' => $type]))->assertForbidden();
    }
});


test('A02: el vocal con permisos de consulta puede imprimir recibos y avisos', function () {

    Association::firstOrFail()->update([
        'role_permissions' => [
            UserType::Vocal->value => [
                'quotas.view',
                'registrations.view',
            ],
        ],
    ]);

    $quota = auditDocumentQuota(Member::factory()->create());

    $registration = auditDocumentRegistration();

    $this->actingAs(User::factory()->create([
        'is_admin' => false,
        'user_type' => UserType::Vocal,
    ]));

    $this->partialMock(PdfService::class, function ($mock) use ($quota, $registration) {

        $mock->shouldReceive('renderView')
            ->once()
            ->withArgs(fn ($view, $data, $engine) =>
                ($data['quota'] ?? null)?->is($quota) ?? false
            )
            ->andReturn('%PDF-audit');

        $mock->shouldReceive('renderView')
            ->once()
            ->withArgs(fn ($view, $data, $engine) =>
                ($data['registration'] ?? null)?->is($registration) ?? false
            )
            ->andReturn('%PDF-audit');

    });

    // Una cuota pendiente permite imprimir el aviso de pago.
    $this->get(route('quotas.receipt.show', [
        'quota' => $quota,
        'type' => 'pending_notice',
    ]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    // Una inscripción pendiente no permite imprimir justificantes.
    $this->get(route('registrations.receipt.show', $registration))
        ->assertNotFound();

    // Confirmar la inscripción para disponer de un justificante válido.
    $registration->confirm('Transferencia');

    // El permiso de consulta permite imprimir el justificante.
    $this->get(route('registrations.receipt.show', $registration))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

});


test('A02: la impresion SEPA queda reservada a los dos tipos de administrador existentes', function () {
    $url = route('associations.sepa.print', Association::firstOrFail());

    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]))
        ->get($url)->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Administrador]))
        ->get($url)->assertOk();
    $this->actingAs(User::factory()->create(['is_admin' => true, 'user_type' => null]))
        ->get($url)->assertOk();
});

test('A02: un rol sin consulta de cuotas conserva documentos ordinarios pero no los economicos', function () {
    $member = Member::factory()->create();
    $quota = auditDocumentQuota($member);
    $ordinary = DocumentTemplate::factory()->create(['detected_variables' => ['member.first_name']]);
    $economic = DocumentTemplate::factory()->create(['detected_variables' => ['quota_type.name']]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    $this->mock(DocxTemplateRenderer::class, function ($mock) use ($ordinary, $member) {
        $mock->shouldReceive('render')->once()->withArgs(fn ($selected, $context) => $selected->is($ordinary) && $context['member']->is($member) && ! array_key_exists('quota', $context))->andReturn('audit-docx');
    });

    $params = ['member_id' => $member->id];
    $this->get(route('document.template.generate', $params + ['template_id' => $ordinary->id]))->assertOk();
    $this->get(route('document.template.generate', $params + ['template_id' => $economic->id]))->assertForbidden();
    $this->get(route('document.template.generate', $params + ['template_id' => $economic->id, 'quota_id' => $quota->id]))->assertForbidden();
    $this->get(route('document.template.generate', $params + ['template_id' => $ordinary->id, 'quota_id' => $quota->id]))->assertForbidden();

    expect(DocumentGeneration::count())->toBe(1);
});

test('A03: se rechaza una cuota de otro socio antes de renderizar o registrar el documento', function () {
    $member = Member::factory()->create();
    $quota = auditDocumentQuota(Member::factory()->create());
    $template = DocumentTemplate::factory()->create(['detected_variables' => ['quota.amount']]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->mock(DocxTemplateRenderer::class, function ($mock) {
        $mock->shouldNotReceive('render');
    });

    $this->getJson(route('document.template.generate', ['template_id' => $template->id, 'member_id' => $member->id, 'quota_id' => $quota->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('quota_id');

    expect(DocumentGeneration::count())->toBe(0);
});

test('A03: se exige cuota para ambos grupos de variables economicas', function (string $variable) {
    $member = Member::factory()->create();
    $template = DocumentTemplate::factory()->create(['detected_variables' => [$variable]]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->mock(DocxTemplateRenderer::class, function ($mock) {
        $mock->shouldNotReceive('render');
    });

    $this->getJson(route('document.template.generate', ['template_id' => $template->id, 'member_id' => $member->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('quota_id');

    expect(DocumentGeneration::count())->toBe(0);
})->with(['quota.amount', 'quota_type.name']);

test('A03: se rechaza una cuota inexistente sin generar un documento', function () {
    $member = Member::factory()->create();
    $template = DocumentTemplate::factory()->create(['detected_variables' => ['quota.amount']]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->mock(DocxTemplateRenderer::class, function ($mock) {
        $mock->shouldNotReceive('render');
    });

    $this->getJson(route('document.template.generate', ['template_id' => $template->id, 'member_id' => $member->id, 'quota_id' => 99999]))
        ->assertUnprocessable()->assertJsonValidationErrors('quota_id');

    expect(DocumentGeneration::count())->toBe(0);
});

test('A03: un socio y su cuota correctos llegan al generador y quedan en el historial', function (bool $admin) {
    Association::firstOrFail()->update(['role_permissions' => [UserType::Vocal->value => ['quotas.view']]]);
    $member = Member::factory()->create();
    $quota = auditDocumentQuota($member);
    $template = DocumentTemplate::factory()->create(['detected_variables' => ['quota.amount', 'quota_type.name']]);
    $user = User::factory()->create(['is_admin' => $admin, 'user_type' => $admin ? null : UserType::Vocal]);
    $this->actingAs($user);

    $this->mock(DocxTemplateRenderer::class, function ($mock) use ($template, $member, $quota) {
        $mock->shouldReceive('render')->once()->withArgs(fn ($selected, $context) => $selected->is($template) && $context['member']->is($member) && $context['quota']->is($quota) && $context['quota_type']->is($quota->quotaType))->andReturn('audit-docx');
    });

    $this->get(route('document.template.generate', ['template_id' => $template->id, 'member_id' => $member->id, 'quota_id' => $quota->id]))
        ->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

    $this->assertDatabaseHas('document_generations', ['template_id' => $template->id, 'member_id' => $member->id, 'generated_by' => $user->id, 'status' => 'completed']);
    expect(DocumentGeneration::count())->toBe(1);
})->with([true, false]);

test('A03: el formulario limpia la cuota al cambiar el socio o la plantilla', function () {
    $member = Member::factory()->create();
    $other = Member::factory()->create();
    $quota = auditDocumentQuota($member);
    $template = DocumentTemplate::factory()->create(['detected_variables' => ['quota.amount']]);
    $ordinary = DocumentTemplate::factory()->create(['detected_variables' => ['member.first_name']]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    Livewire::test(GenerateDocumentPage::class)
        ->set('data.template_id', $template->id)
        ->set('data.member_id', $member->id)
        ->set('data.quota_id', $quota->id)
        ->set('data.member_id', $other->id)
        ->assertSet('data.quota_id', null)
        ->set('data.member_id', $member->id)
        ->set('data.quota_id', $quota->id)
        ->set('data.template_id', $ordinary->id)
        ->assertSet('data.quota_id', null);
});

test('A02: las fichas y relaciones respetan los permisos de consulta', function () {
    $member = Member::factory()->create();
    $quota = auditDocumentQuota($member);
    $registration = auditDocumentRegistration();
    $event = $registration->event;
    $template = DocumentTemplate::factory()->create();
    $label = LabelTemplate::factory()->create();
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    expect(MemberResource::canView($member))->toBeTrue()
        ->and(QuotaResource::canView($quota))->toBeFalse()
        ->and(RegistrationResource::canView($registration))->toBeFalse()
        ->and(EventResource::canView($event))->toBeFalse()
        ->and(DocumentTemplateResource::canView($template))->toBeFalse()
        ->and(LabelTemplateResource::canView($label))->toBeFalse()
        ->and(AssociationResource::canView(Association::firstOrFail()))->toBeFalse()
        ->and(QuotasRelationManager::canViewForRecord($member, ViewMember::class))->toBeFalse()
        ->and(MemberRegistrationsRelationManager::canViewForRecord($member, ViewMember::class))->toBeFalse()
        ->and(EventRegistrationsRelationManager::canViewForRecord($event, ViewEvent::class))->toBeFalse();

    Association::firstOrFail()->update(['role_permissions' => [UserType::Vocal->value => ['members.view', 'quotas.view', 'registrations.view', 'events.view']]]);

    expect(QuotaResource::canView($quota))->toBeTrue()
        ->and(RegistrationResource::canView($registration))->toBeTrue()
        ->and(EventResource::canView($event))->toBeTrue()
        ->and(QuotasRelationManager::canViewForRecord($member, ViewMember::class))->toBeTrue()
        ->and(MemberRegistrationsRelationManager::canViewForRecord($member, ViewMember::class))->toBeTrue()
        ->and(EventRegistrationsRelationManager::canViewForRecord($event, ViewEvent::class))->toBeTrue();
});

test('A02: las fichas economicas rechazan el acceso directo sin permiso de consulta', function () {
    $quota = auditDocumentQuota(Member::factory()->create());
    $registration = auditDocumentRegistration();
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    $this->get(QuotaResource::getUrl('view', ['record' => $quota], panel: 'admin'))->assertForbidden();
    $this->get(RegistrationResource::getUrl('view', ['record' => $registration], panel: 'admin'))->assertForbidden();
});

test('A10: los usuarios sin permiso administrativo no pueden acceder a la gestion de usuarios por URL', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs(User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]));

    expect(UserResource::canCreate())->toBeFalse()
        ->and(UserResource::canView($admin))->toBeFalse()
        ->and(UserResource::canEdit($admin))->toBeFalse();

    $this->get(UserResource::getUrl('create', panel: 'admin'))->assertForbidden();
    $this->get(UserResource::getUrl('view', ['record' => $admin], panel: 'admin'))->assertForbidden();
    $this->get(UserResource::getUrl('edit', ['record' => $admin], panel: 'admin'))->assertForbidden();
});

test('A10: el administrador conserva la creacion de usuarios desde Filament', function (bool $admin) {
    $user = User::factory()->create(['is_admin' => $admin, 'user_type' => $admin ? null : UserType::Administrador]);
    $this->actingAs($user);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Secretaria de prueba',
            'email' => 'secretaria@example.test',
            'password' => 'audit-password-2026',
            'password_confirmation' => 'audit-password-2026',
            'user_type' => UserType::Secretario->value,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::where('email', 'secretaria@example.test')->firstOrFail();
    expect($created->user_type)->toBe(UserType::Secretario)
        ->and($created->isAdministrator())->toBeFalse();
})->with([true, false]);
