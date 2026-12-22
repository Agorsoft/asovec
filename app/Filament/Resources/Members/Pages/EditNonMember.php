<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Schemas\NonMemberForm;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

class EditNonMember extends EditRecord
{
    protected static string $resource = MemberResource::class;

    private bool $optInNewlyActivated = false;

    protected function getAllRelationManagers(): array
    {
        return [];
    }

    public function form(Schema $schema): Schema
    {
        return NonMemberForm::configure($schema);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Editar No Socio: '.trim("{$this->record->first_name} {$this->record->last_name}");
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => MemberResource::getUrl('index'))
                ->color('gray'),
            Action::make('pasarASocio')
                ->label('Pasar a Socio')
                ->icon('heroicon-o-arrow-up-circle')
                ->color('success')
                ->visible(fn (): bool =>
                    $this->record->isNoSocio()
                    && MemberResource::canEdit($this->record)
                )
                ->url(fn (): string =>
                    MemberResource::getUrl('convert-non-member', [
                        'record' => $this->record,
                    ])
                ),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->previousUrl ?? MemberResource::getUrl('index');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->optInNewlyActivated =
            (! $this->record->whatsapp_opt_in && (bool) ($data['whatsapp_opt_in'] ?? false)) ||
            (! $this->record->sms_opt_in && (bool) ($data['sms_opt_in'] ?? false)) ||
            (! $this->record->email_opt_in && (bool) ($data['email_opt_in'] ?? false));

        return $data;
    }

    protected function afterSave(): void
    {
        $this->maybeNotifyPrintConsent();
    }

    private function maybeNotifyPrintConsent(): void
    {
        if (! $this->optInNewlyActivated) {
            return;
        }

        Notification::make()
            ->info()
            ->title('¿Imprimir hoja de consentimiento?')
            ->body('Se han activado nuevas preferencias de comunicación. ¿Deseas imprimir la hoja de consentimiento para que el interesado la firme?')
            ->persistent()
            ->actions([
                Action::make('print')
                    ->label('Imprimir')
                    ->button()
                    ->url(route('members.consent.print', $this->record), shouldOpenInNewTab: true),
                Action::make('skip')
                    ->label('Omitir')
                    ->close(),
            ])
            ->send();
    }

}
