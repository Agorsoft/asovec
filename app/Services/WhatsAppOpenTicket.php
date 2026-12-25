<?php

namespace App\Services;

use App\Models\Member;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use JsonException;

final class WhatsAppOpenTicket
{
    private const TTL = 300;

    private const PURPOSE = 'asovec.whatsapp.open.v1';

    public static function issue(?User $user, Member $record, mixed $previewPhone, mixed $message, string $session): ?string
    {
        if ($session === '' || WhatsAppCommunication::prepareLink($user, $record, $previewPhone, $message) === null) {
            return null;
        }

        // Do not store plaintext messages or phone numbers in local links or draft records.
        return Crypt::encryptString(json_encode([
            'purpose' => self::PURPOSE,
            'user' => (string) $user->getKey(),
            'session' => hash('sha256', $session),
            'member' => (int) $record->getKey(),
            'phone' => $previewPhone,
            'message' => trim($message),
            'expires' => now()->timestamp + self::TTL,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function resolve(?User $user, mixed $ticket, string $session): ?string
    {
        if (! WhatsAppCommunication::canAccess($user) || $session === '' || ! is_string($ticket) || $ticket === '' || strlen($ticket) > 6000) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($ticket), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (! is_array($data)
            || ($data['purpose'] ?? null) !== self::PURPOSE
            || ($data['user'] ?? null) !== (string) $user->getKey()
            || ! is_string($data['session'] ?? null)
            || ! hash_equals(hash('sha256', $session), $data['session'])
            || ! is_int($data['expires'] ?? null)
            || $data['expires'] <= now()->timestamp
            || $data['expires'] > now()->timestamp + self::TTL
            || ! is_int($data['member'] ?? null)
            || $data['member'] <= 0) {
            return null;
        }

        $member = Member::query()->find($data['member']);

        return $member === null
            ? null
            : WhatsAppCommunication::prepareLink($user, $member, $data['phone'] ?? null, $data['message'] ?? null);
    }
}
