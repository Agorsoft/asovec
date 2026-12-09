<?php

use App\Enums\UserType;
use App\Filament\Pages\EnvironmentDiagnosticsPage;
use App\Models\Association;
use App\Models\User;
use App\Services\EnvironmentDiagnostics;
use Livewire\Livewire;

it('restricts environment diagnostics to administrators', function () {
    Association::factory()->create();
    expect(EnvironmentDiagnosticsPage::canAccess())->toBeFalse();
    $this->actingAs(User::factory()->create([
        'is_admin' => false,
        'user_type' => UserType::Secretario,
    ]));
    expect(EnvironmentDiagnosticsPage::canAccess())->toBeFalse();
    $this->get(EnvironmentDiagnosticsPage::getUrl(panel: 'admin'))
        ->assertForbidden();
});

it('shows diagnostic results only after an administrator requests them', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $rows = [['group' => 'Aplicación', 'label' => 'PHP web', 'status' => 'ok', 'detail' => 'Prueba']];
    $this->mock(EnvironmentDiagnostics::class, function ($mock) use ($rows) {
        $mock->shouldReceive('report')->once()->andReturn($rows);
    });
    Livewire::test(EnvironmentDiagnosticsPage::class)
        ->assertSet('results', [])
        ->call('runDiagnostics')
        ->assertSet('results', $rows)
        ->assertSee('Comprobado');
});
