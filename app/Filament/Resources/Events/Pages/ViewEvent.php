<?php

namespace App\Filament\Resources\Events\Pages;

use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Filament\Resources\Events\EventResource;
use App\Models\User;
use App\Services\EventRegistrationCsv;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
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
            Action::make('exportEventRegistrations')
                ->label('Exportar inscripciones activas')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => User::current()?->hasPermission('registrations.view') ?? false)
                ->action(function (): StreamedResponse {
                    abort_unless(User::current()?->hasPermission('registrations.view'), 403);

                    $event = $this->record;

                    $registrations = $event->registrations()
                        ->where('status', '!=', RegistrationStatus::Cancelada->value)
                        ->with(['member', 'sponsorMember'])
                        ->orderBy('registration_sequence')->get();

                    return EventRegistrationCsv::download($event, $registrations);
                }),
            EditAction::make()
                ->label('Editar'),
            Action::make('cancelEvent')
                ->label('Cancelar evento')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => EventResource::canEdit($this->getRecord())
                    && in_array($this->getRecord()->status, [
                        EventStatus::Abierto,
                        EventStatus::Cerrado,
                    ], true)
                )
                ->requiresConfirmation()
                ->modalHeading('Cancelar evento')
                ->modalDescription(
                    'Se cancelarán todas las inscripciones activas '
                    .'y se registrarán las devoluciones correspondientes '
                    .'a los importes cobrados. '
                    .'El historial contable se conservará.'
                )
                ->modalSubmitActionLabel('Cancelar evento')
                ->modalCancelActionLabel('Volver')
                ->schema([
                    Textarea::make('cancellation_reason')
                        ->label('Motivo de cancelación')
                        ->required()
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    $event = $this->getRecord();

                    abort_unless(EventResource::canEdit($event), 403);

                    $event->refresh();

                    if (! in_array($event->status, [
                        EventStatus::Abierto,
                        EventStatus::Cerrado,
                    ], true)) {
                        return;
                    }

                    $event->update([
                        'status' => EventStatus::Cancelado,
                        'cancellation_reason' => $data['cancellation_reason'],
                    ]);

                    Notification::make()
                        ->success()
                        ->title('Evento cancelado correctamente')
                        ->body('Se han cancelado las inscripciones y registrado las devoluciones correspondientes.')
                        ->send();

                    $this->redirect(EventResource::getUrl('view', [
                        'record' => $event,
                    ]));
                }),
        ];
    }
}
