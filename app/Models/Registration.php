<?php

namespace App\Models;

use App\Enums\EventType;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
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

    protected function totalAmount(): Attribute
    {
        return Attribute::make(
            get: fn (): string => number_format((float) $this->amount + (float) $this->surcharge_amount - (float) $this->discount_amount, 2, '.', ''),
        );
    }

    /** Hold the campaign lock until the sale and its accounting records are committed. */
    public function save(array $options = [])
    {
        return DB::transaction(function () use ($options) {
            $event = Event::query()->lockForUpdate()->find($this->exists ? $this->getRawOriginal('event_id') : $this->event_id);
            if (! $this->exists && $event) {
                $this->setRelation('event', $event);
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
                    $this->paid_at ??= now();
                    if (! filled($this->payment_method)) {
                        $this->payment_method = Association::defaultPaymentMethod() ?: 'Transferencia';
                    }
                }
            } elseif ($this->exists && $this->isDirty('event_id') && Event::query()->find($this->event_id)?->event_type === EventType::Venta) {
                throw ValidationException::withMessages(['event_id' => 'No se puede trasladar una inscripción a una venta especial.']);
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

            // Apply payment defaults before the model events run, including free registrations.
            if ($event && $event->event_type !== EventType::Venta && (
                ($this->exists && (float) $this->getRawOriginal('discount_amount') > 0)
                || (! $this->exists && $this->registration_type && $event->priceFor($this->registration_type)['discount_amount'] > 0)
            )) {
                $this->status ??= RegistrationStatus::Pendiente;
                if ($this->status === RegistrationStatus::Confirmada && (! $this->exists || $this->getOriginal('status') === RegistrationStatus::Pendiente)) {
                    $this->paid_at ??= now();
                    if (! filled($this->payment_method)) {
                        $this->payment_method = Association::defaultPaymentMethod() ?: 'Transferencia';
                    }
                }
            }

            return parent::save($options);
        });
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
            $member = Member::query()->findOrFail($current->member_id);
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
                $registration->paid_at = now();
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
            if ($registration->isVentaEspecial()) {
                throw ValidationException::withMessages(['status' => 'Cancela la venta para conservar su historial económico.']);
            }
            $registration->transactions()->delete();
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

    public function confirm(string $paymentMethod, ?string $notes = null): void
    {
        if ($this->status === RegistrationStatus::Confirmada && ($this->isVentaEspecial() || (float) $this->discount_amount > 0 || $this->hasIncomeTransactions())) {
            return;
        }

        $this->forceFill([
            'status' => RegistrationStatus::Confirmada,
            'paid_at' => now(),
            'payment_method' => $paymentMethod,
            'notes' => $notes ?? $this->notes,
        ])->save();

        $this->syncIncomeTransactions();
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

        if ((float) $this->amount + (float) $this->surcharge_amount - (float) $this->discount_amount <= 0) {
            return;
        }

        if (! filled($this->paid_at)) {
            $this->forceFill(['paid_at' => now()])->saveQuietly();
        }

        $paymentMethod = filled($this->payment_method)
            ? (string) $this->payment_method
            : (Association::defaultPaymentMethod() ?: 'Transferencia');

        if (! filled($this->payment_method)) {
            $this->forceFill(['payment_method' => $paymentMethod])->saveQuietly();
        }

        $participant = $this->resolveParticipantIdentifier();
        $eventName = $this->event?->name ?? 'Evento';
        $registrationType = $this->resolveRegistrationType();
        $typeLabel = $registrationType?->getLabel() ?? 'Inscripción';
        $registrationCode = $this->registration_number ?: 'SIN-CODIGO';
        $receiptNumber = $this->registration_number;

        $isEspecial = $this->isVentaEspecial();

        $parentIncome = $this->transactions()->create([
            'type' => TransactionType::Ingreso,
            'amount' => (float) $this->amount + (float) $this->surcharge_amount - (float) $this->discount_amount,
            'date' => now()->toDateString(),
            'description' => "Inscripción {$eventName} · {$participant} · {$registrationCode}",
            'source_type' => $isEspecial ? TransactionSourceType::InscripcionEspecial : TransactionSourceType::InscripcionEvento,
            'payment_method' => $paymentMethod,
            'receipt_number' => $receiptNumber,
            'notes' => $this->notes,
        ]);

        $this->transactions()->create([
            'type' => TransactionType::Ingreso,
            'amount' => (float) $this->amount - (float) $this->discount_amount,
            'date' => now()->toDateString(),
            'description' => "Base {$eventName} · {$participant} · {$registrationCode}",
            'parent_transaction_id' => $parentIncome->id,
            'source_type' => $isEspecial ? TransactionSourceType::BaseEspecial : TransactionSourceType::BaseInscripcionEvento,
            'payment_method' => $paymentMethod,
            'receipt_number' => $receiptNumber,
            'notes' => $this->notes,
        ]);

        if ((float) $this->surcharge_amount <= 0) {
            return;
        }

        $this->transactions()->create([
            'type' => TransactionType::Ingreso,
            'amount' => $this->surcharge_amount,
            'date' => now()->toDateString(),
            'description' => "Recargo {$eventName} · {$participant} · {$registrationCode}",
            'parent_transaction_id' => $parentIncome->id,
            'source_type' => $isEspecial ? TransactionSourceType::RecargoEspecial : TransactionSourceType::RecargoEvento,
            'payment_method' => $paymentMethod,
            'receipt_number' => $receiptNumber,
            'notes' => $this->notes,
        ]);
    }

    protected function validateRegistrationRules(): void
    {
        $event = $this->relationLoaded('event') ? $this->event : $this->event()->first();
        $member = $event?->event_type === EventType::Venta ? $this->member()->lockForUpdate()->first() : $this->member()->first();
        $registrationType = $this->resolveRegistrationType();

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
            ->exists();

        if ($existingRegistration) {
            throw ValidationException::withMessages([
                'member_id' => 'Este participante ya está inscrito en el evento.',
            ]);
        }

        if ($registrationType !== RegistrationType::Acompanante) {
            $this->sponsor_member_id = null;

            return;
        }

        if (! filled($this->sponsor_member_id)) {
            throw ValidationException::withMessages([
                'sponsor_member_id' => 'Un acompañante requiere un socio patrocinador.',
            ]);
        }

        $sponsor = Member::query()->find($this->sponsor_member_id);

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
            ->count();

        if ($companionsCount >= (int) $event->max_companions_per_member) {
            throw ValidationException::withMessages([
                'sponsor_member_id' => 'Se alcanzó el número máximo de acompañantes para este socio.',
            ]);
        }
    }

    protected function fillPricingFromEvent(): void
    {
        $event = $this->event()->first();
        $registrationType = $this->resolveRegistrationType();

        if (! $event || ! $registrationType) {
            return;
        }

        $pricing = $event->priceFor($registrationType);

        // Discounts are determined by the event, never by submitted form data.
        $this->discount_amount = $pricing['discount_amount'];
        if ((float) $event->member_discount > 0 || (float) $event->companion_discount > 0) {
            $this->amount = $pricing['amount'];
            $this->surcharge_amount = $pricing['surcharge_amount'];
        }

        if (! filled($this->amount)) {
            $this->amount = $pricing['amount'];
        }

        if (! filled($this->surcharge_amount)) {
            $this->surcharge_amount = $pricing['surcharge_amount'];
        }
    }

    protected function assignEventSequenceAndNumber(): void
    {
        if (filled($this->registration_number) && filled($this->registration_sequence)) {
            return;
        }

        DB::transaction(function (): void {
            $event = Event::query()->lockForUpdate()->findOrFail($this->event_id);
            $nextSequence = $event->last_registration_sequence + 1;

            $event->update([
                'last_registration_sequence' => $nextSequence,
            ]);

            $this->registration_sequence = $nextSequence;
            $this->registration_number = sprintf('%s-%04d', $event->event_code, $nextSequence);
        });
    }

    protected function resolveParticipantIdentifier(): string
    {
        $registrationType = $this->resolveRegistrationType();

        if ($registrationType === RegistrationType::Acompanante) {
            $name = $this->member?->full_name ?: 'Acompañante';
            $sponsor = $this->sponsorMember?->member_number_formatted;

            return $sponsor ? "Acompañante {$name} · Socio #{$sponsor}" : "Acompañante {$name}";
        }

        if ($this->member?->member_type === MemberType::Socio) {
            return 'Socio #'.($this->member->member_number_formatted ?: '-');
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
        $incomeTransactions = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->whereNull('parent_transaction_id')
            ->with('childTransactions')
            ->get();

        if ($incomeTransactions->isEmpty()) {
            return;
        }

        foreach ($incomeTransactions as $incomeTransaction) {
            $alreadyReversed = $this->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->whereNull('parent_transaction_id')
                ->where('notes', "Reembolso de transacción #{$incomeTransaction->id}")
                ->exists();

            if ($alreadyReversed) {
                continue;
            }

            $parentExpense = $this->transactions()->create([
                'type' => TransactionType::Gasto,
                'amount' => $incomeTransaction->amount,
                'date' => now()->toDateString(),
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
                    'date' => now()->toDateString(),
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
}
