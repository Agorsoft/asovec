<?php

namespace App\Filament\Resources\Events\Schemas;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;

class EventInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Información del Evento')
                    ->schema([
                        TextEntry::make('event_code')
                            ->label('Código')
                            ->columnSpan(1),
                        TextEntry::make('event_type')
                            ->label('Tipo')
                            ->columnSpan(1),
                        TextEntry::make('name')
                            ->label('Nombre')
                            ->weight(FontWeight::Bold)
                            ->size(TextSize::Medium)
                            ->color('primary')
                            ->columnSpanFull(),
                        TextEntry::make('description')
                            ->label('Descripción')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columnSpan(1)
                    ->columns(2),
                Section::make('Datos principales')
                    ->schema([
                        TextEntry::make('status')
                            ->label('Estado')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->badge()
                            ->color(fn (EventStatus $state): string => $state->color())
                            ->columnSpan(3),
                        TextEntry::make('start_date')
                            ->label('Inicio')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->date('d/m/Y')
                            ->columnSpan(3),
                        TextEntry::make('end_date')
                            ->label('Fin')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(3),
                        TextEntry::make('registration_deadline')
                            ->label('Límite inscripción')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(3),
                        TextEntry::make('max_companions_per_member')
                            ->label('Nº Acomp.')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->visible(fn (Event $record): bool => $record->event_type !== EventType::Venta)
                            ->columnSpan(2),
                        TextEntry::make('max_member_units')
                            ->label('Máx. Uds. Socio')
                            ->inlineLabel()
                            ->extraEntryWrapperAttributes([
                                'class' => 'wide-inline-label bordered-entry',
                            ])
                            ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta)
                            ->columnSpan(4),
                        TextEntry::make('max_companion_units')
                            ->label('Máx. Uds. Acomp.')
                            ->inlineLabel()
                            ->extraEntryWrapperAttributes([
                                'class' => 'wide-inline-label bordered-entry',
                            ])
                            ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta)
                            ->columnSpan(4),
                        TextEntry::make('base_price')
                            ->label('Precio base')
                            ->inlineLabel(fn (Event $record): bool => $record->event_type === EventType::Venta)
                            ->extraEntryWrapperAttributes([
                                'class' => 'equal-inline-label bordered-entry',
                            ])
                            ->money('EUR')
                            ->columnSpan(fn (Event $record): int => $record->event_type === EventType::Venta ? 4 : 2),
                        TextEntry::make('member_discount')
                            ->label('Bonif. Socio')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->money('EUR')
                            ->columnSpan(fn (Event $record): int => $record->event_type === EventType::Venta ? 3 : 2),
                        TextEntry::make('companion_discount')
                            ->label('Bonif. Acomp.')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->money('EUR')
                            ->columnSpan(fn (Event $record): int => $record->event_type === EventType::Venta ? 3 : 2),
                        TextEntry::make('companion_surcharge')
                            ->label('Rec. Acomp.')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->money('EUR')
                            ->columnSpan(fn (Event $record): int => $record->event_type === EventType::Venta ? 3 : 2),
                        TextEntry::make('non_member_surcharge')
                            ->label('Rec. No Socio')
                            ->extraEntryWrapperAttributes([
                                'class' => 'bordered-entry',
                            ])
                            ->money('EUR')
                            ->columnSpan(fn (Event $record): int => $record->event_type === EventType::Venta ? 3 : 2),
                    ])
                    ->columnSpan(2)
                    ->columns(12),
                Section::make('Bonificaciones concedidas')
                    ->schema([
                        TextEntry::make('confirmed_discounts')->label('Inscripciones confirmadas')->money('EUR')
                            ->state(fn (Event $record): float => (float) $record->registrations()->where('status', RegistrationStatus::Confirmada->value)->sum('discount_amount')),
                        TextEntry::make('pending_discounts')->label('Inscripciones pendientes')->money('EUR')
                            ->state(fn (Event $record): float => (float) $record->registrations()->where('status', RegistrationStatus::Pendiente->value)->sum('discount_amount')),
                    ])->columns(2)->columnSpanFull(),
                Section::make('Invitaciones')
                    ->visible(fn (Event $record): bool => $record->event_type === EventType::Evento)
                    ->schema([
                        TextEntry::make('confirmed_invitations')->label('Invitaciones confirmadas')
                            ->state(fn (Event $record): int => $record->registrations()->where('status', RegistrationStatus::Confirmada->value)->where('is_invitation', true)->count()),
                        TextEntry::make('confirmed_invitation_amount')->label('Importe exento confirmado')->money('EUR')
                            ->state(fn (Event $record): float => (float) $record->registrations()->where('status', RegistrationStatus::Confirmada->value)->selectRaw('COALESCE(SUM('.Registration::INVITATION_AMOUNT_SQL.'), 0) as aggregate')->value('aggregate')),
                        TextEntry::make('pending_invitations')->label('Invitaciones pendientes')
                            ->state(fn (Event $record): int => $record->registrations()->where('status', RegistrationStatus::Pendiente->value)->where('is_invitation', true)->count()),
                    ])->columns(3)->columnSpanFull(),
                Section::make('Resumen de ventas')
                    ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta)
                    ->schema([
                        TextEntry::make('sale_summary')
                            ->hiddenLabel()
                            ->state(function (Event $record): string {
                                $quantities = ['member_quantity' => 0, 'companion_quantity' => 0, 'non_member_quantity' => 0];
                                $collected = 0;
                                $pending = 0;
                                foreach ($record->registrations()->where('status', '!=', RegistrationStatus::Cancelada->value)->get() as $sale) {
                                    $sale->setRelation('event', $record);
                                    foreach ($sale->saleQuantities() as $field => $count) {
                                        $quantities[$field] += $count;
                                    }
                                    if ($sale->status === RegistrationStatus::Confirmada) {
                                        $collected += (float) $sale->total_amount;
                                    } else {
                                        $pending += (float) $sale->total_amount;
                                    }
                                }

                                return sprintf('%d unidades activas · Socio: %d · Acompañante: %d · No socio: %d | Cobrado: %s € · Pendiente: %s €', array_sum($quantities), $quantities['member_quantity'], $quantities['companion_quantity'], $quantities['non_member_quantity'], number_format($collected, 2, ',', '.'), number_format($pending, 2, ',', '.'));
                            }),
                    ])->columnSpanFull(),
                Section::make('Notas')
                    ->schema([
                        TextEntry::make('notes')
                            ->label('Notas')
                            ->placeholder('—')
                            ->columnSpanFull(),
                        TextEntry::make('cancellation_reason')
                            ->label('Motivo de cancelación')
                            ->placeholder('—')
                            ->visible(fn (Get $get): bool => ($get('status') instanceof EventStatus
                            ? $get('status')
                            : EventStatus::tryFrom((string) $get('status'))) === EventStatus::Cancelado)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull()
                    ->columns(1),
            ])->columns(3);
    }
}
