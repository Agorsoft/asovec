<?php

use App\Enums\UserType;
use App\Filament\Clusters\Plantillas\PlantillasCluster;
use App\Filament\Pages\WhatsAppCenterPage;
use App\Filament\Resources\WhatsAppTemplates\Pages\CreateWhatsAppTemplate;
use App\Filament\Resources\WhatsAppTemplates\Pages\EditWhatsAppTemplate;
use App\Filament\Resources\WhatsAppTemplates\Pages\ListWhatsAppTemplates;
use App\Filament\Resources\WhatsAppTemplates\WhatsAppTemplateResource;
use App\Models\Association;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\PortableBackupSchema;
use App\Services\WhatsAppCenter;
use App\Services\WhatsAppCommunication;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->association = Association::factory()->create();
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->admin);
    Http::fake();
});

function savedWhatsAppTemplate(array $attributes = []): WhatsAppTemplate
{
    return WhatsAppTemplate::query()->create([
        'name' => 'Aviso de prueba',
        'message' => 'Hola {nombre}. Saludos desde {asociacion}.',
        'is_active' => true,
        ...$attributes,
    ]);
}

test('la tabla de plantillas parte vacía y pertenece a los datos de las copias portables', function () {
    expect(WhatsAppTemplateResource::getCluster())->toBe(PlantillasCluster::class)
        ->and(PortableBackupSchema::TABLES)->toContain('whatsapp_templates')
        ->and(PortableBackupSchema::RUNTIME)->not->toContain('whatsapp_templates')
        ->and(Schema::hasColumns('whatsapp_templates', ['id', 'name', 'message', 'is_active', 'created_at', 'updated_at']))->toBeTrue()
        ->and(WhatsAppTemplate::query()->count())->toBe(0);
});

