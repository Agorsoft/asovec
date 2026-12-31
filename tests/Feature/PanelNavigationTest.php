<?php

use App\Enums\UserType;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FirstMemberImport;
use App\Filament\Pages\HelpPage;
use App\Filament\Pages\UpdatePage;
use App\Models\Association;
use App\Models\Member;
use App\Models\User;
use Filament\Facades\Filament;

beforeEach(function () {
    Association::factory()->create();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function asovecNavigationLabels(): array
{
    $result = [];

    foreach (Filament::getNavigation() as $group) {
        $result[$group->getLabel() ?? ''] = collect($group->getItems())
            ->map(fn ($item) => (string) $item->getLabel())
            ->values()
            ->all();
    }

    return $result;
}

test('la navegación del administrador agrupa y ordena los módulos de manera explícita', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    expect(asovecNavigationLabels())->toBe([
        '' => ['Inicio'],
        'Socios y cuotas' => ['Socios y no socios', 'Cuotas', 'Primera importación'],
        'Eventos y ventas' => ['Eventos', 'Inscripciones'],
        'Contabilidad' => ['Transacciones'],
        'Comunicaciones' => ['Centro de comunicaciones'],
        'Documentación' => ['Etiquetas postales', 'Generar documentos', 'Consentimientos'],
        'Configuración' => ['Asociación', 'Tipos de cuota', 'Plantillas'],
        'Administración del sistema' => ['Usuarios y permisos', 'Licencia', 'Copias de seguridad', 'Diagnóstico del entorno'],
    ]);
});

test('la primera importación desaparece cuando existen socios', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Member::factory()->create();

    expect(FirstMemberImport::shouldRegisterNavigation())->toBeFalse()
        ->and(asovecNavigationLabels()['Socios y cuotas'])->toBe(['Socios y no socios', 'Cuotas']);
});

test('un usuario sin privilegios no obtiene opciones de administración del sistema', function () {
    $this->actingAs(User::factory()->create([
        'is_admin' => false,
        'user_type' => UserType::Vocal,
    ]));

    expect(asovecNavigationLabels())->not->toHaveKey('Administración del sistema')
        ->and(UpdatePage::canAccess())->toBeFalse();
});

test('inicio conserva la ruta oficial del panel y las páginas del menú de usuario no pasan al lateral', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    expect(Dashboard::getUrl(panel: 'admin'))->toBe(route('filament.admin.pages.dashboard'))
        ->and(Filament::isSidebarCollapsibleOnDesktop())->toBeTrue()
        ->and(HelpPage::shouldRegisterNavigation())->toBeFalse()
        ->and(UpdatePage::shouldRegisterNavigation())->toBeFalse();

    $this->get(route('filament.admin.pages.dashboard'))
        ->assertOk()
        ->assertSee('data-asovec-sidebar-accordion', false)
        ->assertSee('data-group-label="Socios y cuotas"', false);
});
