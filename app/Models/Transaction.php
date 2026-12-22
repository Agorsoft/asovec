<?php

namespace App\Models;

use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory;

    protected $fillable = [
        'type',
        'amount',
        'date',
        'description',
        'parent_transaction_id',
        'category_id',
        'source_type',
        'payment_method',
        'reference_type',
        'reference_id',
        'receipt_number',
        'notes',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'amount' => 'decimal:2',
        'date' => 'date',
        'source_type' => TransactionSourceType::class,
    ];

    protected static function booted(): void
    {
        static::saving(function (self $transaction): void {
            Validator::make(
                [
                    'amount' =>
                        $transaction->getAttributes()['amount'] ?? null,
                ],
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
                    'amount.min' => 'El importe mínimo es 0,01 €.',
                    'amount.max' => 'El importe supera el máximo permitido.',
                ]
            )->validate();
        });
        static::deleting(function (self $transaction): void {
            if ($transaction->hasProtectedHistory()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'transaction' => 'No se puede eliminar un movimiento contable protegido o con partidas relacionadas.',
                ]);
            }
        });
    }

    public function hasProtectedHistory(): bool
    {
        return $this->source_type !== \App\Enums\TransactionSourceType::Manual
            || $this->parent_transaction_id !== null
            || $this->childTransactions()->exists();
    }

    public function parentTransaction(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_transaction_id');
    }

    public function childTransactions(): HasMany
    {
        return $this->hasMany(self::class, 'parent_transaction_id');
    }

    public function scopeRoot(Builder $query): Builder
    {
        return $query->whereNull('parent_transaction_id');
    }

    public function scopeChildrenFirst(Builder $query): Builder
    {
        return $query->orderByRaw('coalesce(parent_transaction_id, id) asc')
            ->orderByRaw('case when parent_transaction_id is null then 0 else 1 end asc')
            ->orderBy('id');
    }

    public function scopeBasePrice(Builder $query): Builder
    {
        return $query->whereIn('source_type', array_map(
            fn (TransactionSourceType $sourceType): string => $sourceType->value,
            TransactionSourceType::basePriceCases(),
        ));
    }

    public function scopeSurcharge(Builder $query): Builder
    {
        return $query->whereIn('source_type', array_map(
            fn (TransactionSourceType $sourceType): string => $sourceType->value,
            TransactionSourceType::surchargeCases(),
        ));
    }

    public function isBasePrice(): bool
    {
        return $this->source_type?->isBasePrice() ?? false;
    }

    public function isSurcharge(): bool
    {
        return $this->source_type?->isSurcharge() ?? false;
    }

    public function sourceLabel(): string
    {
        return $this->source_type?->getLabel()
            ?? $this->category?->name
            ?? 'Sin origen';
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
}
