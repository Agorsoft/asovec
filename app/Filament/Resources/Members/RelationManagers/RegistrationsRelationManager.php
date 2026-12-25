<?php

namespace App\Filament\Resources\Members\RelationManagers;

use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Filament\Actions\WhatsAppRecordAction;
use App\Models\Registration;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class RegistrationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Inscripciones';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (User::current()?->hasPermission('registrations.view') ?? false)
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos de Inscripción')
                    ->schema([
                        TextEntry::make('registration_number')
                            ->label('Nº inscripción')
                            ->placeholder('—')
                            ->columnSpanFull(),
                        TextEntry::make('member.full_name')
                            ->label('Participante')
                            ->placeholder('—')
                            ->columnSpan(3),
                        TextEntry::make('registration_type')
                            ->label('Tipo de inscripción')
                            ->badge()
                            ->columnSpan(2),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->placeholder('—')
                            ->badge()
                            ->color(fn (?RegistrationStatus $state): string => $state?->color() ?? 'gray')
                            ->columnSpan(1),
                        TextEntry::make('sponsorMember.full_name')
                            ->label('Patrocinador')
                            ->placeholder('—')
                            ->visible(fn (Registration $record): bool => $record->registration_type === RegistrationType::Acompanante)
                            ->columnSpanFull(),
                        TextEntry::make('payment_method')
                            ->label('Método de pago')
                            ->state(fn (Registration $record): ?string => $record->is_invitation ? 'Invitación (sin cobro)' : $record->payment_method)
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('paid_at')
                            ->label(fn (Registration $record): string => $record->is_invitation ? 'Fecha de confirmación' : 'Fecha de pago')
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('amount')
                            ->label('Importe base')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('surcharge_amount')
                            ->label('Recargo')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('discount_amount')
                            ->label('Bonificación')
                            ->money('EUR'),
                        TextEntry::make('invitation_amount')
                            ->label('Gratuidad por invitación')
                            ->money('EUR')
                            ->visible(fn (Registration $record): bool => $record->is_invitation),
                        TextEntry::make('total_amount')
                            ->label('Importe total')
                            ->state(fn (Registration $record): string => $record->total_amount)
                            ->money('EUR')
                            ->weight(FontWeight::Bold)
                            ->columnSpan(1),
                    ])
                    ->columnSpan(1)
                    ->columns(6),
                Section::make('Invitación')
                    ->visible(fn (Registration $record): bool => $record->is_invitation)
                    ->schema([
                        TextEntry::make('invitation_reason')->label('Motivo')->placeholder('—'),
                        TextEntry::make('invitationAuthor.name')->label('Autorizada por')->placeholder('—'),
                    ])->columns(2)->columnSpanFull(),
                TextEntry::make('notes')
                    ->label('Notas')
                    ->placeholder('—')
                    ->columnSpanFull(),
            ])->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('registration_number')
            ->columns([
                TextColumn::make('event.name')
                    ->label('Evento')
                    ->searchable(),
                TextColumn::make('registration_type')
                    ->label('Tipo')
                    ->badge(),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (RegistrationStatus $state): string => $state->color()),
                TextColumn::make('amount')
                    ->label('Base')
                    ->money('EUR'),
                TextColumn::make('surcharge_amount')
                    ->label('Recargo')
                    ->money('EUR'),
                TextColumn::make('discount_amount')->label('Bonificación')->money('EUR'),
                TextColumn::make('invitation_amount')
                    ->label('Invitación')
                    ->state(fn (Registration $record): ?string => $record->is_invitation ? $record->invitation_amount : null)
                    ->money('EUR')
                    ->badge()
                    ->color('info')
                    ->placeholder('—'),
                TextColumn::make('total_amount')->label('Total')->money('EUR'),
                TextColumn::make('paid_at')
                    ->label('Pagada')
                    ->state(fn (Registration $record) => $record->is_invitation ? null : $record->paid_at)
                    ->date('d/m/Y')
                    ->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('is_invitation')
                    ->label('Invitaciones')
                    ->trueLabel('Solo invitaciones')
                    ->falseLabel('Sin invitación')
                    ->placeholder('Todas'),
                SelectFilter::make('status')
                    ->options(RegistrationStatus::class),
            ])
            ->headerActions([
                CreateAction::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                WhatsAppRecordAction::make(),
                ActionGroup::make([
                    Action::make('printReceiptFull')
                        ->label('Recibo completo')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'full',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printReceiptAssociation')
                        ->label('Recibo de asociación')
                        ->icon('heroicon-o-building-office-2')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'association',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printReceiptParticipant')
                        ->label('Recibo de participante')
                        ->icon('heroicon-o-user')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'member',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printRefundReceipt')
                        ->label('Nota de devolución')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('warning')
                        ->visible(fn (Registration $record): bool => $record->canPrintRefundReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'refund',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printRefundReceiptAssociation')
                        ->label('Nota de asociación')
                        ->icon('heroicon-o-building-office-2')
                        ->color('warning')
                        ->visible(fn (Registration $record): bool => $record->canPrintRefundReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'refund_association',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printRefundReceiptParticipant')
                        ->label('Nota de participante')
                        ->icon('heroicon-o-user')
                        ->color('warning')
                        ->visible(fn (Registration $record): bool => $record->canPrintRefundReceipt())
                        ->url(fn (Registration $record): string => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'refund_member',
                        ]))
                        ->openUrlInNewTab(),
                ])
                    ->label('Imprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->button(),
                EditAction::make(),
            ]);
    }
}
