<?php

namespace App\Services;

use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Models\Quota;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Str;

final class WhatsAppRecordCommunication
{
    public static function context(?User $user, Quota|Registration|null $record): ?array
    {
        if ($record === null
            || ! WhatsAppCommunication::canAccess($user)
            || ! $user->hasPermission($record instanceof Quota ? 'quotas.view' : 'registrations.view')) {
            return null;
        }

        // Use the member linked to the record, never the sponsor or another contact.
        $member = $record->member;
        $phone = WhatsAppCommunication::recipientPhone($member);

        if ($phone === null) {
            return null;
        }

        $details = $record instanceof Quota
            ? self::quotaDetails($record)
            : self::registrationDetails($record);

        if ($details === null) {
            return null;
        }

        [$message, $document] = $details;

        if (WhatsAppCommunication::messageError($message) !== null) {
            return null;
        }

        $type = $record instanceof Quota ? 'quota' : 'registration';
        $event = $record instanceof Registration ? $record->event : null;
        $fingerprint = hash('sha256', json_encode([
            $type,
            $record->getAttributes(),
            $member->getKey(),
            $member->full_name,
            $phone,
            $message,
            $document['type'] ?? null,
            $event?->only(['id', 'name', 'status', 'event_type', 'start_date', 'end_date']),
        ], JSON_THROW_ON_ERROR));

        return [
            'type' => $type,
            'id' => (int) $record->getKey(),
            'member' => $member,
            'phone' => $phone,
            'message' => $message,
            'document' => $document,
            'fingerprint' => $fingerprint,
        ];
    }

    private static function quotaDetails(Quota $quota): ?array
    {
        $period = $quota->period_start?->format('d/m/Y').' a '.$quota->period_end?->format('d/m/Y');
        $amount = number_format((float) $quota->amount, 2, ',', '.').' €';
        $document = null;

        switch ($quota->status) {
            case QuotaStatus::Pendiente:
            case QuotaStatus::Vencida:
                $state = $quota->status === QuotaStatus::Vencida ? 'vencida y pendiente de pago' : 'pendiente de pago';
                $message = 'Hola. Te recordamos que tienes una cuota de la asociación '.$state.', correspondiente al periodo '.$period.'. Importe: '.$amount.'.';

                if ($quota->due_date !== null) {
                    $message .= ' Vencimiento: '.$quota->due_date->format('d/m/Y').'.';
                }

                $message .= ' Si ya has realizado el pago, por favor avísanos. Gracias.';
                $document = ['label' => 'Abrir aviso PDF', 'type' => 'pending_notice'];
                break;
            case QuotaStatus::Pagada:
                if (! $quota->canPrintReceipt()) {
                    return null;
                }

                $message = 'Hola. Hemos registrado el pago de tu cuota de la asociación correspondiente al periodo '.$period.'. Gracias.';
                $document = ['label' => 'Abrir recibo PDF', 'type' => 'member'];
                break;
            case QuotaStatus::Cancelada:
                $message = 'Hola. Te informamos de que tu cuota de la asociación correspondiente al periodo '.$period.' ha sido cancelada.';

                if ($quota->canPrintRefundReceipt()) {
                    $message .= ' Se ha registrado la devolución.';
                    $document = ['label' => 'Abrir devolución PDF', 'type' => 'refund_member'];
                }

                break;
            default:
                return null;
        }

        if ($document !== null) {
            $document['url'] = route('quotas.receipt.show', ['quota' => $quota->getKey(), 'type' => $document['type']]);
        }

        return [$message, $document];
    }

    private static function registrationDetails(Registration $registration): ?array
    {
        if ($registration->event === null || $registration->isVentaEspecial()) {
            return null;
        }

        $event = '«'.Str::limit((string) $registration->event->name, 120).'»';
        $document = null;

        switch ($registration->status) {
            case RegistrationStatus::Pendiente:
                $message = 'Hola. Tu inscripción en '.$event.' está pendiente de confirmación.';
                break;
            case RegistrationStatus::Confirmada:
                if (! $registration->canPrintReceipt()) {
                    return null;
                }

                $message = 'Hola. Tu inscripción en '.$event.' está confirmada.';

                if ($registration->is_invitation) {
                    $message .= ' Es una invitación gratuita, sin importe a pagar.';
                }

                $document = ['label' => $registration->is_invitation ? 'Abrir justificante PDF' : 'Abrir recibo PDF', 'type' => 'member'];
                break;
            case RegistrationStatus::Cancelada:
                $message = 'Hola. Te informamos de que tu inscripción en '.$event.' ha sido cancelada.';

                if ($registration->canPrintRefundReceipt()) {
                    $message .= ' Se ha registrado la devolución.';
                    $document = ['label' => 'Abrir devolución PDF', 'type' => 'refund_member'];
                }

                break;
            default:
                return null;
        }

        if ($document !== null) {
            $document['url'] = route('registrations.receipt.show', ['registration' => $registration->getKey(), 'type' => $document['type']]);
        }

        return [$message, $document];
    }
}
