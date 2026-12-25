<?php

namespace App\Filament\Resources\WhatsAppTemplates\Pages;

use App\Filament\Resources\WhatsAppTemplates\WhatsAppTemplateResource;
use App\Services\WhatsAppCenter;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateWhatsAppTemplate extends CreateRecord
{
    protected static string $resource = WhatsAppTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('useExample')
                ->label('Partir de un ejemplo')
                ->color('gray')
                ->icon('heroicon-o-document-text')
                ->visible(fn (): bool => WhatsAppTemplateResource::canCreate())
                ->modalDescription('Sustituye el borrador del formulario por el ejemplo seleccionado. No se guarda hasta que confirmes la creación.')
                ->schema([
                    Select::make('example')
                        ->label('Ejemplo')
                        ->options(array_map(fn (array $template): string => $template['label'], WhatsAppCenter::templates()))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    abort_unless(WhatsAppTemplateResource::canCreate(), 403);
                    $key = $data['example'] ?? null;
                    $template = is_string($key) ? (WhatsAppCenter::templates()[$key] ?? null) : null;

                    if ($template === null) {
                        throw ValidationException::withMessages(['example' => 'Selecciona un ejemplo válido.']);
                    }

                    $this->form->fill([
                        'name' => $template['label'],
                        'message' => $template['message'],
                        'is_active' => true,
                    ]);
                }),
        ];
    }

    protected function beforeCreate(): void
    {
        abort_unless(WhatsAppTemplateResource::canCreate(), 403);
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->hidden();
    }
}
