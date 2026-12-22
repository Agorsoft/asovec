<?php

namespace App\Services;

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;

class TransactionRelationsService
{
    public static function related(
        Transaction $transaction
    ): Collection {
        if (
            $transaction->parent_transaction_id !== null
            || ! filled($transaction->reference_type)
            || ! filled($transaction->reference_id)
            || ! TransactionResource::canView($transaction)
        ) {
            return new Collection;
        }

        $query = Transaction::query()
            ->root()
            ->where('reference_type', $transaction->reference_type)
            ->where('reference_id', $transaction->reference_id)
            ->where('id', '!=', $transaction->id);

        if ($transaction->type === TransactionType::Ingreso) {
            $refundSource = match ($transaction->source_type) {
                TransactionSourceType::Cuota =>
                    TransactionSourceType::ReembolsoCuota,

                TransactionSourceType::InscripcionEvento =>
                    TransactionSourceType::ReembolsoInscripcionEvento,

                TransactionSourceType::InscripcionEspecial =>
                    TransactionSourceType::ReembolsoEspecial,

                default => null,
            };

            if ($refundSource === null) {
                return new Collection;
            }

            return $query
                ->where('type', TransactionType::Gasto->value)
                ->where('source_type', $refundSource->value)
                ->where(
                    'notes',
                    "Reembolso de transacción #{$transaction->id}"
                )
                ->orderBy('id')
                ->get()
                ->filter(fn (Transaction $record): bool =>
                    TransactionResource::canView($record)
                )
                ->values();
        }

        if ($transaction->type === TransactionType::Gasto) {
            $incomeSource = match ($transaction->source_type) {
                TransactionSourceType::ReembolsoCuota =>
                    TransactionSourceType::Cuota,

                TransactionSourceType::ReembolsoInscripcionEvento =>
                    TransactionSourceType::InscripcionEvento,

                TransactionSourceType::ReembolsoEspecial =>
                    TransactionSourceType::InscripcionEspecial,

                default => null,
            };

            if ($incomeSource === null) {
                return new Collection;
            }

            if (! preg_match(
                '/^Reembolso de transacción #([0-9]+)$/u',
                trim((string) $transaction->notes),
                $matches
            )) {
                return new Collection;
            }

            return $query
                ->where('id', $matches[1])
                ->where('type', TransactionType::Ingreso->value)
                ->where('source_type', $incomeSource->value)
                ->get()
                ->filter(fn (Transaction $record): bool =>
                    TransactionResource::canView($record)
                )
                ->values();
        }

        return new Collection;
    }

    public static function label(
        Transaction $transaction
    ): string {
        return $transaction->type === TransactionType::Ingreso
            ? "Ver ingreso original #{$transaction->id}"
            : "Ver devolución #{$transaction->id}";
    }

    public static function url(
        Transaction $transaction
    ): string {
        return TransactionResource::getUrl('view', [
            'record' => $transaction,
        ]);
    }
}