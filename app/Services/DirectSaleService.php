<?php

namespace App\Services;

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use Illuminate\Validation\ValidationException;

class DirectSaleService
{
    public const QUANTITIES = ['member_quantity', 'companion_quantity', 'non_member_quantity'];

    public static function eligible(?Member $member): bool
    {
        return $member?->member_type === MemberType::Socio && $member->status === MemberStatus::Activo;
    }

    /** Pending and confirmed purchases consume allowances. Legacy sales count as one unit. */
    public static function remaining(Event $event, ?Member $member, bool $lock = false, ?Registration $exclude = null): array
    {
        if (! self::eligible($member)) {
            return ['member_quantity' => 0, 'companion_quantity' => 0];
        }

        $purchases = $event->registrations()
            ->where('status', '!=', RegistrationStatus::Cancelada->value)
            ->where(function ($query) use ($member): void {
                $query->where('member_id', $member->id)->orWhere('sponsor_member_id', $member->id);
            });
        if ($exclude) {
            $purchases->where('registrations.id', '!=', $exclude->getKey());
        }
        if ($lock) {
            $purchases->lockForUpdate();
        }

        $usedMember = 0;
        $usedCompanion = 0;
        foreach ($purchases->get() as $purchase) {
            if ($purchase->member_quantity === null) {
                $usedMember += (int) ((int) $purchase->member_id === (int) $member->id && $purchase->registration_type === RegistrationType::Socio);
                $usedCompanion += (int) ((int) $purchase->sponsor_member_id === (int) $member->id && $purchase->registration_type === RegistrationType::Acompanante);
            } elseif ((int) $purchase->member_id === (int) $member->id) {
                $usedMember += $purchase->member_quantity;
                $usedCompanion += $purchase->companion_quantity;
            }
        }

        return [
            'member_quantity' => max(0, (int) $event->max_member_units - $usedMember),
            'companion_quantity' => max(0, (int) $event->max_companion_units - $usedCompanion),
        ];
    }

    public static function pricing(Event $event, int $member, int $companion, int $nonMember): array
    {
        $base = (int) round((float) $event->base_price * 100);
        $companionExtra = (int) round((float) $event->companion_surcharge * 100);
        $nonMemberExtra = (int) round((float) $event->non_member_surcharge * 100);

        $memberDiscount = (int) round((float) $event->member_discount * 100);
        $companionDiscount = (int) round((float) $event->companion_discount * 100);

        return [
            'discount_amount' => ($member * $memberDiscount + $companion * $companionDiscount) / 100,
            'amount' => ($member + $companion + $nonMember) * $base / 100,
            'surcharge_amount' => ($companion * $companionExtra + $nonMember * $nonMemberExtra) / 100,
        ];
    }

    public static function canEdit(?Registration $record): bool
    {
        return $record !== null && $record->status === RegistrationStatus::Pendiente
            && $record->member_quantity !== null
            && $record->unit_base_price !== null
            && $record->unit_companion_surcharge !== null
            && $record->unit_non_member_surcharge !== null;
    }

    public static function historicalEvent(Event $event, Registration $record): Event
    {
        $snapshot = clone $event;

        return $snapshot->forceFill([
            'base_price' => $record->unit_base_price,
            'member_discount' => $record->unit_member_discount ?? 0,
            'companion_discount' => $record->unit_companion_discount ?? 0,
            'companion_surcharge' => $record->unit_companion_surcharge,
            'non_member_surcharge' => $record->unit_non_member_surcharge,
        ]);
    }

    /** Called under the event row lock, before allocating the registration number. */
    public static function prepare(Registration $registration, Event $event, Member $member, ?Registration $original = null): void
    {
        $type = $registration->registration_type;
        if (! in_array($type, [RegistrationType::Socio, RegistrationType::NoSocio], true)) {
            throw ValidationException::withMessages(['registration_type' => 'Selecciona socio o no socio como comprador.']);
        }
        $isMember = $member->member_type === MemberType::Socio && $member->status !== MemberStatus::Baja;
        // A pending member can also buy as NoSocio, without access to reduced tariffs.
        if (! $original && (($type === RegistrationType::Socio && ! $isMember)
            || ($type === RegistrationType::NoSocio && self::eligible($member)))) {
            throw ValidationException::withMessages(['member_id' => 'El comprador no corresponde al tipo seleccionado.']);
        }

        // Preserve compatibility with callers creating a single-unit sale without quantities.
        if (! $original && collect(self::QUANTITIES)->every(fn (string $field): bool => $registration->getAttribute($field) === null)) {
            $registration->member_quantity = $type === RegistrationType::Socio ? 1 : 0;
            $registration->companion_quantity = 0;
            $registration->non_member_quantity = $type === RegistrationType::NoSocio ? 1 : 0;
        }
        foreach (self::QUANTITIES as $field) {
            $raw = $registration->getAttributes()[$field] ?? 0;
            if (filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]) === false) {
                throw ValidationException::withMessages([$field => 'Introduce una cantidad entera no negativa.']);
            }
            $registration->{$field} = (int) $raw;
        }

        if (array_sum(array_map(fn ($field) => $registration->{$field}, self::QUANTITIES)) === 0) {
            throw ValidationException::withMessages(['non_member_quantity' => 'Introduce al menos una unidad.']);
        }
        $remaining = self::remaining($event, $member, lock: true, exclude: $original);
        if ($type === RegistrationType::NoSocio) {
            $remaining = array_fill_keys(array_keys($remaining), 0);
        }
        foreach ($remaining as $field => $available) {
            if ($registration->{$field} > $available) {
                throw ValidationException::withMessages([$field => "Solo quedan {$available} unidades disponibles para esta tarifa."]);
            }
        }
        if ($original) {
            $event = self::historicalEvent($event, $original);
        }
        $prices = self::pricing($event, $registration->member_quantity, $registration->companion_quantity, $registration->non_member_quantity);
        if (min((float) $event->base_price, (float) $event->companion_surcharge, (float) $event->non_member_surcharge) < 0
            || min((float) $event->member_discount, (float) $event->companion_discount) < 0
            || max((float) $event->member_discount, (float) $event->companion_discount) > (float) $event->base_price
            || max($prices) > 99999999.99
            || $prices['amount'] + $prices['surcharge_amount'] - $prices['discount_amount'] > 99999999.99) {
            throw ValidationException::withMessages(['amount' => 'El importe de la venta no es válido.']);
        }
        if ($original) {
            $registration->forceFill($prices);

            return;
        }
        $registration->forceFill($prices + [
            'unit_base_price' => $event->base_price,
            'unit_member_discount' => $event->member_discount ?? 0,
            'unit_companion_discount' => $event->companion_discount ?? 0,
            'unit_companion_surcharge' => $event->companion_surcharge,
            'unit_non_member_surcharge' => $event->non_member_surcharge,
            'sponsor_member_id' => null,
        ]);
    }
}
