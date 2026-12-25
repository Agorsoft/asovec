<?php

namespace App\Services;

use App\Models\Member;
use App\Models\Quota;
use App\Models\Registration;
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

        return self::encrypt($user, $record, $previewPhone, $message, $session);
    }

    public static function issueForRecord(?User $user, Quota|Registration $record, mixed $snapshot, mixed $previewPhone, mixed $message, string $session): ?array
    {
        $context = WhatsAppRecordCommunication::context($user, $record->fresh());

        if ($context === null
            || ! is_string($snapshot)
            || ! hash_equals($context['fingerprint'], $snapshot)
            || $session === ''
            || WhatsAppCommunication::prepareLink($user, $context['member'], $previewPhone, $message) === null) {
            return null;
        }

        return [
            'ticket' => self::encrypt($user, $context['member'], $previewPhone, $message, $session, [
                'type' => $context['type'],
                'id' => $context['id'],
                'fingerprint' => $context['fingerprint'],
            ]),
            'document' => $context['document'],
        ];
    }

    public static function issueForSelection(?User $user, Member $record, array $filters, mixed $previewPhone, mixed $message, string $session): ?string
    {
        $query = WhatsAppCenter::query($user, $filters);

        if ($query === null
            || ! $query->whereKey($record->getKey())->exists()
            || $session === ''
            || WhatsAppCommunication::prepareLink($user, $record, $previewPhone, $message) === null) {
            return null;
        }

        return self::encrypt($user, $record, $previewPhone, $message, $session, [
            'type' => 'selection',
            'filters' => $filters,
        ]);
    }

    private static function encrypt(User $user, Member $record, string $phone, string $message, string $session, ?array $context = null): string
    {
        // Do not store plaintext messages or phone numbers in local links or draft records.
        return Crypt::encryptString(json_encode([
            'purpose' => self::PURPOSE,
            'user' => (string) $user->getKey(),
            'session' => hash('sha256', $session),
            'member' => (int) $record->getKey(),
            'phone' => $phone,
            'message' => trim($message),
            'expires' => now()->timestamp + self::TTL,
            'context' => $context,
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

        $scope = $data['context'] ?? null;

        if (is_array($scope) && ($scope['type'] ?? null) === 'selection') {
            $query = WhatsAppCenter::query($user, $scope['filters'] ?? null);

            if ($query === null || ! $query->whereKey($data['member'])->exists()) {
                return null;
            }
        } elseif ($scope !== null) {
            if (! is_array($scope)
                || ! is_int($scope['id'] ?? null)
                || $scope['id'] <= 0
                || ! is_string($scope['fingerprint'] ?? null)) {
                return null;
            }

            $record = match ($scope['type'] ?? null) {
                'quota' => Quota::query()->find($scope['id']),
                'registration' => Registration::query()->find($scope['id']),
                default => null,
            };

            $context = WhatsAppRecordCommunication::context($user, $record);

            if ($context === null
                || (int) $context['member']->getKey() !== $data['member']
                || ! hash_equals($context['fingerprint'], $scope['fingerprint'])) {
                return null;
            }
        }

        $member = Member::query()->find($data['member']);

        return $member === null
            ? null
            : WhatsAppCommunication::prepareLink($user, $member, $data['phone'] ?? null, $data['message'] ?? null);
    }
}
