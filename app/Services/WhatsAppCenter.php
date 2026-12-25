<?php

namespace App\Services;

use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\QuotaStatus;
use App\Enums\RegistrationStatus;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class WhatsAppCenter
{
    public const MAX_RECIPIENTS = 50;

    public const PAGE_SIZE = 15;

    public static function defaults(): array
    {
        return [
            'search' => '',
            'type' => '',
            'status' => '',
            'quotas' => '',
            'event' => '',
            'registration' => '',
        ];
    }

    public static function canFilterQuotas(?User $user): bool
    {
        return WhatsAppCommunication::canAccess($user) && $user->hasPermission('quotas.view');
    }

    public static function canFilterEvents(?User $user): bool
    {
        return WhatsAppCommunication::canAccess($user)
            && $user->hasPermission('events.view')
            && $user->hasPermission('registrations.view');
    }

    /** Return a canonical, authorized set of filters, or reject it entirely. */
    public static function filters(?User $user, mixed $input): ?array
    {
        if (! WhatsAppCommunication::canAccess($user) || ! is_array($input) || array_diff_key($input, self::defaults()) !== []) {
            return null;
        }

        $filters = array_replace(self::defaults(), $input);

        foreach ($filters as $value) {
            if (! is_string($value) || mb_strlen($value) > 100) {
                return null;
            }
        }

        $filters['search'] = trim($filters['search']);

        if (($filters['type'] !== '' && MemberType::tryFrom($filters['type']) === null)
            || ($filters['status'] !== '' && MemberStatus::tryFrom($filters['status']) === null)
            || ! in_array($filters['quotas'], ['', 'pending'], true)
            || ($filters['quotas'] !== '' && ! self::canFilterQuotas($user))
            || ! in_array($filters['registration'], ['', RegistrationStatus::Pendiente->value, RegistrationStatus::Confirmada->value], true)
            || ($filters['registration'] !== '' && $filters['event'] === '')) {
            return null;
        }

        if ($filters['event'] !== ''
            && (! self::canFilterEvents($user)
                || preg_match('/\A[1-9][0-9]{0,17}\z/', $filters['event']) !== 1
                || ! Event::query()->whereKey($filters['event'])->where('event_type', EventType::Evento->value)->exists())) {
            return null;
        }

        return $filters;
    }

    public static function query(?User $user, mixed $input): ?Builder
    {
        $filters = self::filters($user, $input);

        if ($filters === null) {
            return null;
        }

        $query = Member::query()
            ->where('whatsapp_opt_in', true)
            ->whereNotNull('phone')
            ->where('phone', '<>', '');

        if ($filters['type'] !== '') {
            $query->where('member_type', $filters['type']);
        }

        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        foreach (preg_split('/\s+/u', $filters['search'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $query->where(fn (Builder $builder) => $builder
                ->where('first_name', 'like', '%'.$word.'%')
                ->orWhere('last_name', 'like', '%'.$word.'%')
                ->orWhere('member_number', $word));
        }

        if ($filters['quotas'] === 'pending') {
            $query->whereHas('quotas', fn (Builder $builder) => $builder->whereIn('status', [
                QuotaStatus::Pendiente->value,
                QuotaStatus::Vencida->value,
            ]));
        }

        if ($filters['event'] !== '') {
            $query->whereHas('registrations', fn (Builder $builder) => $builder
                ->where('event_id', $filters['event'])
                ->whereIn('status', $filters['registration'] === ''
                    ? [RegistrationStatus::Pendiente->value, RegistrationStatus::Confirmada->value]
                    : [$filters['registration']]));
        }

        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    public static function templates(): array
    {
        return [
            'general' => [
                'label' => 'Mensaje general',
                'message' => "Hola, {nombre}.\n\nTe escribimos desde {asociacion}.\n\nUn saludo.",
            ],
            'renewal' => [
                'label' => 'Recordatorio de renovación',
                'message' => "Hola, {nombre}.\n\nDesde {asociacion} te recordamos que, si tienes alguna cuota pendiente o necesitas información sobre la renovación, puedes ponerte en contacto con nosotros.\n\nMuchas gracias.",
            ],
            'event' => [
                'label' => 'Aviso de actividad',
                'message' => "Hola, {nombre}.\n\nDesde {asociacion} queremos informarte de nuestras próximas actividades.\n\nUn saludo.",
            ],
        ];
    }

    public static function personalize(Member $member, mixed $draft): ?string
    {
        if (WhatsAppCommunication::messageError($draft) !== null
            || preg_match('/[{}]/u', str_replace(['{nombre}', '{nombre_completo}', '{asociacion}'], '', $draft)) !== 0) {
            return null;
        }

        // One substitution pass: names and association values cannot introduce new template expressions.
        $message = strtr($draft, [
            '{nombre}' => (string) $member->first_name,
            '{nombre_completo}' => $member->full_name,
            '{asociacion}' => (string) (Association::query()->value('name') ?? 'la asociación'),
        ]);

        return WhatsAppCommunication::messageError($message) === null ? $message : null;
    }
}
