<?php

namespace App\Filament\Resources\Registrations\Schemas;

use App\Enums\EventType;
use App\Enums\RegistrationType;
use App\Models\Event;
use App\Models\Member;
use App\Services\DirectSaleService;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class DirectSaleForm
{
    public static function isSale(Get $get): bool
    {
        return filled($get('event_id')) && Event::query()->find($get('event_id'))?->event_type === EventType::Venta;
    }

    public static function reset(Get $get, Set $set): void
    {
        foreach (DirectSaleService::QUANTITIES as $field) {
            $set($field, self::isSale($get) ? 0 : null);
        }
    }

    public static function section(): Section
    {
        return Section::make('Unidades de compra')
            ->visible(fn (Get $get): bool => self::isSale($get))
            ->description(fn (string $operation): string => $operation === 'edit' ? 'Para corregir las cantidades, cancela esta venta y registra otra.' : 'Las tarifas reducidas se limitan por socio y campaña, incluidas las compras pendientes.')
            ->schema([
                self::quantity('member_quantity', 'Tarifa socio', 'base_price'),
                self::quantity('companion_quantity', 'Tarifa acompañante', 'companion_surcharge'),
                self::quantity('non_member_quantity', 'Tarifa no socio', 'non_member_surcharge'),
            ])
            ->columns(3)
            ->columnSpanFull();
    }

    protected static function quantity(string $field, string $label, string $priceField): TextInput
    {
        $reduced = $field !== 'non_member_quantity';

        return TextInput::make($field)
            ->label($label)
            ->integer()
            ->minValue(0)
            ->default(0)
            ->required(fn (string $operation): bool => $operation !== 'edit')
            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' || ! $reduced || in_array($get('registration_type'), [RegistrationType::Socio, RegistrationType::Socio->value], true))
            ->disabled(fn (string $operation): bool => $operation === 'edit')
            ->maxValue(fn (Get $get, string $operation): ?int => $operation === 'edit' || ! $reduced ? null : self::remaining($get, $field))
            ->helperText(function (Get $get, string $operation) use ($field, $priceField, $reduced): ?string {
                if ($operation === 'edit') {
                    return 'Unidades registradas';
                }
                $event = Event::query()->find($get('event_id'));
                if (! $event) {
                    return null;
                }
                $price = (float) $event->base_price + ($priceField === 'base_price' ? 0 : (float) $event->{$priceField}) - match ($field) {
                    'member_quantity' => (float) $event->member_discount,
                    'companion_quantity' => (float) $event->companion_discount,
                    default => 0.0,
                };
                $available = $reduced ? self::remaining($get, $field).' disponibles' : 'Sin límite de tarifa';

                return number_format($price, 2, ',', '.').' € / ud. · '.$available;
            })
            ->live(debounce: 250)
            ->afterStateUpdated(fn (Get $get, Set $set) => self::syncPricing($get, $set));
    }

    protected static function remaining(Get $get, string $field): int
    {
        $event = Event::query()->find($get('event_id'));
        $member = filled($get('member_id')) ? Member::query()->find($get('member_id')) : null;

        return $event ? DirectSaleService::remaining($event, $member)[$field] : 0;
    }

    public static function syncPricing(Get $get, Set $set): void
    {
        $event = Event::query()->find($get('event_id'));
        if (! $event) {
            return;
        }
        $isMember = in_array($get('registration_type'), [RegistrationType::Socio, RegistrationType::Socio->value], true);
        $prices = DirectSaleService::pricing($event, $isMember ? max(0, (int) $get('member_quantity')) : 0, $isMember ? max(0, (int) $get('companion_quantity')) : 0, max(0, (int) $get('non_member_quantity')));
        $set('amount', number_format($prices['amount'], 2, '.', ''));
        $set('surcharge_amount', number_format($prices['surcharge_amount'], 2, '.', ''));
        $set('discount_amount', number_format($prices['discount_amount'], 2, '.', ''));
        $set('total_amount', number_format($prices['amount'] + $prices['surcharge_amount'] - $prices['discount_amount'], 2, '.', ''));
    }
}
