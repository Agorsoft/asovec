<?php

namespace App\Models;

use App\Enums\MemberStatus;
use App\Enums\QuotaStatus;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Services\AssociationClock;

class Quota extends Model
{
    use HasFactory;

    protected $table = 'quotas';

    protected $fillable = [
        'member_id',
        'quota_type_id',
        'period_start',
        'period_end',
        'amount',
        'status',
        'due_date',
        'paid_at',
        'receipt_number',
        'payment_method',
        'notes',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'amount' => 'decimal:2',
        'status' => QuotaStatus::class,
        'due_date' => 'date',
        'paid_at' => 'datetime',
    ];

    private static function validateAmount(mixed $amount): void
    {
        Validator::make(
            ['amount' => $amount],
            [
                'amount' => [
                    'bail',
                    'required',
                    'numeric',
                    'decimal:0,2',
                    'min:0.01',
                    'max:99999999.99',
                ],
            ],
            [
                'amount.required' => 'El importe es obligatorio.',
                'amount.numeric' => 'Introduce un importe numérico.',
                'amount.decimal' => 'El importe admite un máximo de dos decimales.',
                'amount.min' => 'El importe mínimo de una cuota es 0,01 €.',
                'amount.max' => 'El importe supera el máximo permitido.',
            ]
        )->validate();
    }

    public static function createAtCurrentTariff(array $attributes): self
    {
        if (array_key_exists('amount', $attributes)) {
            self::validateAmount($attributes['amount']);
        }
        return DB::transaction(function () use ($attributes): self {

            $quota = new static($attributes);

            $quota->lockMemberForAccounting();

            $quotaType = QuotaType::query()
                ->lockForUpdate()
                ->find($quota->quota_type_id);

            if (! $quotaType || $quotaType->default_amount === null) {
                throw ValidationException::withMessages([
                    'quota_type_id' =>
                        'El tipo de cuota no tiene un importe configurado.',
                ]);
            }

            if (array_key_exists('amount', $attributes)
                && $quota->amount !== $quotaType->default_amount) {

                throw ValidationException::withMessages([
                    'amount' =>
                        'La tarifa ha cambiado. Recarga la página antes de crear la cuota.',
                ]);
            }

            $quota->amount = $quotaType->default_amount;

            if (! $quota->save()) {
                throw new \RuntimeException(
                    'No se ha podido crear la cuota.'
                );
            }

            return $quota;
        });
    }

