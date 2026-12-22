<?php

namespace App\Models;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use App\Services\AssociationClock;

class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory;

    protected $attributes = [
    'base_price' => '0.00',
    'member_discount' => '0.00',
    'companion_discount' => '0.00',
    'companion_surcharge' => '0.00',
    'non_member_surcharge' => '0.00',
];

    protected $fillable = [
        'event_code',
        'name',
        'description',
        'event_type',
        'status',
        'start_date',
        'end_date',
        'registration_deadline',
        'max_companions_per_member',
        'max_member_units',
        'max_companion_units',
        'base_price',
        'member_discount',
        'companion_discount',
        'companion_surcharge',
        'non_member_surcharge',
        'is_active',
        'notes',
        'cancellation_reason',
        'last_registration_sequence',
    ];

    public function setNameAttribute(?string $value): void
    {
        $this->attributes['name'] = $value === null ? null : mb_strtoupper($value, 'UTF-8');
    }

    protected function casts(): array
    {
        return [
            'event_type' => EventType::class,
            'status' => EventStatus::class,
            'start_date' => 'datetime',
            'end_date' => 'datetime',
            'registration_deadline' => 'date',
            'max_companions_per_member' => 'integer',
            'max_member_units' => 'integer',
            'max_companion_units' => 'integer',
            'base_price' => 'decimal:2',
            'member_discount' => 'decimal:2',
            'companion_discount' => 'decimal:2',
            'companion_surcharge' => 'decimal:2',
            'non_member_surcharge' => 'decimal:2',
            'is_active' => 'boolean',
            'last_registration_sequence' => 'integer',
        ];
    }

    public function save(array $options = [])
    {
        return DB::transaction(function () use ($options) {
            if ($this->exists) {
                $current = static::query()
                    ->lockForUpdate()
                    ->findOrFail($this->getKey());

                if ($current->status !== $this->getOriginal('status')) {
                    throw ValidationException::withMessages([
                        'status' =>
                            'El evento ha cambiado. Recarga la página.',
                    ]);
                }
                $pricingFields = [
                    'base_price',
                    'member_discount',
                    'companion_discount',
                    'companion_surcharge',
                    'non_member_surcharge',
                ];

                if ($this->isDirty($pricingFields)) {
                    foreach ($pricingFields as $field) {
                        if ($current->getAttribute($field) !== $this->getOriginal($field)) {
                            throw ValidationException::withMessages([
                                $field => 'Las tarifas del evento han cambiado. Recarga la página antes de continuar.',
                            ]);
                        }
                    }
                }
            }

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::deleting(function (self $event): void {
            if ($event->registrations()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'event' => 'No se puede eliminar un evento o venta especial con historial de inscripciones.',
                ]);
            }
        });

        static::saving(function (self $event): void {

            $fields = [
                'base_price',
                'companion_surcharge',
                'non_member_surcharge',
                'member_discount',
                'companion_discount',
            ];

            $attributes = $event->getAttributes();
            $prices = [];
            $rules = [];

            foreach ($fields as $field) {

                $prices[$field] = array_key_exists(
                    $field,
                    $attributes
                ) ? $attributes[$field] : '0.00';

                $rules[$field] = [
                    'required',
                    'numeric',
                    'decimal:0,2',
                    'min:0',
                    'max:99999999.99',
                ];
            }

            Validator::make(
                $prices,
                $rules,
                [
                    'required' => 'El importe es obligatorio.',
                    'numeric' => 'Introduce un importe numérico.',
                    'decimal' => 'El importe admite un máximo de dos decimales.',
                    'min' => 'El importe no puede ser negativo.',
                    'max' => 'El importe supera el máximo permitido.',
                ]
            )->validate();

            $base = (int) round(
                (float) $prices['base_price'] * 100
            );

            foreach ([
                'member_discount',
                'companion_discount',
            ] as $field) {

                $discount = (int) round(
                    (float) $prices[$field] * 100
                );

                if ($discount > $base) {
                    throw ValidationException::withMessages([
                        $field => 'La bonificación debe estar entre cero y el precio base.',
                    ]);
                }
            }
        });

        static::creating(function (self $event): void {
            DB::table('event_code_locks')->upsert(
                [['id' => 1]],
                ['id'],
                ['id']
            );

            if (! filled($event->event_code)) {
                $event->event_code = self::generateEventCode($event);
            }

            $event->event_code = Str::upper(
                (string) $event->event_code
            );
        });

        static::updating(function (self $event): void {
            if (! $event->isDirty('event_type')) {
                return;
            }

            $hasRegistrations = $event->registrations()
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasRegistrations) {
                throw ValidationException::withMessages([
                    'event_type' => 'No se puede cambiar el tipo de un evento con inscripciones.',
                ]);
            }
        });

        static::updated(function (self $event): void {
            if (! $event->wasChanged('status')) {
                return;
            }

            if ($event->status !== EventStatus::Cancelado) {
                return;
            }

            $event->cancelActiveRegistrations();
        });
    }

    protected static function generateEventCode(self $event): string
    {
        $prefix = self::eventCodePrefix($event->event_type);
        $year = self::eventCodeYear($event->start_date);
        $sequence = self::nextEventCodeSequence($prefix, $year);

        return sprintf('%s-%s-%04d', $prefix, $year, $sequence);
    }

    protected static function eventCodePrefix(mixed $eventType): string
    {
        $resolvedEventType = $eventType instanceof EventType
            ? $eventType
            : EventType::tryFrom((string) $eventType) ?? EventType::Evento;

        return match ($resolvedEventType) {
            EventType::Venta => 'VNT',
            default => 'EVT',
        };
    }

    protected static function eventCodeYear(mixed $startDate): string
    {
        if ($startDate instanceof \DateTimeInterface) {
            return $startDate->format('y');
        }

        if (filled($startDate)) {
            return Carbon::parse($startDate)->format('y');
        }

        return AssociationClock::now()->format('y');
    }

    protected static function nextEventCodeSequence(
        string $prefix,
        string $year
    ): int {
        $series = "{$prefix}-{$year}-";

        $codes = static::query()
            ->where('event_code', 'like', $series.'%')
            ->orderBy('event_code')
            ->lockForUpdate()
            ->pluck('event_code');

        $maximum = 0;

        $limit = (string) PHP_INT_MAX;

        foreach ($codes as $code) {
            $suffix = substr(
                trim((string) $code),
                strlen($series)
            );

            if (! preg_match('/\A[0-9]+\z/', $suffix)) {
                continue;
            }

            $digits = ltrim($suffix, '0');

            if ($digits === '') {
                continue;
            }

            if (
                strlen($digits) > strlen($limit)
                || (
                    strlen($digits) === strlen($limit)
                    && strcmp($digits, $limit) > 0
                )
            ) {
                throw ValidationException::withMessages([
                    'event_code' =>
                        'Existe un código histórico que supera el límite de numeración.',
                ]);
            }

            $maximum = max(
                $maximum,
                (int) $digits
            );
        }

        if ($maximum >= PHP_INT_MAX) {
            throw ValidationException::withMessages([
                'event_code' =>
                    'Se ha alcanzado el límite de numeración de eventos.',
            ]);
        }

        return $maximum + 1;
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * @return array{amount: float, surcharge_amount: float, discount_amount: float}
     */
    public function priceFor(RegistrationType $registrationType): array
    {
        return match ($registrationType) {
            RegistrationType::Socio => [
                'amount' => (float) $this->base_price,
                'surcharge_amount' => 0.0,
                'discount_amount' => (float) $this->member_discount,
            ],
            RegistrationType::Acompanante => [
                'amount' => (float) $this->base_price,
                'surcharge_amount' => (float) $this->companion_surcharge,
                'discount_amount' => (float) $this->companion_discount,
            ],
            RegistrationType::NoSocio => [
                'amount' => (float) $this->base_price,
                'surcharge_amount' => (float) $this->non_member_surcharge,
                'discount_amount' => 0.0,
            ],
        };
    }

    public function isEditable(): bool
    {
        return $this->status === EventStatus::Abierto
            && $this->start_date
            && $this->start_date->toDateTimeString()
                > AssociationClock::localDateTime();
    }

    public function canAcceptRegistrations(): bool
    {
        if ($this->status !== EventStatus::Abierto) {
            return false;
        }

        if (! $this->registration_deadline) {
            return true;
        }

        return $this->registration_deadline->toDateString() >= AssociationClock::today();
    }

    protected function cancelActiveRegistrations(): void
    {
        DB::transaction(function (): void {
            $this->registrations()
                ->whereIn('status', [
                    RegistrationStatus::Pendiente->value,
                    RegistrationStatus::Confirmada->value,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (Registration $registration): void {
                    $registration->update([
                        'status' => RegistrationStatus::Cancelada,
                    ]);
                });
        });
    }
}
