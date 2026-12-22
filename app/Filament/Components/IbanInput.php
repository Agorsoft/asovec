<?php

namespace App\Filament\Components;

use App\Support\Iban;
use Closure;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

final class IbanInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->label('IBAN')
            ->maxLength(255)
            ->formatStateUsing(fn (?string $state): ?string => Iban::display($state))
            ->live(onBlur: true)
            ->afterStateUpdated(fn (TextInput $component, ?string $state) => $component->state(Iban::display($state)))
            ->rules([
                fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $name): void {
                    if (! is_string($value) || ! Iban::accepts($value, $record?->getRawOriginal($name))) {
                        $fail('El IBAN no es válido. Revise el país, la longitud y los dígitos de control.');
                    }
                },
            ])
            ->dehydrateStateUsing(fn (?string $state, ?Model $record): ?string => Iban::forStorage($state, $record?->getRawOriginal($name)))
            ->copyable(copyMessage: '¡Copiado!', copyMessageDuration: 1500);
    }
}
