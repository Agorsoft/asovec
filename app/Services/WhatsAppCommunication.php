<?php

namespace App\Services;

use App\Models\Member;
use App\Models\User;

final class WhatsAppCommunication
{
    public const PERMISSION = 'communications.whatsapp';

    public const MAX_MESSAGE_LENGTH = 1000;

    // Leave room for the destination and URL delimiters in a conservative URL length limit.
    private const MAX_ENCODED_MESSAGE_LENGTH = 1900;

    public static function canAccess(?User $user): bool
    {
        return $user !== null
            && $user->isAssociationUser()
            && $user->hasPermission('members.view')
            && $user->hasPermission(self::PERMISSION);
    }

    /**
     * Return the digits for wa.me, without changing the stored phone number.
     * Unprefixed numbers are treated as Spanish only if they have nine national digits.
     * Other countries require + or 00; the format does not prove WhatsApp availability.
     */
    public static function normalizePhone(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $number = preg_replace('/[ .()\-\x{00A0}\x{202F}]/u', '', $phone);

        if ($number === null || $number === '') {
            return null;
        }

        if (str_starts_with($number, '+')) {
            $number = substr($number, 1);
        } elseif (str_starts_with($number, '00')) {
            $number = substr($number, 2);
        } elseif (preg_match('/\A[6789][0-9]{8}\z/', $number) === 1) {
            return '34'.$number;
        } else {
            return null;
        }

        if (preg_match('/\A[1-9][0-9]{6,14}\z/', $number) !== 1) {
            return null;
        }

        if (str_starts_with($number, '34') && preg_match('/\A34[6789][0-9]{8}\z/', $number) !== 1) {
            return null;
        }

        return $number;
    }

    public static function recipientPhone(?Member $member): ?string
    {
        if ($member === null || ! $member->whatsapp_opt_in) {
            return null;
        }

        return self::normalizePhone($member->phone);
    }

    public static function messageError(mixed $message): ?string
    {
        if (! is_string($message) || preg_match('/[^\p{Z}\s]/u', $message) !== 1) {
            return 'Escribe un mensaje.';
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message) === 1) {
            return 'El mensaje contiene caracteres de control no permitidos.';
        }

        if (mb_strlen($message, 'UTF-8') > self::MAX_MESSAGE_LENGTH) {
            return 'El mensaje supera los '.self::MAX_MESSAGE_LENGTH.' caracteres.';
        }

        if (strlen(rawurlencode(trim($message))) > self::MAX_ENCODED_MESSAGE_LENGTH) {
            return 'El mensaje es demasiado largo para abrirlo en WhatsApp. Acórtalo.';
        }

        return null;
    }

    public static function templateError(mixed $message): ?string
    {
        if ($error = self::messageError($message)) {
            return $error;
        }

        if (preg_match('/[{}]/u', str_replace(['{nombre}', '{nombre_completo}', '{asociacion}'], '', $message)) !== 0) {
            return 'Utiliza únicamente las variables {nombre}, {nombre_completo} y {asociacion}.';
        }

        return null;
    }

    public static function prepareLink(?User $user, Member $record, mixed $previewPhone, mixed $message): ?string
    {
        if (! self::canAccess($user) || ! is_string($previewPhone) || self::messageError($message) !== null) {
            return null;
        }

        // Re-read consent and phone from the database, never from editable form data.
        $member = $record->fresh();
        $phone = self::recipientPhone($member);

        if ($phone === null || ! hash_equals($phone, $previewPhone)) {
            return null;
        }

        return 'https://wa.me/'.$phone.'?text='.rawurlencode(trim($message));
    }
}
