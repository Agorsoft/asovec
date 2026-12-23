<?php

namespace App\Filament\Resources\Events\Schemas;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\Event;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class EventForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Información del Evento')
                    ->schema([
                        TextInput::make('event_code')
                            ->label('Código')
                            ->maxLength(30)
                            ->unique(ignoreRecord: true)
                            ->readOnly()
                            ->dehydrated(false)
                            ->visible(fn (string $operation): bool => $operation === 'edit')
                            ->placeholder('Se genera automáticamente')
                            ->columnSpan(1),
                        Select::make('event_type')
                            ->label('Tipo')
                            ->options(EventType::class)
                            ->default(EventType::Evento)
                            ->live()
                            ->disabled(fn (?Event $record): bool => $record?->registrations()->exists() ?? false)
                            ->required()
                            ->columnSpan(1),
                        TextInput::make('name')
                            ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Textarea::make('description')
                            ->label('Descripción')
                            ->rows(2)
                            ->columnSpanFull(),
                    ])
                    ->columnSpan(1)
                    ->columns(2),
                Section::make('Datos principales')
                    ->schema([
                        Select::make('status')
                            ->label('Estado')
                            ->options(function (?Event $record): array {
                                $options = [
                                    EventStatus::Abierto->value => 'Abierto',
                                    EventStatus::Cerrado->value => 'Cerrado',
                                    EventStatus::Finalizado->value => 'Finalizado',
                                ];
                                if ($record?->status === EventStatus::Cancelado) {
                                    $options[EventStatus::Cancelado->value] = 'Cancelado';
                                }

                                return $options;
                            })
                            ->helperText('Para cancelar el evento, utiliza la acción de su ficha.')
                            ->default(EventStatus::Abierto)
                            ->live()
                            ->required()
                            ->columnSpan(3),
                        DatePicker::make('start_date')
                            ->label('Inicio')
                            ->displayFormat('d/m/Y')
                            ->required()
                            ->columnSpan(3),
                        DatePicker::make('end_date')
                            ->label('Fin')
                            ->displayFormat('d/m/Y')
                            ->required()
                            ->columnSpan(3),
                        DatePicker::make('registration_deadline')
                            ->label('Fecha límite')
                            ->displayFormat('d/m/Y')
                            ->columnSpan(3),
                        TextInput::make('max_companions_per_member')
                            ->label('Nº Acomp.')
                            ->visible(fn (Get $get): bool => ! self::isSale($get))
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->live()
                            ->columnSpan(2),
                        TextInput::make('max_member_units')
                            ->label('Máx. Uds. Socio')
                            ->inlineLabel()
                            ->extraFieldWrapperAttributes([
                                'class' => 'wide-inline-label',
                            ])
                            ->integer()
                            ->minValue(0)
                            ->default(1)
                            ->required()
                            ->visible(fn (Get $get): bool => self::isSale($get))
                            ->columnSpan(4),
                        TextInput::make('max_companion_units')
                            ->label('Máx. Uds. Acomp.')
                            ->inlineLabel()
                            ->extraFieldWrapperAttributes([
                                'class' => 'wide-inline-label',
                            ])
                            ->integer()
                            ->minValue(0)
                            ->default(1)
                            ->required()
                            ->live()
                            ->visible(fn (Get $get): bool => self::isSale($get))
                            ->columnSpan(4),
                        TextInput::make('base_price')
                            ->label('Precio Base')
                            ->inlineLabel(fn (Get $get): bool => self::isSale($get))
                            ->extraFieldWrapperAttributes([
                                'class' => 'equal-inline-label',
                            ])
                            ->live(debounce: 250)
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->default(0)
                            ->prefix('EUR')
                            ->step('0.01')
                            ->rules(['decimal:0,2'])
                            ->maxValue(99999999.99)
                            ->columnSpan(fn (Get $get): int => self::isSale($get) ? 4 : 2),
                        TextInput::make('member_discount')
                            ->label('Bonif. Socio')
                            ->live(debounce: 250)
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): float => (float) $get('base_price'))
                            ->required()
                            ->default(0)
                            ->prefix('EUR')
                            ->step('0.01')
                            ->rules(['decimal:0,2'])
                            ->columnSpan(fn (Get $get): int => self::isSale($get) ? 3 : 2),
                        TextInput::make('companion_discount')
                            ->label('Bonif. Acomp.')
                            ->live(debounce: 250)
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): float => (float) $get('base_price'))
                            ->required()
                            ->default(0)
                            ->prefix('EUR')
                            ->step('0.01')
                            ->rules(['decimal:0,2'])
                            ->columnSpan(fn (Get $get): int => self::isSale($get) ? 3 : 2),
                        TextInput::make('companion_surcharge')
                            ->label('Rec. Acomp.')
                            ->live(debounce: 250)
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->default(0)
                            ->readOnly(fn (Get $get): bool => (int) ($get(self::isSale($get) ? 'max_companion_units' : 'max_companions_per_member') ?? 0) === 0)
                            ->prefix('EUR')
                            ->step('0.01')
                            ->rules(['decimal:0,2'])
                            ->maxValue(99999999.99)
                            ->columnSpan(fn (Get $get): int => self::isSale($get) ? 3 : 2),
                        TextInput::make('non_member_surcharge')
                            ->label('Rec. No Socio')
                            ->live(debounce: 250)
                            ->numeric()
                            ->minValue(0)
                            ->required()
                            ->default(0)
                            ->prefix('EUR')
                            ->step('0.01')
                            ->rules(['decimal:0,2'])
                            ->maxValue(99999999.99)
                            ->columnSpan(fn (Get $get): int => self::isSale($get) ? 3 : 2),
                        TextEntry::make('tariff_preview')
                            ->label('Precios resultantes por tarifa')
                            ->state(function (Get $get): string {
                                $base = (float) $get('base_price');

                                return sprintf('Socio: %s € · Acompañante: %s € · No socio: %s €',
                                    number_format($base - (float) $get('member_discount'), 2, ',', '.'),
                                    number_format($base - (float) $get('companion_discount') + (float) $get('companion_surcharge'), 2, ',', '.'),
                                    number_format($base + (float) $get('non_member_surcharge'), 2, ',', '.'),
                                );
                            })
                            ->columnSpanFull(),
                    ])
                    ->columnSpan(2)
                    ->columns(12),
                Section::make('Notas')
                    ->schema([
                        Textarea::make('notes')
                            ->label('Notas internas')
                            ->rows(2)
                            ->columnSpanFull(),
                        Textarea::make('cancellation_reason')
                            ->label('Motivo de cancelación')
                            ->rows(2)
                            ->visible(fn (Get $get): bool => ($get('status') instanceof EventStatus
                            ? $get('status')
                            : EventStatus::tryFrom((string) $get('status'))) === EventStatus::Cancelado)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull()
                    ->columns(1),
            ])->columns(3);
    }

    protected static function isSale(Get $get): bool
    {
        return in_array($get('event_type'), [EventType::Venta, EventType::Venta->value], true);
    }
}