test('la configuración permite crear consultar editar y archivar una plantilla de texto', function () {
    Livewire::test(CreateWhatsAppTemplate::class)
        ->fillForm([
            'name' => 'Circular de prueba',
            'message' => 'Hola {nombre_completo}.',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $template = WhatsAppTemplate::query()->sole();

    expect($template->message)->toBe('Hola {nombre_completo}.')
        ->and($template->is_active)->toBeTrue();

    $this->get(WhatsAppTemplateResource::getUrl('view', ['record' => $template], panel: 'admin'))->assertOk();

    Livewire::test(EditWhatsAppTemplate::class, ['record' => $template->id])
        ->fillForm([
            'name' => 'Circular actualizada',
            'message' => 'Hola {nombre}.',
            'is_active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect($template->fresh()->name)->toBe('Circular actualizada')
        ->and($template->fresh()->message)->toBe('Hola {nombre}.')
        ->and($template->fresh()->is_active)->toBeFalse()
        ->and(WhatsAppTemplateResource::canDelete($template))->toBeFalse()
        ->and(WhatsAppTemplateResource::canDeleteAny())->toBeFalse();
});

test('se puede partir de un ejemplo sin guardar hasta confirmar', function () {
    Livewire::test(CreateWhatsAppTemplate::class)
        ->callAction('useExample', data: ['example' => 'renewal'])
        ->assertSet('data.name', 'Recordatorio de renovación')
        ->assertSet('data.message', WhatsAppCenter::templates()['renewal']['message'])
        ->assertSet('data.is_active', true);

    expect(WhatsAppTemplate::query()->count())->toBe(0);
});

test('la duplicación conserva el texto pero genera un registro nuevo archivado', function () {
    $template = savedWhatsAppTemplate();
    $action = TestAction::make('duplicate')->table($template);

    Livewire::test(ListWhatsAppTemplates::class)
        ->assertActionVisible($action)
        ->callAction($action, data: ['name' => 'Copia para revisar'])
        ->assertNotified('Plantilla duplicada');

    $copy = WhatsAppTemplate::query()->where('name', 'Copia para revisar')->firstOrFail();

    expect($copy->id)->not->toBe($template->id)
        ->and($copy->message)->toBe($template->message)
        ->and($copy->is_active)->toBeFalse()
        ->and($template->fresh()->is_active)->toBeTrue()
        ->and(WhatsAppCenter::templateMessage($this->admin, 'saved:'.$copy->id))->toBeNull();

    Livewire::test(ListWhatsAppTemplates::class)
        ->callAction(TestAction::make('reactivate')->table($copy))
        ->assertNotified('Plantilla reactivada');

    expect($copy->fresh()->is_active)->toBeTrue();
    Livewire::test(ListWhatsAppTemplates::class)
        ->callAction(TestAction::make('archive')->table($copy->fresh()))
        ->assertNotified('Plantilla archivada');
    expect($copy->fresh()->is_active)->toBeFalse()
        ->and(WhatsAppTemplate::query()->count())->toBe(2);

    Http::assertNothingSent();
});

test('el formulario rechaza plantillas inválidas y nombres repetidos', function () {
    savedWhatsAppTemplate();

    Livewire::test(CreateWhatsAppTemplate::class)
        ->fillForm(['name' => 'Aviso de prueba', 'message' => 'Hola {desconocido}'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'unique', 'message']);

    expect(WhatsAppTemplate::query()->count())->toBe(1);
});

test('el modelo también rechaza plantillas inválidas fuera del formulario', function (mixed $message) {
    expect(fn () => savedWhatsAppTemplate(['message' => $message]))
        ->toThrow(ValidationException::class);

    expect(WhatsAppTemplate::query()->count())->toBe(0);
})->with([
    'vacío' => [''],
    'variable desconocida' => ['Hola {email}'],
    'llave incompleta' => ['Hola {nombre'],
    'demasiado largo' => [str_repeat('a', 1001)],
    'carácter de control' => ["Hola\0"],
]);

test('el centro conserva los ejemplos y carga solo las plantillas activas sin modificar la base', function () {
    $active = savedWhatsAppTemplate(['name' => 'Circular activa']);
    $archived = savedWhatsAppTemplate(['name' => 'Circular archivada', 'is_active' => false]);

    $page = Livewire::test(WhatsAppCenterPage::class)
        ->assertSee('Ejemplo · Mensaje general')
        ->assertSee('Circular activa')
        ->assertDontSee('Circular archivada')
        ->set('template', 'saved:'.$active->id)
        ->call('loadTemplate')
        ->assertSet('draft', $active->message)
        ->set('draft', 'Una modificación temporal');

    expect($active->fresh()->message)->toBe($active->message);

    $active->update(['is_active' => false]);
    $page->call('loadTemplate')
        ->assertHasErrors('draft')
        ->assertSet('draft', 'Una modificación temporal');

    $page->set('template', 'saved:'.$archived->id)
        ->call('loadTemplate')
        ->assertHasErrors('draft');

    Http::assertNothingSent();
});

test('las plantillas adulteradas no se cargan aunque la fila siga activa', function () {
    $template = savedWhatsAppTemplate();
    DB::table('whatsapp_templates')->where('id', $template->id)->update(['message' => 'Hola {secreto}']);

    expect(WhatsAppCenter::templateMessage($this->admin, 'saved:'.$template->id))->toBeNull()
        ->and(WhatsAppCenter::templateMessage($this->admin, 'saved:999999'))->toBeNull();
});

test('el permiso de comunicación concede utilización de las activas sin acceso a su gestión', function () {
    $template = savedWhatsAppTemplate();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->actingAs($user);
    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view', WhatsAppCommunication::PERMISSION]]]);

    expect(WhatsAppTemplateResource::canViewAny())->toBeFalse()
        ->and(WhatsAppTemplateResource::canCreate())->toBeFalse()
        ->and(WhatsAppTemplateResource::canEdit($template))->toBeFalse()
        ->and(WhatsAppCenter::templateMessage($user, 'saved:'.$template->id))->toBe($template->message);

    $this->get(WhatsAppTemplateResource::getUrl('index', panel: 'admin'))->assertForbidden();
    $this->get(WhatsAppTemplateResource::getUrl('create', panel: 'admin'))->assertForbidden();
    $this->get(WhatsAppTemplateResource::getUrl('edit', ['record' => $template], panel: 'admin'))->assertForbidden();
    $this->get(WhatsAppTemplateResource::getUrl('view', ['record' => $template], panel: 'admin'))->assertForbidden();

    Livewire::test(WhatsAppCenterPage::class)
        ->set('template', 'saved:'.$template->id)
        ->call('loadTemplate')
        ->assertSet('draft', $template->message);

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['members.view']]]);

    expect(WhatsAppCenter::templateMessage($user, 'saved:'.$template->id))->toBeNull()
        ->and(WhatsAppCenter::templateOptions($user))->toBe([]);
});

test('los permisos de consulta creación y edición son independientes', function () {
    $template = savedWhatsAppTemplate();
    $user = User::factory()->create(['is_admin' => false, 'user_type' => UserType::Vocal]);
    $this->actingAs($user);

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['whatsapp_templates.view']]]);
    $this->get(WhatsAppTemplateResource::getUrl('index', panel: 'admin'))->assertOk();

    Livewire::test(ListWhatsAppTemplates::class)
        ->assertCanSeeTableRecords([$template])
        ->assertActionHidden(TestAction::make('duplicate')->table($template))
        ->assertActionHidden(TestAction::make('archive')->table($template));

    expect(WhatsAppTemplateResource::canCreate())->toBeFalse()
        ->and(WhatsAppTemplateResource::canEdit($template))->toBeFalse()
        ->and(WhatsAppCenter::templateMessage($user, 'saved:'.$template->id))->toBeNull();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['whatsapp_templates.view', 'whatsapp_templates.create']]]);

    expect(WhatsAppTemplateResource::canCreate())->toBeTrue()
        ->and(WhatsAppTemplateResource::canEdit($template))->toBeFalse();

    $this->association->update(['role_permissions' => [UserType::Vocal->value => ['whatsapp_templates.view', 'whatsapp_templates.edit']]]);

    expect(WhatsAppTemplateResource::canCreate())->toBeFalse()
        ->and(WhatsAppTemplateResource::canEdit($template))->toBeTrue()
        ->and(WhatsAppTemplateResource::canDelete($template))->toBeFalse();
});
