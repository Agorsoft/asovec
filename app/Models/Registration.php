<?php

namespace App\Models;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Services\AssociationClock;
use App\Services\DirectSaleService;
use Database\Factories\RegistrationFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Registration extends Model
{
    /** @use HasFactory<RegistrationFactory> */
    use HasFactory;

    protected $fillable = [
        'event_id',
        'member_id',
        'registration_type',
        'sponsor_member_id',
        'registration_sequence',
        'registration_number',
        'status',
        'amount',
        'surcharge_amount',
        'discount_amount',
        'is_invitation',
        'invitation_reason',
        'unit_member_discount',
        'unit_companion_discount',
        'payment_method',
        'paid_at',
        'notes',
        'member_quantity',
        'companion_quantity',
        'non_member_quantity',
        'unit_base_price',
        'unit_companion_surcharge',
        'unit_non_member_surcharge',
    ];

    protected $attributes = [
        'is_invitation' => false,
    ];

    protected $appends = [
        'total_amount',
    ];

    protected function casts(): array
    {
        return [
            'registration_type' => RegistrationType::class,
            'status' => RegistrationStatus::class,
            'amount' => 'decimal:2',
            'surcharge_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'is_invitation' => 'boolean',
            'unit_member_discount' => 'decimal:2',
            'unit_companion_discount' => 'decimal:2',
            'paid_at' => 'datetime',
            'member_quantity' => 'integer',
            'companion_quantity' => 'integer',
            'non_member_quantity' => 'integer',
            'unit_base_price' => 'decimal:2',
            'unit_companion_surcharge' => 'decimal:2',
            'unit_non_member_surcharge' => 'decimal:2',
        ];
    }

    private static function moneyToCents(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    private static function centsToMoney(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    // The historical tariff remains unchanged. These expressions also serve SQL summaries.
    public const TARIFF_SQL = 'amount + surcharge_amount - COALESCE(discount_amount, 0)';

    public const INVITATION_AMOUNT_SQL = 'CASE WHEN is_invitation = 1 THEN ('.self::TARIFF_SQL.') ELSE 0 END';

    public const TOTAL_AMOUNT_SQL = 'CASE WHEN is_invitation = 1 THEN 0 ELSE ('.self::TARIFF_SQL.') END';

    private function tariffCents(): int
    {
        return self::moneyToCents($this->amount)
            + self::moneyToCents($this->surcharge_amount)
            - self::moneyToCents($this->discount_amount);
    }

    protected function invitationAmount(): Attribute
    {
        return Attribute::make(
            get: fn (): string => self::centsToMoney($this->is_invitation ? $this->tariffCents() : 0),
        );
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::make(
            get: fn (): string => self::centsToMoney($this->is_invitation ? 0 : $this->tariffCents()),
        );
    }

    public function invitationAuthor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    private function prepareInvitation(): void
    {
        if (! $this->exists) {
            $this->is_invitation = (bool) $this->is_invitation;
            $reason = $this->invitation_reason;
            if ($this->is_invitation && $reason !== null && (! is_string($reason) || mb_strlen($reason) > 500)) {
                throw ValidationException::withMessages(['invitation_reason' => 'El motivo de la invitación admite un máximo de 500 caracteres.']);
            }

            $this->invitation_reason = $this->is_invitation && filled($reason) ? trim($reason) : null;
            $this->invited_by = $this->is_invitation ? User::current()?->getKey() : null;
        }

        if (! $this->is_invitation) {
            return;
        }

        $this->payment_method = null;
        if (! $this->exists || $this->getOriginal('status') === RegistrationStatus::Pendiente) {
            // paid_at is the existing confirmation timestamp; no payment is implied for invitations.
            $this->paid_at = $this->status === RegistrationStatus::Confirmada ? AssociationClock::localDateTime() : null;
        }
    }

    /** Hold the campaign lock until the sale and its accounting records are committed. */
    public function save(array $options = [])
    {
        return DB::transaction(function () use ($options) {
            $event = Event::query()->lockForUpdate()->find($this->exists ? $this->getRawOriginal('event_id') : $this->event_id);

            if (! $this->exists) {
                $this->setRelation('event', $event);
            }
            if ($this->is_invitation && $event?->event_type !== EventType::Evento) {
                throw ValidationException::withMessages(['is_invitation' => 'Las invitaciones gratuitas solo se admiten en eventos, no en ventas especiales.']);
            }

            if ($event?->event_type === EventType::Venta) {
                if ($this->exists) {
                    $current = static::query()->lockForUpdate()->findOrFail($this->getKey());
                    if ($current->status !== ($this->getOriginal('status') ?? RegistrationStatus::Pendiente)) {
                        throw ValidationException::withMessages(['status' => 'La venta ha cambiado. Recarga la página.']);
                    }
                    if ($this->isDirty([...DirectSaleService::QUANTITIES, 'status'])) {
                        foreach (DirectSaleService::QUANTITIES as $field) {
                            if ($current->getRawOriginal($field) != $this->getRawOriginal($field)) {
                                throw ValidationException::withMessages([$field => 'Las cantidades han cambiado. Recarga la página.']);
                            }
                        }
                    }
                    $this->validateSaleUpdate($event, $current);
                }
                $this->setRelation('event', $event);
                $this->status ??= RegistrationStatus::Pendiente;
                if ($this->status === RegistrationStatus::Confirmada) {
                    $this->paid_at ??= AssociationClock::localDateTime();
                    if (! $this->is_invitation && ! filled($this->payment_method)) {
                        $this->payment_method = Association::defaultPaymentMethod() ?: 'Transferencia';
                    }
                }
            } elseif ($this->exists && $this->isDirty('event_id') && Event::query()->find($this->event_id)?->event_type === EventType::Venta) {
                throw ValidationException::withMessages(['event_id' => 'No se puede trasladar una inscripción a una venta especial.']);
            }

            if ($this->exists) {
                $current = static::query()
                    ->lockForUpdate()
                    ->findOrFail($this->getKey());

                if ($current->status !== $this->getOriginal('status')) {
                    throw ValidationException::withMessages([
                        'status' => 'La inscripción ha cambiado. Recarga la página.',
                    ]);
                }

                $this->validateAccountingUpdate($current);
            }

            if ($this->exists && $event?->event_type !== EventType::Venta) {
                if ((float) $this->getRawOriginal('discount_amount') > 0) {
                    $current = static::query()->lockForUpdate()->findOrFail($this->getKey());
                    if ($current->status !== $this->getOriginal('status')) {
                        throw ValidationException::withMessages(['status' => 'La inscripción ha cambiado. Recarga la página.']);
                    }
                    $this->validateSaleUpdate();
                }
                $changedTariff = $this->isDirty(['event_id', 'registration_type', 'member_id', 'sponsor_member_id']);
                $target = $changedTariff ? Event::query()->find($this->event_id) : $event;
                $targetDiscount = $this->registration_type && $target ? $target->priceFor($this->registration_type)['discount_amount'] : 0;
                if ($this->isDirty('discount_amount') || ((float) $this->getRawOriginal('discount_amount') > 0
                    && $this->isDirty(['event_id', 'registration_type', 'member_id', 'sponsor_member_id', 'amount', 'surcharge_amount']))
                    || ($changedTariff && $targetDiscount > 0)) {
                    throw ValidationException::withMessages(['discount_amount' => 'Para corregir una inscripción bonificada, cancela y registra una nueva.']);
                }
            }

            $this->prepareInvitation();

            // Apply payment defaults before the model events run, including free registrations.
            if ($event && $event->event_type !== EventType::Venta && (
                ($this->exists && (float) $this->getRawOriginal('discount_amount') > 0)
                || (! $this->exists && $this->registration_type && $event->priceFor($this->registration_type)['discount_amount'] > 0)
            )) {
                $this->status ??= RegistrationStatus::Pendiente;
                if ($this->status === RegistrationStatus::Confirmada && (! $this->exists || $this->getOriginal('status') === RegistrationStatus::Pendiente)) {
                    $this->paid_at ??= AssociationClock::localDateTime();
                    if (! $this->is_invitation && ! filled($this->payment_method)) {
                        $this->payment_method = Association::defaultPaymentMethod() ?: 'Transferencia';
                    }
                }
            }

            if (
                $this->status === RegistrationStatus::Confirmada
                && (
                    ! $this->exists
                    || $this->getOriginal('status') === RegistrationStatus::Pendiente
                )
            ) {
                if (
                    ! $event
                    || $event->status === EventStatus::Cancelado
                ) {
                    throw ValidationException::withMessages([
                        'event_id' => 'No se puede confirmar una inscripción de un evento cancelado.',
                    ]);
                }

                $this->paid_at ??= AssociationClock::localDateTime();

                if (! $this->is_invitation && ! filled($this->payment_method)) {
                    $this->payment_method =
                        Association::defaultPaymentMethod() ?: 'Transferencia';
                }
            }

            return parent::save($options);
        });
    }

    protected function validateAccountingUpdate(self $current): void
    {
        $originalStatus = $current->status;

        if ($this->isDirty(['is_invitation', 'invitation_reason', 'invited_by'])) {
            throw ValidationException::withMessages([
                'is_invitation' => 'La invitación registrada no se puede modificar. Cancela la inscripción y registra una nueva.',
            ]);
        }

        // Proteger los datos originales de inscripciones ordinarias pendientes.
        if (
            $originalStatus === RegistrationStatus::Pendiente
            && ! $current->isVentaEspecial()
        ) {
            $protectedFields = [
                'event_id',
                'member_id',
                'registration_type',
                'sponsor_member_id',
                'amount',
                'surcharge_amount',
                'discount_amount',
                'unit_base_price',
                'unit_companion_surcharge',
                'unit_non_member_surcharge',
                'unit_member_discount',
                'unit_companion_discount',
                ...DirectSaleService::QUANTITIES,
            ];

            foreach ($protectedFields as $field) {
                if ($this->isDirty($field)) {
                    throw ValidationException::withMessages([
                        $field => 'Los datos originales de una inscripción no se pueden modificar. Cancela la inscripción y registra una nueva.',
                    ]);
                }
            }
        }

        if ($this->isDirty([
            'registration_sequence',
            'registration_number',
        ])) {
            throw ValidationException::withMessages([
                'registration_number' => 'No se puede modificar la numeración de una inscripción.',
            ]);
        }

        if (in_array($originalStatus, [
            RegistrationStatus::Confirmada,
            RegistrationStatus::Cancelada,
        ], true)) {
            $protectedFields = [
                'event_id',
                'member_id',
                'registration_type',
                'sponsor_member_id',
                'amount',
                'surcharge_amount',
                'discount_amount',
                'payment_method',
                'paid_at',
                'unit_base_price',
                'unit_companion_surcharge',
                'unit_non_member_surcharge',
                'unit_member_discount',
                'unit_companion_discount',
                ...DirectSaleService::QUANTITIES,
            ];

            foreach ($protectedFields as $field) {
                if ($this->isDirty($field)) {
                    throw ValidationException::withMessages([
                        $field => 'No se pueden modificar los datos históricos de una inscripción confirmada o cancelada.',
                    ]);
                }
            }
        }

        if (! $this->isDirty('status')) {
            return;
        }

        if (
            $originalStatus === RegistrationStatus::Cancelada
            || (
                $originalStatus === RegistrationStatus::Confirmada
                && $this->status !== RegistrationStatus::Cancelada
            )
        ) {
            throw ValidationException::withMessages([
                'status' => 'La transición de estado no está permitida.',
            ]);
        }

        if ($this->status === RegistrationStatus::Confirmada) {
            if ($originalStatus !== RegistrationStatus::Pendiente) {
                throw ValidationException::withMessages([
                    'status' => 'Solo se pueden confirmar inscripciones pendientes.',
                ]);
            }

            if ($current->transactions()->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'La inscripción ya tiene movimientos contables asociados. Revise su historial.',
                ]);
            }
        }
    }

    protected function validateSaleUpdate(?Event $event = null, ?self $current = null): void
    {
        if ($this->isDirty(['event_id', 'member_id', 'registration_type', 'sponsor_member_id', 'registration_sequence', 'registration_number', 'amount', 'surcharge_amount', 'unit_base_price', 'unit_companion_surcharge', 'unit_non_member_surcharge', 'discount_amount', 'unit_member_discount', 'unit_companion_discount'])) {
            throw ValidationException::withMessages(['member_id' => 'Los datos económicos de una inscripción protegida no se modifican. Cancela y registra una nueva.']);
        }
        if ($this->isDirty(DirectSaleService::QUANTITIES)) {
            if (! $event || ! DirectSaleService::canEdit($current)
                || $this->status === RegistrationStatus::Cancelada || $current->hasIncomeTransactions()) {
                throw ValidationException::withMessages(['member_quantity' => 'Solo se pueden modificar cantidades de una venta pendiente con precios registrados y sin cobros.']);
            }
            $member = Member::query()
                ->lockForUpdate()
                ->findOrFail($current->member_id);

            $this->setRelation('member', $member);
            DirectSaleService::prepare($this, $event, $member, $current);
        }
        $original = $this->getOriginal('status');
        if ($original !== RegistrationStatus::Pendiente && $this->isDirty(['payment_method', 'paid_at'])) {
            throw ValidationException::withMessages(['payment_method' => 'No se pueden modificar los datos de pago de una inscripción cerrada.']);
        }
        if ($this->isDirty('status') && ($original === RegistrationStatus::Cancelada || ($original === RegistrationStatus::Confirmada && $this->status !== RegistrationStatus::Cancelada))) {
            throw ValidationException::withMessages(['status' => 'La transición de estado no está permitida.']);
        }
    }

    public function saleQuantities(): ?array
    {
        if (! $this->isVentaEspecial()) {
            return null;
        }
        if ($this->member_quantity === null) {
            return [
                'member_quantity' => (int) ($this->registration_type === RegistrationType::Socio),
                'companion_quantity' => (int) ($this->registration_type === RegistrationType::Acompanante),
                'non_member_quantity' => (int) ($this->registration_type === RegistrationType::NoSocio),
            ];
        }

        return [
            'member_quantity' => (int) $this->member_quantity,
            'companion_quantity' => (int) $this->companion_quantity,
            'non_member_quantity' => (int) $this->non_member_quantity,
        ];
    }

    public function saleQuantitySummary(): ?string
    {
        $quantities = $this->saleQuantities();

        return $quantities === null ? null : sprintf('%d / %d / %d', $quantities['member_quantity'], $quantities['companion_quantity'], $quantities['non_member_quantity']);
    }

    public function saleLines(): array
    {
        $quantities = $this->saleQuantities();
        if ($quantities === null) {
            return [];
        }
        $base = (float) ($this->unit_base_price ?? $this->amount);
        $lines = [];
        foreach (['member_quantity' => ['Socio', 0], 'companion_quantity' => ['Acompañante', $this->unit_companion_surcharge ?? $this->surcharge_amount], 'non_member_quantity' => ['No socio', $this->unit_non_member_surcharge ?? $this->surcharge_amount]] as $field => [$label, $extra]) {
            if ($quantities[$field] > 0) {
                $price = $this->member_quantity === null ? (float) $this->total_amount : $base + (float) $extra - match ($field) {
                    'member_quantity' => (float) $this->unit_member_discount,
                    'companion_quantity' => (float) $this->unit_companion_discount,
                    default => 0.0,
                };
                $lines[] = ['label' => $label, 'quantity' => $quantities[$field], 'price' => $price, 'total' => $quantities[$field] * $price];
            }
        }

        return $lines;
    }

    protected static function booted(): void
    {
        static::creating(function (self $registration): void {
            $registration->validateRegistrationRules();
            if (! $registration->isVentaEspecial()) {
                $registration->forceFill(array_fill_keys([...DirectSaleService::QUANTITIES, 'unit_base_price', 'unit_companion_surcharge', 'unit_non_member_surcharge', 'unit_member_discount', 'unit_companion_discount'], null));
                $registration->fillPricingFromEvent();
            } else {
                $registration->registration_sequence = null;
                $registration->registration_number = null;
            }
            $registration->assignEventSequenceAndNumber();

            if ($registration->status === RegistrationStatus::Confirmada && ! filled($registration->paid_at)) {
                $registration->paid_at = AssociationClock::localDateTime();
            }
        });

        static::created(function (self $registration): void {
            if ($registration->status !== RegistrationStatus::Confirmada) {
                return;
            }

            $registration->syncIncomeTransactions();
        });

        static::updating(function (self $registration): void {
            if (! $registration->isDirty('status')) {
                return;
            }

            if ($registration->status !== RegistrationStatus::Cancelada) {
                return;
            }

            if ($registration->getRawOriginal('status') !== RegistrationStatus::Confirmada->value) {
                return;
            }

            $registration->createRefundTransactions();
        });

        static::updated(function (self $registration): void {
            if (! $registration->wasChanged('status')) {
                return;
            }

            if ($registration->status !== RegistrationStatus::Confirmada) {
                return;
            }

            $registration->syncIncomeTransactions();
        });

        static::deleting(function (self $registration): void {
            throw ValidationException::withMessages([
                'status' => 'Cancela la inscripción para conservar su historial.',
            ]);
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function sponsorMember(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'sponsor_member_id');
    }

    public function transactions(): MorphMany
    {
        return $this->morphMany(Transaction::class, 'reference');
    }

    public function confirm(?string $paymentMethod, ?string $notes = null): void
    {
        DB::transaction(function () use ($paymentMethod, $notes): void {
            // Mantener el mismo orden de bloqueo que save().
            $event = Event::query()
                ->lockForUpdate()
                ->findOrFail($this->getRawOriginal('event_id'));

            $registration = static::query()
                ->lockForUpdate()
                ->findOrFail($this->getKey());

            // Una confirmación repetida no modifica el cobro.
            if ($registration->status === RegistrationStatus::Confirmada) {
                return;
            }

            if ($registration->status === RegistrationStatus::Cancelada) {
                throw ValidationException::withMessages([
                    'status' => 'No se puede confirmar una inscripción cancelada.',
                ]);
            }

            if ($registration->status !== RegistrationStatus::Pendiente) {
                throw ValidationException::withMessages([
                    'status' => 'El estado de la inscripción no permite registrar el cobro.',
                ]);
            }

            if (! $registration->is_invitation && $paymentMethod === null) {
                throw ValidationException::withMessages(['payment_method' => 'Selecciona un método de pago.']);
            }

            if (
                $registration->event_id != $event->id
                || $event->status === EventStatus::Cancelado
            ) {
                throw ValidationException::withMessages([
                    'event_id' => 'El evento ha cambiado o está cancelado.',
                ]);
            }

            // Evitar cobrar importes o cantidades desactualizados.
            foreach ([
                'event_id',
                'member_id',
                'registration_type',
                'sponsor_member_id',
                'amount',
                'surcharge_amount',
                'discount_amount',
                'is_invitation',
                'invitation_reason',
                'invited_by',
                ...DirectSaleService::QUANTITIES,
            ] as $field) {
                if (
                    $registration->getRawOriginal($field)
                    != $this->getRawOriginal($field)
                ) {
                    throw ValidationException::withMessages([
                        $field => 'La inscripción ha cambiado. Recarga la página antes de confirmar.',
                    ]);
                }
            }

            if ($registration->hasIncomeTransactions()) {
                throw ValidationException::withMessages([
                    'status' => 'La inscripción ya tiene ingresos asociados. Revise su historial contable.',
                ]);
            }

            $registration->setRelation('event', $event);

            $registration->forceFill([
                'status' => RegistrationStatus::Confirmada,
                'paid_at' => AssociationClock::localDateTime(),
                'payment_method' => $registration->is_invitation ? null : $paymentMethod,
                'notes' => $notes ?? $registration->notes,
            ])->save();
        });

        $this->refresh();
    }

    protected function hasIncomeTransactions(): bool
    {
        return $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->whereNull('parent_transaction_id')
            ->exists();
    }

    protected function syncIncomeTransactions(): void
    {
        if ($this->hasIncomeTransactions()) {
            return;
        }

        $base = self::moneyToCents($this->amount);
        $discount = self::moneyToCents($this->discount_amount);
        $surcharge = self::moneyToCents($this->surcharge_amount);

        $netBase = $base - $discount;
        $total = $netBase + $surcharge;

        if (
            min($base, $discount, $surcharge, $netBase) < 0
            || max($base, $discount, $surcharge, $total) > 9999999999
        ) {
            throw ValidationException::withMessages([
                'amount' => 'Los importes de la inscripción no son válidos.',
            ]);
        }

        if ($total === 0 || $this->is_invitation) {
            return;
        }

        if (! filled($this->paid_at)) {
            $this->forceFill(['paid_at' => AssociationClock::localDateTime()])->saveQuietly();
        }

        $transactionDate = $this->paid_at->toDateString();

        $paymentMethod = filled($this->payment_method)
            ? (string) $this->payment_method
            : (Association::defaultPaymentMethod() ?: 'Transferencia');

        if (! filled($this->payment_method)) {
            $this->forceFill([
                'payment_method' => $paymentMethod,
            ])->saveQuietly();
        }

        $participant = $this->resolveParticipantIdentifier();
        $eventName = $this->event?->name ?? 'Evento';
        $registrationCode = $this->registration_number ?: 'SIN-CODIGO';
        $receiptNumber = $this->registration_number;

        $isEspecial = $this->isVentaEspecial();

        $parentIncome = $this->transactions()->create([
            'type' => TransactionType::Ingreso,
            'amount' => self::centsToMoney($total),
            'date' => $transactionDate,
            'description' => "Inscripción {$eventName} · {$participant} · {$registrationCode}",
            'source_type' => $isEspecial
                ? TransactionSourceType::InscripcionEspecial
                : TransactionSourceType::InscripcionEvento,
            'payment_method' => $paymentMethod,
            'receipt_number' => $receiptNumber,
            'notes' => $this->notes,
        ]);

        if ($netBase > 0) {
            $this->transactions()->create([
                'type' => TransactionType::Ingreso,
                'amount' => self::centsToMoney($netBase),
                'date' => $transactionDate,
                'description' => "Base {$eventName} · {$participant} · {$registrationCode}",
                'parent_transaction_id' => $parentIncome->id,
                'source_type' => $isEspecial
                    ? TransactionSourceType::BaseEspecial
                    : TransactionSourceType::BaseInscripcionEvento,
                'payment_method' => $paymentMethod,
                'receipt_number' => $receiptNumber,
                'notes' => $this->notes,
            ]);
        }

        if ($surcharge > 0) {
            $this->transactions()->create([
                'type' => TransactionType::Ingreso,
                'amount' => self::centsToMoney($surcharge),
                'date' => $transactionDate,
                'description' => "Recargo {$eventName} · {$participant} · {$registrationCode}",
                'parent_transaction_id' => $parentIncome->id,
                'source_type' => $isEspecial
                    ? TransactionSourceType::RecargoEspecial
                    : TransactionSourceType::RecargoEvento,
                'payment_method' => $paymentMethod,
                'receipt_number' => $receiptNumber,
                'notes' => $this->notes,
            ]);
        }
    }

    protected function validateRegistrationRules(): void
    {

        $event = $this->event;

        $registrationType = $this->resolveRegistrationType();

        $memberIds = [$this->member_id];

        if (
            $event?->event_type !== EventType::Venta
            && $registrationType === RegistrationType::Acompanante
            && filled($this->sponsor_member_id)
        ) {
            $memberIds[] = $this->sponsor_member_id;
        }

        $memberIds = collect($memberIds)
            ->filter(fn ($id) => filled($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $members = Member::query()
            ->whereKey($memberIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $member = $members->get($this->member_id);

        $this->setRelation('member', $member);

        if (! $event || ! $member) {
            throw ValidationException::withMessages([
                'event_id' => 'Evento o participante no válido.',
            ]);
        }

        if (! $registrationType) {
            throw ValidationException::withMessages([
                'registration_type' => 'Selecciona un tipo de inscripción válido.',
            ]);
        }

        if (! $event->canAcceptRegistrations()) {
            throw ValidationException::withMessages([
                'event_id' => 'El evento no admite nuevas inscripciones.',
            ]);
        }

        if ($event->event_type === EventType::Venta) {
            DirectSaleService::prepare($this, $event, $member);

            $this->setRelation('sponsorMember', null);

            return;
        }

        if ($registrationType === RegistrationType::Socio && $member->member_type !== MemberType::Socio) {
            throw ValidationException::withMessages([
                'registration_type' => 'El tipo de inscripción Socio requiere un socio.',
            ]);
        }

        if ($registrationType === RegistrationType::Socio
            && $member->member_type === MemberType::Socio
            && ($member->status === MemberStatus::Pendiente || ((float) $event->member_discount > 0 && $member->status !== MemberStatus::Activo))) {
            throw ValidationException::withMessages([
                'registration_type' => 'El socio no puede inscribirse como Socio porque no está al corriente de pago de la cuota.',
            ]);
        }

        $isBajaSocio = $member->member_type === MemberType::Socio
            && $member->status === MemberStatus::Baja;

        $isPendingSocio = $member->member_type === MemberType::Socio
            && $member->status === MemberStatus::Pendiente;

        if ($registrationType === RegistrationType::NoSocio && $isPendingSocio) {
            throw ValidationException::withMessages([
                'member_id' => 'El participante consta como socio pendiente. Deberá darse de baja o continuar con el pago de la cuota.',
            ]);
        }

        if ($registrationType === RegistrationType::NoSocio
            && $member->member_type !== MemberType::NoSocio
            && ! $isBajaSocio) {
            throw ValidationException::withMessages([
                'registration_type' => 'El tipo seleccionado requiere un no socio o un socio dado de baja como participante.',
            ]);
        }

        if ($registrationType === RegistrationType::Acompanante
            && $member->member_type !== MemberType::NoSocio
            && ! $isBajaSocio
            && ! $isPendingSocio) {
            throw ValidationException::withMessages([
                'registration_type' => 'El tipo seleccionado requiere un no socio o un socio no activo como participante.',
            ]);
        }

        $existingRegistration = static::query()
            ->where('event_id', $this->event_id)
            ->where('member_id', $this->member_id)
            ->where('status', '!=', RegistrationStatus::Cancelada->value)
            ->lockForUpdate()
            ->first(['id']) !== null;

        if ($existingRegistration) {
            throw ValidationException::withMessages([
                'member_id' => 'Este participante ya está inscrito en el evento.',
            ]);
        }

        if ($registrationType !== RegistrationType::Acompanante) {
            $this->sponsor_member_id = null;

            $this->setRelation('sponsorMember', null);

            return;
        }

        if (! filled($this->sponsor_member_id)) {
            throw ValidationException::withMessages([
                'sponsor_member_id' => 'Un acompañante requiere un socio patrocinador.',
            ]);
        }

        $sponsor = $members->get($this->sponsor_member_id);

        $this->setRelation('sponsorMember', $sponsor);

        if (! $sponsor || $sponsor->member_type !== MemberType::Socio) {
            throw ValidationException::withMessages([
                'sponsor_member_id' => 'El patrocinador debe ser un socio.',
            ]);
        }

        if ((float) $event->companion_discount > 0 && $sponsor->status !== MemberStatus::Activo) {
            throw ValidationException::withMessages(['sponsor_member_id' => 'La bonificación de acompañante requiere un socio al corriente de pago.']);
        }

        $companionsCount = static::query()
            ->where('event_id', $this->event_id)
            ->where('sponsor_member_id', $this->sponsor_member_id)
            ->where('registration_type', RegistrationType::Acompanante->value)
            ->where('status', '!=', RegistrationStatus::Cancelada->value)
            ->lockForUpdate()
            ->pluck('id')
            ->count();

        if ($companionsCount >= (int) $event->max_companions_per_member) {
            throw ValidationException::withMessages([
                'sponsor_member_id' => 'Se alcanzó el número máximo de acompañantes para este socio.',
            ]);
        }
    }

    protected function fillPricingFromEvent(): void
    {
        $event = $this->event;
        $registrationType = $this->resolveRegistrationType();

        if (! $event || ! $registrationType) {
            return;
        }

        $pricing = $event->priceFor($registrationType);

        $base = self::moneyToCents($pricing['amount']);
        $surcharge = self::moneyToCents($pricing['surcharge_amount']);
        $discount = self::moneyToCents($pricing['discount_amount']);

        $total = $base - $discount + $surcharge;

        if (
            min($base, $surcharge, $discount) < 0
            || $discount > $base
            || max($base, $surcharge, $discount, $total) > 9999999999
        ) {
            throw ValidationException::withMessages([
                'amount' => 'El importe de la inscripción no es válido.',
            ]);
        }

        $this->forceFill([
            'amount' => self::centsToMoney($base),
            'surcharge_amount' => self::centsToMoney($surcharge),
            'discount_amount' => self::centsToMoney($discount),
        ]);
    }

    protected function assignEventSequenceAndNumber(): void
    {
        DB::transaction(function (): void {
            $event = Event::query()
                ->lockForUpdate()
                ->findOrFail($this->event_id);

            $lastRegistration = static::query()
                ->where('event_id', $event->id)
                ->orderByDesc('registration_sequence')
                ->lockForUpdate()
                ->first(['registration_sequence']);

            $maximum = max(
                (int) $event->last_registration_sequence,
                (int) ($lastRegistration?->registration_sequence ?? 0)
            );

            if ($maximum >= 4294967295) {
                throw ValidationException::withMessages([
                    'registration_number' => 'Se ha alcanzado el límite de numeración de este evento.',
                ]);
            }

            $nextSequence = $maximum + 1;

            $event->update([
                'last_registration_sequence' => $nextSequence,
            ]);

            $this->registration_sequence = $nextSequence;

            $this->registration_number = sprintf(
                '%s-%04d',
                $event->event_code,
                $nextSequence
            );
        });
    }

    protected function resolveParticipantIdentifier(): string
    {
        $registrationType = $this->resolveRegistrationType();

        if ($registrationType === RegistrationType::Acompanante) {
            $name = $this->member?->full_name ?: 'Acompañante';
            $sponsor = $this->sponsorMember?->member_number_formatted;

            return $sponsor
                ? "Acompañante {$name} · Socio #{$sponsor}"
                : "Acompañante {$name}";
        }

        if ($registrationType === RegistrationType::Socio) {
            return 'Socio #'.(
                $this->member?->member_number_formatted ?: '-'
            );
        }

        return 'No socio '.($this->member?->full_name ?: '-');
    }

    protected function resolveRegistrationType(): ?RegistrationType
    {
        if ($this->registration_type instanceof RegistrationType) {
            return $this->registration_type;
        }

        if (! is_string($this->registration_type)) {
            return null;
        }

        return RegistrationType::tryFrom($this->registration_type);
    }

    protected function createRefundTransactions(): void
    {
        if ($this->is_invitation) {
            if ($this->transactions()->exists()) {
                throw ValidationException::withMessages(['status' => 'La invitación tiene movimientos contables inesperados. Revise su historial antes de cancelar.']);
            }

            return;
        }

        $refundDate = AssociationClock::today();

        $incomeTransactions = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->whereNull('parent_transaction_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->with([
                'childTransactions' => fn ($query) => $query
                    ->orderBy('id')
                    ->lockForUpdate(),
            ])
            ->get();

        if ($incomeTransactions->isEmpty()) {
            return;
        }

        foreach ($incomeTransactions as $incomeTransaction) {

            $alreadyReversed = $this->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->whereNull('parent_transaction_id')
                ->where('notes', "Reembolso de transacción #{$incomeTransaction->id}")
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($alreadyReversed) {
                continue;
            }

            $parentExpense = $this->transactions()->create([
                'type' => TransactionType::Gasto,
                'amount' => $incomeTransaction->amount,
                'date' => $refundDate,
                'description' => 'Reembolso '.$incomeTransaction->description,
                'source_type' => $this->refundSourceTypeFor($incomeTransaction),
                'payment_method' => $incomeTransaction->payment_method,
                'receipt_number' => $incomeTransaction->receipt_number,
                'notes' => "Reembolso de transacción #{$incomeTransaction->id}",
            ]);

            foreach ($incomeTransaction->childTransactions as $childIncomeTransaction) {
                $this->transactions()->create([
                    'type' => TransactionType::Gasto,
                    'amount' => $childIncomeTransaction->amount,
                    'date' => $refundDate,
                    'description' => 'Reembolso '.$childIncomeTransaction->description,
                    'parent_transaction_id' => $parentExpense->id,
                    'source_type' => $this->refundSourceTypeFor($childIncomeTransaction),
                    'payment_method' => $childIncomeTransaction->payment_method,
                    'receipt_number' => $childIncomeTransaction->receipt_number,
                    'notes' => "Reembolso de transacción #{$childIncomeTransaction->id}",
                ]);
            }
        }
    }

    public function isVentaEspecial(): bool
    {
        return ($this->event?->event_type ?? EventType::Evento) === EventType::Venta;
    }

    protected function refundSourceTypeFor(Transaction $transaction): TransactionSourceType
    {
        return match ($transaction->source_type) {
            TransactionSourceType::RecargoEvento => TransactionSourceType::ReembolsoRecargoEvento,
            TransactionSourceType::RecargoEspecial => TransactionSourceType::ReembolsoRecargoEspecial,
            TransactionSourceType::InscripcionEspecial,
            TransactionSourceType::BaseEspecial => TransactionSourceType::ReembolsoEspecial,
            default => TransactionSourceType::ReembolsoInscripcionEvento,
        };
    }

    private function receiptMovementMatches(
        Transaction $movement,
        TransactionType $type,
        TransactionSourceType $source,
        int $cents
    ): bool {
        return $cents > 0
            && $movement->type === $type
            && $movement->source_type === $source
            && $movement->amount === self::centsToMoney($cents)
            && $movement->receipt_number === $this->registration_number
            && $movement->payment_method === $this->payment_method
            && $movement->reference_type === $this->getMorphClass()
            && (string) $movement->reference_id === (string) $this->id;
    }

    private function matchingReceiptIncome(): ?Transaction
    {
        if ($this->is_invitation) {
            return null;
        }

        if (! in_array($this->status, [
            RegistrationStatus::Confirmada,
            RegistrationStatus::Cancelada,
        ], true)) {
            return null;
        }

        if (
            ! $this->event
            || blank($this->paid_at)
            || blank($this->registration_number)
            || blank($this->payment_method)
        ) {
            return null;
        }

        $base = self::moneyToCents($this->amount)
            - self::moneyToCents($this->discount_amount);

        $surcharge = self::moneyToCents($this->surcharge_amount);
        $total = $base + $surcharge;

        if ($base < 0 || $surcharge < 0 || $total <= 0) {
            return null;
        }

        $sale = $this->isVentaEspecial();

        $incomes = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->get();

        $roots = $incomes->whereNull('parent_transaction_id');

        if ($roots->count() !== 1) {
            return null;
        }

        $income = $roots->first();

        if (! $this->receiptMovementMatches(
            $income,
            TransactionType::Ingreso,
            $sale
                ? TransactionSourceType::InscripcionEspecial
                : TransactionSourceType::InscripcionEvento,
            $total
        )) {
            return null;
        }

        $expected = [];

        if ($base > 0) {
            $expected[] = [
                $sale
                    ? TransactionSourceType::BaseEspecial
                    : TransactionSourceType::BaseInscripcionEvento,
                $base,
            ];
        }

        if ($surcharge > 0) {
            $expected[] = [
                $sale
                    ? TransactionSourceType::RecargoEspecial
                    : TransactionSourceType::RecargoEvento,
                $surcharge,
            ];
        }

        $children = $income->childTransactions()->get();

        if (
            $children->count() !== count($expected)
            || $incomes->count() !== 1 + count($expected)
        ) {
            return null;
        }

        foreach ($expected as [$source, $amount]) {
            $matches = $children->filter(
                fn (Transaction $child) => $this->receiptMovementMatches(
                    $child,
                    TransactionType::Ingreso,
                    $source,
                    $amount
                )
            );

            if ($matches->count() !== 1) {
                return null;
            }
        }

        return $income;
    }

    public function canPrintReceipt(): bool
    {
        $base = self::moneyToCents($this->amount)
            - self::moneyToCents($this->discount_amount);

        $surcharge = self::moneyToCents($this->surcharge_amount);

        if ($this->is_invitation || ($base === 0 && $surcharge === 0)) {
            if ($this->is_invitation && (! $this->event || $this->isVentaEspecial() || ! filled($this->paid_at) || filled($this->payment_method) || min($base, $surcharge) < 0)) {
                return false;
            }

            return $this->status === RegistrationStatus::Confirmada
                && filled($this->registration_number)
                && ! $this->transactions()->exists();
        }

        return $this->matchingReceiptIncome() !== null;
    }

    public function canPrintRefundReceipt(): bool
    {
        if ($this->status !== RegistrationStatus::Cancelada) {
            return false;
        }

        $income = $this->matchingReceiptIncome();

        if (! $income) {
            return false;
        }

        $refunds = $this->transactions()
            ->where('type', TransactionType::Gasto->value)
            ->get();

        $roots = $refunds->whereNull('parent_transaction_id');

        if ($roots->count() !== 1) {
            return false;
        }

        $refund = $roots->first();

        if (
            ! $this->receiptMovementMatches(
                $refund,
                TransactionType::Gasto,
                $this->refundSourceTypeFor($income),
                self::moneyToCents($income->amount)
            )
            || $refund->notes !==
                "Reembolso de transacción #{$income->id}"
        ) {
            return false;
        }

        $originals = $income->childTransactions()->get();
        $children = $refund->childTransactions()->get();

        if (
            $children->count() !== $originals->count()
            || $refunds->count() !== 1 + $originals->count()
        ) {
            return false;
        }

        foreach ($originals as $original) {
            $matches = $children->filter(
                fn (Transaction $child) => $this->receiptMovementMatches(
                    $child,
                    TransactionType::Gasto,
                    $this->refundSourceTypeFor($original),
                    self::moneyToCents($original->amount)
                )
                    && $child->notes ===
                        "Reembolso de transacción #{$original->id}"
            );

            if ($matches->count() !== 1) {
                return false;
            }
        }

        return true;
    }
}