    public function save(array $options = [])
    {
        self::validateAmount(
            $this->getAttributes()['amount'] ?? null
        );
        return DB::transaction(function () use ($options) {
            $this->lockMemberForAccounting();

            $targetType = null;

            if ($this->exists
                && $this->isDirty('quota_type_id')
                && in_array($this->getOriginal('status'), [
                    QuotaStatus::Pendiente,
                    QuotaStatus::Vencida,
                ], true)) {

                $types = QuotaType::query()
                    ->whereIn('id', [
                        $this->getRawOriginal('quota_type_id'),
                        $this->quota_type_id,
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $targetType = $types->get($this->quota_type_id);
            }

            if ($this->exists) {
                $current = static::query()
                    ->lockForUpdate()
                    ->findOrFail($this->getKey());

                if ($current->status !== $this->getOriginal('status')) {
                    throw ValidationException::withMessages([
                        'status' => 'La cuota ha cambiado. Recarga la página antes de continuar.',
                    ]);
                }

                if ($this->isDirty('status')) {
                    $this->ensureAccountingSnapshotIsCurrent($current);
                }

                if (in_array($current->status, [
                    QuotaStatus::Pendiente,
                    QuotaStatus::Vencida,
                ], true) && $this->isDirty(['amount', 'quota_type_id'])) {

                    $this->ensureAccountingSnapshotIsCurrent($current);

                    if (! $this->isDirty('quota_type_id')) {
                        throw ValidationException::withMessages([
                            'amount' => 'El importe de la cuota solo se puede modificar desde su tipo de cuota.',
                        ]);
                    }

                    if ($current->transactions()
                        ->lockForUpdate()
                        ->first(['id']) !== null) {

                        throw ValidationException::withMessages([
                            'quota_type_id' => 'No se puede cambiar el tipo de una cuota con movimientos económicos.',
                        ]);
                    }

                    if (! $targetType || $targetType->default_amount === null) {
                        throw ValidationException::withMessages([
                            'quota_type_id' => 'El tipo de cuota no tiene un importe válido configurado.',
                        ]);
                    }

                    $this->amount = $targetType->default_amount;
                }
            }

            return parent::save($options);
        });
    }

    public function delete()
    {
        return DB::transaction(function () {
            if ($this->exists) {
                $this->lockMemberForAccounting();
            }

            return parent::delete();
        });
    }

    protected function ensureAccountingSnapshotIsCurrent(
        self $current
    ): void {
        $fields = [
            'member_id',
            'quota_type_id',
            'period_start',
            'period_end',
            'amount',
            'due_date',
            'paid_at',
            'receipt_number',
            'payment_method',
        ];

        $normalize = static function (mixed $value): ?string {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d H:i:s');
            }

            return $value === null ? null : (string) $value;
        };

        foreach ($fields as $field) {
            $original = $normalize($this->getOriginal($field));

            $persisted = $normalize(
                $current->getAttribute($field)
            );

            if ($original !== $persisted) {
                throw ValidationException::withMessages([
                    'status' => 'Los datos económicos de la cuota han cambiado. Recarga la página antes de continuar.',
                ]);
            }
        }
    }

    protected function lockMemberForAccounting(): void
    {
        $memberId = $this->exists
            ? $this->getRawOriginal('member_id')
            : $this->member_id;

        Member::query()
            ->lockForUpdate()
            ->findOrFail($memberId, ['id']);
    }

    protected static function booted(): void
    {
        static::creating(function (self $quota): void {
            if (! filled($quota->quota_type_id)) {
                $quota->quota_type_id = QuotaType::query()->oldest('id')->value('id');
            }

            $status = $quota->status instanceof QuotaStatus
                ? $quota->status
                : QuotaStatus::tryFrom((string) $quota->status);

            if ($status === QuotaStatus::Pagada) {
                $quota->receipt_number = $quota->receipt_number
                    ?: Association::nextReceiptNumber();

                $quota->paid_at ??= AssociationClock::localDateTime();

                $quota->payment_method = $quota->payment_method
                    ?: 'Transferencia';
            }
        });

        static::created(function (self $quota): void {
            $quota->syncMemberStatusFromCurrentPaidCoverage($quota->status === QuotaStatus::Pagada);

            if ($quota->status === QuotaStatus::Pagada) {
                $quota->createIncomeTransaction($quota->payment_method ?: 'Transferencia');
            }
        });

        static::updating(function (self $quota): void {
            $previousStatus = $quota->getRawOriginal('status');

            if ($quota->isDirty('member_id')) {
                throw ValidationException::withMessages([
                    'member_id' => 'No se puede cambiar el socio de una cuota existente. Cancele la cuota y cree una nueva.',
                ]);
            }
            $historicalFields = [
                'member_id',
                'quota_type_id',
                'period_start',
                'period_end',
                'amount',
                'due_date',
                'paid_at',
                'receipt_number',
                'payment_method',
            ];

            // Proteger los datos económicos e históricos.
            if (in_array($previousStatus, [
                QuotaStatus::Pagada->value,
                QuotaStatus::Cancelada->value,
            ], true)) {
                foreach ($historicalFields as $field) {
                    if ($quota->isDirty($field)) {
                        throw ValidationException::withMessages([
                            $field => 'No se pueden modificar los datos históricos de una cuota pagada o cancelada.',
                        ]);
                    }
                }
            }

            if (! $quota->isDirty('status')) {
                return;
            }

            // Una cuota cancelada no puede recuperar otro estado.
            if ($previousStatus === QuotaStatus::Cancelada->value) {
                throw ValidationException::withMessages([
                    'status' => 'No se puede modificar el estado de una cuota Cancelada; cree una nueva.',
                ]);
            }

            // Una cuota pagada únicamente puede pasar a Cancelada.
            if ($previousStatus === QuotaStatus::Pagada->value
                && $quota->status !== QuotaStatus::Cancelada) {
                throw ValidationException::withMessages([
                    'status' => 'Una cuota pagada solamente puede cancelarse.',
                ]);
            }

            // Preparar el pago si se realiza mediante un cambio de estado.
            if ($quota->status === QuotaStatus::Pagada) {
                if ($quota->transactions()
                    ->where('type', TransactionType::Ingreso->value)
                    ->exists()) {
                    throw ValidationException::withMessages([
                        'status' => 'La cuota ya tiene ingresos asociados. Revise su historial contable.',
                    ]);
                }

                $quota->paid_at ??= AssociationClock::localDateTime();

                $quota->receipt_number = $quota->receipt_number
                    ?: Association::nextReceiptNumber();

                $quota->payment_method = $quota->payment_method
                    ?: 'Transferencia';

                return;
            }

            if ($quota->status !== QuotaStatus::Cancelada) {
                return;
            }

            // Mantener las condiciones originales de devolución.
            $quota->ensureCanBeCancelled();

            if ($previousStatus !== QuotaStatus::Pagada->value) {
                return;
            }

            $quota->createRefundTransactions();
        });

        static::updated(function (self $quota): void {
            if (! $quota->wasChanged('status')) {
                return;
            }

            $previousStatus = $quota->getPrevious()['status'] ?? null;

            if (! in_array($quota->status, [
                QuotaStatus::Pagada,
                QuotaStatus::Cancelada,
            ], true) && $previousStatus !== QuotaStatus::Pagada->value) {
                return;
            }

            $quota->syncMemberStatusFromCurrentPaidCoverage(
                $quota->status === QuotaStatus::Pagada
            );

            if ($quota->status === QuotaStatus::Pagada) {
                $quota->createIncomeTransaction(
                    $quota->payment_method ?: 'Transferencia',
                    $quota->notes,
                    $quota->receipt_number
                );
            }
        });

        static::deleting(function (self $quota): void {
            $current = static::query()
                ->lockForUpdate()
                ->findOrFail($quota->getKey());

            if (in_array($current->status, [
                QuotaStatus::Pagada,
                QuotaStatus::Cancelada,
            ], true)) {
                throw ValidationException::withMessages([
                    'delete' => 'No se pueden eliminar cuotas con estado Pagada o Cancelada.',
                ]);
            }

            $hasTransactions = $current->transactions()
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasTransactions) {
                throw ValidationException::withMessages([
                    'delete' => 'No se puede eliminar una cuota con movimientos económicos asociados.',
                ]);
            }
        });

        static::deleted(function (self $quota): void {
            $quota->syncMemberStatusFromCurrentPaidCoverage();
        });
    }

