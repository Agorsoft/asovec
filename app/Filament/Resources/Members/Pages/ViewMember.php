<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Filament\Resources\Members\MemberResource;
use App\Support\MemberPhoto;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => MemberResource::getUrl('index'))
                ->color('gray'),
            WhatsAppMemberAction::make()
                ->record(fn () => $this->getRecord()),
            Action::make('downloadPhoto')
                ->label('Descargar foto')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => MemberPhoto::previewUrl($this->record) !== null)
                ->url(fn (): string => route('members.photo.download', $this->record)),
            EditAction::make(),
        ];
    }
}
