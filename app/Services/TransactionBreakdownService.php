<?php

namespace App\Services;

use App\Enums\TransactionSourceType;
use App\Models\Registration;
use App\Models\Transaction;

class TransactionBreakdownService
{
    public static function lines(Transaction $transaction): array
    {
        $children = $transaction->childTransactions;

        $lines = $children
            ->map(fn (Transaction $child): string => $child->sourceLabel().' · '.self::money($child->amount)
            )
            ->all();

        if (! in_array($transaction->source_type, [
            TransactionSourceType::InscripcionEvento,
            TransactionSourceType::InscripcionEspecial,
            TransactionSourceType::ReembolsoInscripcionEvento,
            TransactionSourceType::ReembolsoEspecial,
        ], true)) {
            return $lines;
        }

        $registration = $transaction->reference;

        if (
            ! $registration instanceof Registration
            || $registration->is_invitation
            || $children->isEmpty()
        ) {
            return $lines;
        }

        $base = (float) $registration->amount;
        $surcharge = (float) $registration->surcharge_amount;
        $discount = (float) $registration->discount_amount;

        // Comprobar la coherencia con el movimiento contable.
        if (
            round($base + $surcharge - $discount, 2)
            !== round((float) $transaction->amount, 2)
            || round((float) $children->sum('amount'), 2)
            !== round((float) $transaction->amount, 2)
        ) {
            return $lines;
        }

        $lines = [
            'Base · '.self::money($base),
        ];

        if ($surcharge > 0) {
            $lines[] = 'Recargo · '.self::money($surcharge);
        }

        if ($discount > 0) {
            $lines[] = 'Bonificación · -'.self::money($discount);
        }

        return $lines;
    }

    protected static function money(mixed $amount): string
    {
        return number_format(
            (float) $amount,
            2,
            ',',
            '.'
        ).' EUR';
    }
}