    // Relationships
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function quotaType(): BelongsTo
    {
        return $this->belongsTo(QuotaType::class, 'quota_type_id');
    }

    public function transactions(): MorphMany
    {
        return $this->morphMany(Transaction::class, 'reference');
    }

    public function markAsPaid(string $paymentMethod, ?string $notes = null): void
    {

            DB::transaction(function () use ($paymentMethod, $notes): void {
                $this->lockMemberForAccounting();

                $quota = static::query()
                    ->lockForUpdate()
                    ->findOrFail($this->getKey());

            // Repetir un cobro no debe modificar el pago original.
            if ($quota->status === QuotaStatus::Pagada) {
                return;
            }

            // Una cuota cancelada no puede volver a cobrarse.
            if ($quota->status === QuotaStatus::Cancelada) {
                throw ValidationException::withMessages([
                    'status' => 'No se puede cobrar una cuota cancelada. Cree una nueva cuota.',
                ]);
            }

            // Solo se pueden cobrar cuotas pendientes o vencidas.
            if (! in_array($quota->status, [
                QuotaStatus::Pendiente,
                QuotaStatus::Vencida,
            ], true)) {
                throw ValidationException::withMessages([
                    'status' => 'El estado de la cuota no permite registrar el cobro.',
                ]);
            }

            $this->ensureAccountingSnapshotIsCurrent($quota);

            // No cobrar nuevamente una cuota con ingresos previos.
            if ($quota->transactions()
                ->where('type', TransactionType::Ingreso->value)
                ->exists()) {
                throw ValidationException::withMessages([
                    'status' => 'La cuota ya tiene ingresos asociados. Revise su historial contable.',
                ]);
            }

            $receiptNumber = $quota->receipt_number
                ?: Association::nextReceiptNumber();

            $quota->forceFill([
                'status' => QuotaStatus::Pagada,
                'paid_at' => AssociationClock::localDateTime(),
                'receipt_number' => $receiptNumber,
                'payment_method' => $paymentMethod,
                'notes' => $notes ?: $quota->notes,
            ])->save();
        });

        $this->refresh();
    }

