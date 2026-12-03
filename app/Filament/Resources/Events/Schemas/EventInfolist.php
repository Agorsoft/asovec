<?php

namespace App\Filament\Resources\Events\Schemas;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\Event;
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
                            ->badge()
                            ->color(fn (EventStatus $state): string => $state->color())
                            ->columnSpan(1),
                        TextEntry::make('start_date')
                            ->label('Inicio')
                            ->date('d/m/Y')
                            ->columnSpan(1),
                        TextEntry::make('end_date')
                            ->label('Fin')
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('registration_deadline')
                            ->label('Límite inscripción')
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('max_companions_per_member')
                            ->label('Máx. acompañantes')
                            ->visible(fn (Event $record): bool => $record->event_type !== EventType::Venta)
                            ->columnSpan(1),
                        TextEntry::make('max_member_units')
                            ->label('Máx. unidades socio')
                            ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta),
                        TextEntry::make('max_companion_units')
                            ->label('Máx. unidades acompañante')
                            ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta),
                        TextEntry::make('base_price')
                            ->label('Precio base')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('member_discount')->label('Bonificación socio')->money('EUR'),
                        TextEntry::make('companion_discount')->label('Bonificación acompañante')->money('EUR'),
                        TextEntry::make('companion_surcharge')
                            ->label('Recargo acompañante')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('non_member_surcharge')
                            ->label('Recargo no socio')
                            ->money('EUR')
                            ->columnSpan(1),
                    ])
                    ->columnSpan(2)
                    ->columns(4),
                Section::make('Bonificaciones concedidas')
                    ->schema([
                        TextEntry::make('confirmed_discounts')->label('Inscripciones confirmadas')->money('EUR')
                            ->state(fn (Event $record): float => (float) $record->registrations()->where('status', \App\Enums\RegistrationStatus::Confirmada->value)->sum('discount_amount')),
                        TextEntry::make('pending_discounts')->label('Inscripciones pendientes')->money('EUR')
                            ->state(fn (Event $record): float => (float) $record->registrations()->where('status', \App\Enums\RegistrationStatus::Pendiente->value)->sum('discount_amount')),
                    ])->columns(2)->columnSpanFull(),
                Section::make('Resumen de ventas')
                    ->visible(fn (Event $record): bool => $record->event_type === EventType::Venta)
                    ->schema([
                        TextEntry::make('sale_summary')
                            ->hiddenLabel()
                            ->state(function (Event $record): string {
                                $quantities = ['member_quantity' => 0, 'companion_quantity' => 0, 'non_member_quantity' => 0];
                                $collected = 0;
                                $pending = 0;
                                foreach ($record->registrations()->where('status', '!=', \App\Enums\RegistrationStatus::Cancelada->value)->get() as $sale) {
                                    $sale->setRelation('event', $record);
                                    foreach ($sale->saleQuantities() as $field => $count) {
                                        $quantities[$field] += $count;
                                    }
                                    if ($sale->status === \App\Enums\RegistrationStatus::Confirmada) {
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
