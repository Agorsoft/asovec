<?php

namespace App\Filament\Resources\Events\Pages;

use App\Filament\Resources\Events\EventResource;
use App\Enums\RegistrationStatus;
use App\Services\EventRegistrationCsv;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ViewEvent extends ViewRecord
{
    protected static string $resource = EventResource::class;

    protected static ?string $title = 'Ver evento';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => EventResource::getUrl('index'))
                ->color('gray'),
            EditAction::make()
                ->label('Editar'),
            Action::make('exportEventRegistrations')
                ->label('Exportar inscripciones activas')
                ->icon('heroicon-o-arrow-down-tray')
                ->action(function (): StreamedResponse {
                    $event = $this->record;

                    $registrations = $event->registrations()
                        ->where('status', '!=', RegistrationStatus::Cancelada->value)
                        ->with(['member', 'sponsorMember'])
                        ->orderBy('registration_sequence')->get();

                    return EventRegistrationCsv::download($event, $registrations);
                }),
        ];
    }
}
