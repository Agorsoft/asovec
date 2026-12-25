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
                        TextEntry::make('invitation_amount')
                            ->label('Gratuidad por invitación')
                            ->money('EUR')
                            ->visible(fn (Registration $record): bool => $record->is_invitation),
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
                            ->label(fn (Registration $record): string => $record->isVentaEspecial() ? 'Comprador' : 'Participante'
                            )
                            ->state(function (Registration $record): ?string {
                                $member = $record->member;

                                if (! $member) {
                                    return null;
                                }
                                if (
                                    $record->registration_type === RegistrationType::Socio
                                    && filled($member->member_number_formatted)
                                ) {
                                    return $member->member_number_formatted
                                        .' · '.$member->full_name;
                                }

                                return $member->full_name;
                            })
                            ->placeholder('—')
                            ->columnSpan(2),
                        TextEntry::make('sponsorMember.full_name')
                            ->label('Socio patrocinador')
                            ->state(function (Registration $record): ?string {
                                $sponsor = $record->sponsorMember;
                                if (! $sponsor) {
                                    return null;
                                }

                                return filled($sponsor->member_number_formatted)
                                    ? $sponsor->member_number_formatted
                                        .' · '.$sponsor->full_name
                                    : $sponsor->full_name;
                            })
                            ->placeholder('—')
                            ->visible(fn (Registration $record): bool => $record->registration_type === RegistrationType::Acompanante
                            )
                            ->columnSpanFull(),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->placeholder('—')
                            ->badge()
                            ->color(fn (?RegistrationStatus $state): string => $state?->color() ?? 'gray')
                            ->columnSpan(1),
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
            ])
            ->columns(2);
    }
}