    public function effectiveStatus(?CarbonInterface $at = null): QuotaStatus
    {
        $at ??= AssociationClock::now();

        if (
            $this->status === QuotaStatus::Pendiente
            && $this->due_date
            && $this->due_date->toDateString() < $at->toDateString()
        ) {
            return QuotaStatus::Vencida;
        }

        return $this->status;
    }

    public function isCurrentPeriod(?CarbonInterface $at = null): bool
    {
        $at ??= AssociationClock::now();

        if (! $this->period_start || ! $this->period_end) {
            return false;
        }

        $date = $at->toDateString();

        return $this->period_start->toDateString() <= $date
            && $this->period_end->toDateString() >= $date;
    }

    public function isPastPeriod(?CarbonInterface $at = null): bool
    {
        $at ??= AssociationClock::now();

        if (! $this->period_end) {
            return false;
        }

        return $this->period_end->toDateString() < $at->toDateString();
    }

    public function canBeCancelled(?CarbonInterface $cancelledAt = null): bool
    {
        try {
            $this->ensureCanBeCancelled($cancelledAt);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function ensureCanBeCancelled(?CarbonInterface $cancelledAt = null): void
    {
        $cancelledAt ??= AssociationClock::now();

        if ($this->isPastPeriod($cancelledAt)) {
            throw ValidationException::withMessages([
                'status' => 'No se pueden cancelar cuotas de periodos anteriores al actual.',
            ]);
        }

        if (! $this->paid_at) {
            return;
        }

        $refundDays = max((int) ($this->quotaType?->refund_days ?? 0), 0);
        $lastCancellationDate = $this->paid_at->copy()->startOfDay()->addDays($refundDays);

        if ($cancelledAt->toDateString() > $lastCancellationDate->toDateString()) {
            throw ValidationException::withMessages([
                'status' => 'No se puede cancelar la cuota fuera del plazo de devolución.',
            ]);
        }
    }

    protected function createIncomeTransaction(string $paymentMethod, ?string $notes = null, ?string $receiptNumber = null): void
    {
        $memberNumber = $this->member?->member_number ?? '-';
        $periodLabel = $this->resolveNaturalPeriodLabel();
        $transactionDate = $this->paid_at?->toDateString() ?? AssociationClock::today();

        $alreadyExists = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->where('source_type', TransactionSourceType::Cuota->value)
            ->exists();

        if ($alreadyExists) {
            return;
        }

        $this->transactions()->create([
            'type' => TransactionType::Ingreso,
            'amount' => $this->amount,
            'date' => $transactionDate,
            'description' => "Cuota Socio #{$memberNumber} · Periodo {$periodLabel}",
            'source_type' => TransactionSourceType::Cuota,
            'payment_method' => $paymentMethod,
            'receipt_number' => $receiptNumber ?: $this->receipt_number,
            'notes' => $notes,
        ]);
    }

    protected function resolveNaturalPeriodLabel(): string
    {
        if (! $this->period_start || ! $this->period_end) {
            return (string) AssociationClock::year();
        }

        $isAnnualNaturalPeriod = $this->period_start->copy()->startOfYear()->isSameDay($this->period_start)
            && $this->period_end->copy()->endOfYear()->isSameDay($this->period_end)
            && $this->period_start->year === $this->period_end->year;

        if ($isAnnualNaturalPeriod) {
            return (string) $this->period_start->year;
        }

        return $this->period_start->format('d/m/Y').' - '.$this->period_end->format('d/m/Y');
    }

    protected function createRefundTransactions(): void
    {
        $incomeTransactions = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->lockForUpdate()
            ->get();

        if ($incomeTransactions->isEmpty()) {
            return;
        }

        $memberNumber = $this->member?->member_number ?? '-';
        $periodLabel = $this->resolveNaturalPeriodLabel();

        foreach ($incomeTransactions as $incomeTransaction) {
            $alreadyReversed = $this->transactions()
                ->where('type', TransactionType::Gasto->value)
                ->where('notes', "Reembolso de transacción #{$incomeTransaction->id}")
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($alreadyReversed) {
                continue;
            }

            $this->transactions()->create([
                'type' => TransactionType::Gasto,
                'amount' => $incomeTransaction->amount,
                'date' => AssociationClock::today(),
                'description' => "Devolución Cuota Socio #{$memberNumber} · Periodo {$periodLabel}",
                'source_type' => TransactionSourceType::ReembolsoCuota,
                'payment_method' => $incomeTransaction->payment_method,
                'receipt_number' => $incomeTransaction->receipt_number,
                'notes' => "Reembolso de transacción #{$incomeTransaction->id}",
            ]);
        }
    }

    protected function syncMemberStatusFromCurrentPaidCoverage(bool $newPayment = false): void
    {

        $member = $this->member()
            ->lockForUpdate()
            ->first();

        $this->setRelation('member', $member);

        if (! $member || ! $member->isSocio()) {
            return;
        }

        if ($member->status === MemberStatus::Baja && (! $newPayment || ! $this->isCurrentPeriod())) {
            return;
        }

        if (static::memberHasCurrentPaidCoverage($member->id)) {
            $updates = [];

            if ($member->status !== MemberStatus::Activo) {
                $updates['status'] = MemberStatus::Activo;
                $updates['left_at'] = null;
            }

            if (! filled($member->member_number)) {
                $updates['member_number'] = (string) Association::nextMemberNumber();
            }

            if (! $member->joined_at) {
                $updates['joined_at'] = AssociationClock::today();
            }

            if ($updates !== []) {
                $member->update($updates);
            }

            return;
        }

        if ($member->status === MemberStatus::Activo) {
            $member->update(['status' => MemberStatus::Pendiente]);
        }
    }

    protected static function memberHasCurrentPaidCoverage(
        int $memberId,
        ?CarbonInterface $at = null
    ): bool {
        $at ??= AssociationClock::now();

        return static::query()
            ->where('member_id', $memberId)
            ->where('status', QuotaStatus::Pagada)
            ->whereDate('period_start', '<=', $at->toDateString())
            ->whereDate('period_end', '>=', $at->toDateString())
            ->lockForUpdate()
            ->first(['id']) !== null;
    }

    public static function existsForMemberPeriod(
        int $memberId,
        string $periodStart,
        string $periodEnd,
        ?int $ignoreQuotaId = null,
    ): bool {
        return static::query()
            ->where('member_id', $memberId)
            ->where('status', '!=', QuotaStatus::Cancelada->value)
            ->whereDate('period_start', $periodStart)
            ->whereDate('period_end', $periodEnd)
            ->when($ignoreQuotaId, fn ($query) => $query->whereKeyNot($ignoreQuotaId))
            ->exists();
    }

    private function matchingReceiptIncome(): ?Transaction
    {
        if (! in_array($this->status, [
            QuotaStatus::Pagada,
            QuotaStatus::Cancelada,
        ], true)) {
            return null;
        }

        if (
            blank($this->receipt_number)
            || blank($this->paid_at)
            || blank($this->payment_method)
        ) {
            return null;
        }

        $incomes = $this->transactions()
            ->where('type', TransactionType::Ingreso->value)
            ->where('source_type', TransactionSourceType::Cuota->value)
            ->whereNull('parent_transaction_id')
            ->get();

        if ($incomes->count() !== 1) {
            return null;
        }

        $income = $incomes->first();

        if (
            $income->amount !== $this->amount
            || $income->receipt_number !== $this->receipt_number
            || $income->payment_method !== $this->payment_method
            || (float) $income->amount <= 0
        ) {
            return null;
        }

        return $income;
    }

    public function canPrintReceipt(): bool
    {
        return $this->matchingReceiptIncome() !== null;
    }

    public function canPrintRefundReceipt(): bool
    {
        if ($this->status !== QuotaStatus::Cancelada) {
            return false;
        }

        $income = $this->matchingReceiptIncome();

        if (! $income) {
            return false;
        }

        $refunds = $this->transactions()
            ->where('type', TransactionType::Gasto->value)
            ->where('source_type', TransactionSourceType::ReembolsoCuota->value)
            ->whereNull('parent_transaction_id')
            ->get();

        if ($refunds->count() !== 1) {
            return false;
        }

        $refund = $refunds->first();

        return $refund->amount === $income->amount
            && $refund->receipt_number === $income->receipt_number
            && $refund->payment_method === $income->payment_method
            && $refund->notes === "Reembolso de transacción #{$income->id}";
    }

    public function canPrintPendingNotice(): bool
    {
        return in_array($this->status, [
            QuotaStatus::Pendiente,
            QuotaStatus::Vencida,
        ], true);
    }
}
