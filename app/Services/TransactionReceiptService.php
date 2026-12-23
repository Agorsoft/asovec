<?php

namespace App\Services;

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Filament\Resources\Quotas\QuotaResource;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Quota;
use App\Models\Registration;
use App\Models\Transaction;

class TransactionReceiptService
{
    public static function canPrint(Transaction $transaction): bool
    {
        return static::url($transaction) !== null;
    }

    public static function url(
        Transaction $transaction,
        string $format = 'full'
    ): ?string {
        if (
            $transaction->parent_transaction_id !== null
            || ! TransactionResource::canView($transaction)
            || ! in_array($format, [
                'full',
                'association',
                'recipient',
            ], true)
        ) {
            return null;
        }

        $source = $transaction->source_type;

        // Movimientos manuales.
        if ($source === TransactionSourceType::Manual) {
            if (! filled($transaction->receipt_number)) {
                return null;
            }

            return route('transactions.receipt.show', [
                'transaction' => $transaction->id,
                'type' => $format,
            ]);
        }

        // Cobros y devoluciones de cuotas.
        if (in_array($source, [
            TransactionSourceType::Cuota,
            TransactionSourceType::ReembolsoCuota,
        ], true)) {
            $quota = $transaction->reference;

            if (
                ! $quota instanceof Quota
                || ! QuotaResource::canView($quota)
                || ! filled($quota->receipt_number)
            ) {
                return null;
            }

            $isRefund = $source ===
                TransactionSourceType::ReembolsoCuota;

            if ($transaction->type !== (
                $isRefund
                    ? TransactionType::Gasto
                    : TransactionType::Ingreso
            )) {
                return null;
            }
            if (! (
                $isRefund
                    ? $quota->canPrintRefundReceipt()
                    : $quota->canPrintReceipt()
            )) {
                return null;
            }
            if ($isRefund
                ? ! $quota->canPrintRefundReceipt()
                : ! $quota->canPrintReceipt()) {
                return null;
            }

            return route('quotas.receipt.show', [
                'quota' => $quota->id,
                'type' => static::automaticFormat(
                    $format,
                    $isRefund
                ),
            ]);
        }

        // Inscripciones y ventas especiales.
        if (in_array($source, [
            TransactionSourceType::InscripcionEvento,
            TransactionSourceType::InscripcionEspecial,
            TransactionSourceType::ReembolsoInscripcionEvento,
            TransactionSourceType::ReembolsoEspecial,
        ], true)) {
            $registration = $transaction->reference;

            if (
                ! $registration instanceof Registration
                || ! RegistrationResource::canView($registration)
            ) {
                return null;
            }

            $isRefund = in_array($source, [
                TransactionSourceType::ReembolsoInscripcionEvento,
                TransactionSourceType::ReembolsoEspecial,
            ], true);

            if ($transaction->type !== (
                $isRefund
                    ? TransactionType::Gasto
                    : TransactionType::Ingreso
            )) {
                return null;
            }
            if (! (
                $isRefund
                    ? $registration->canPrintRefundReceipt()
                    : $registration->canPrintReceipt()
            )) {
                return null;
            }
            if ($isRefund
                ? ! $registration->canPrintRefundReceipt()
                : ! $registration->canPrintReceipt()) {
                return null;
            }

            return route('registrations.receipt.show', [
                'registration' => $registration->id,
                'type' => static::automaticFormat(
                    $format,
                    $isRefund
                ),
            ]);
        }

        return null;
    }

    protected static function automaticFormat(
        string $format,
        bool $isRefund
    ): string {
        if ($isRefund) {
            return match ($format) {
                'association' => 'refund_association',
                'recipient' => 'refund_member',
                default => 'refund',
            };
        }

        return match ($format) {
            'association' => 'association',
            'recipient' => 'member',
            default => 'full',
        };
    }
}
