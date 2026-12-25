<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Schemas\NonMemberInfolist;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

class ViewNonMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    public function infolist(Schema $schema): Schema
    {
        return NonMemberInfolist::configure($schema);
    }

    public function getTitle(): string|Htmlable
    {
        return trim("{$this->record->first_name} {$this->record->last_name}") ?: 'No Socio';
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
                ->visible(fn (): bool => $this->record->isNoSocio()
                    && MemberResource::canEdit($this->record)
                )
                ->url(fn (): string => MemberResource::getUrl('convert-non-member', [
                    'record' => $this->record,
                ])
                ),
            WhatsAppMemberAction::make()
                ->record(fn () => $this->getRecord()),
            Action::make('edit')
                ->label('Editar')
                ->icon('heroicon-o-pencil-square')
                ->url(fn (): string => MemberResource::getUrl('edit-non-member', ['record' => $this->record])),
        ];
    }
}
