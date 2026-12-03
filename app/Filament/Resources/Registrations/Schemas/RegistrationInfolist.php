<?php

namespace App\Filament\Resources\Registrations\Schemas;

use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Registration;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RegistrationInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos del Evento')
                    ->schema([
                        TextEntry::make('event.name')
                            ->label('Evento')
                            ->columnSpan(5),
                        TextEntry::make('registration_number')
                            ->label('Nº inscripción')
                            ->placeholder('—')
                            ->columnSpan(4),
                        TextEntry::make('registration_sequence')
                            ->label('Secuencia')
                            ->placeholder('—')
                            ->visible(false)
                            ->columnSpan(1),
                        TextEntry::make('amount')
                            ->label('Importe base')
                            ->money('EUR')
                            ->columnSpan(2),
                        TextEntry::make('surcharge_amount')
                            ->label('Recargo')
                            ->money('EUR')
                            ->columnSpan(2),
                        TextEntry::make('discount_amount')
                            ->label('Bonificación')
                            ->money('EUR')
                            ->columnSpan(2),
                        TextEntry::make('total_amount')
                            ->label('Importe total')
                            ->state(fn (Registration $record): string => $record->total_amount)
                            ->money('EUR')
                            ->columnSpan(3),
                    ])
                    ->columnSpan(1)
                    ->columns(9),
                Section::make('Datos de Inscripción')
                    ->schema([
                        TextEntry::make('registration_type')
                            ->label('Tipo de inscripción')
                            ->badge()
                            ->columnSpan(1),
                        TextEntry::make('member.full_name')
                            ->label('Participante')
                            ->placeholder('—')
                            ->columnSpan(2),
                        TextEntry::make('sponsorMember.full_name')
                            ->label('Acompañante')
                            ->placeholder('—')
                            ->visible(fn (Registration $record): bool => $record->registration_type === RegistrationType::Acompanante)
                            ->columnSpanFull(),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->placeholder('—')
                            ->badge()
                            ->color(fn (?RegistrationStatus $state): string => $state?->color() ?? 'gray')
                            ->columnSpan(1),
                        TextEntry::make('payment_method')
                            ->label('Método de pago')
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('paid_at')
                            ->label('Fecha de pago')
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(1),
                    ])
                    ->columnSpan(1)
                    ->columns(3),
                Section::make('Unidades de compra')
                    ->visible(fn (Registration $record): bool => $record->isVentaEspecial())
                    ->schema([
                        TextEntry::make('sale_member_units')->label('Socio')->state(fn (Registration $record): int => $record->saleQuantities()['member_quantity'] ?? 0),
                        TextEntry::make('sale_companion_units')->label('Acompañante')->state(fn (Registration $record): int => $record->saleQuantities()['companion_quantity'] ?? 0),
                        TextEntry::make('sale_non_member_units')->label('No socio')->state(fn (Registration $record): int => $record->saleQuantities()['non_member_quantity'] ?? 0),
                    ])->columns(3)->columnSpanFull(),
                TextEntry::make('notes')
                    ->label('Notas')
                    ->placeholder('—')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }
}
