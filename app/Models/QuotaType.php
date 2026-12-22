<?php

namespace App\Models;

use App\Enums\PaymentPeriod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Enums\QuotaStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QuotaType extends Model
{
    use HasFactory;

    protected $table = 'quota_types';

    protected $fillable = [
        'name',
        'description',
        'period_type',
        'period_reference_date',
        'default_amount',
        'align_period_start',
        'grace_days',
        'refund_days',
        'sort_order',
    ];

    protected $casts = [
        'period_type' => PaymentPeriod::class,
        'period_reference_date' => 'date',
        'default_amount' => 'decimal:2',
        'align_period_start' => 'boolean',
        'grace_days' => 'integer',
        'refund_days' => 'integer',
        'sort_order' => 'integer',
    ];

    public function save(array $options = [])
    {
        Validator::make(
            [
                'default_amount' =>
                    $this->getAttributes()['default_amount'] ?? null,
            ],
            [
                'default_amount' => [
                    'bail',
                    'required',
                    'numeric',
                    'decimal:0,2',
                    'min:0.01',
                    'max:99999999.99',
                ],
            ]
        )->validate();

        return DB::transaction(function () use ($options) {

            if (! $this->exists) {
                return parent::save($options);
            }

            $current = static::query()
                ->lockForUpdate()
                ->findOrFail($this->getKey());

            if (! $this->isDirty('default_amount')) {
                return parent::save($options);
            }

            if ($current->default_amount !==
                $this->getOriginal('default_amount')) {

                throw ValidationException::withMessages([
                    'default_amount' =>
                        'El importe del tipo de cuota ha cambiado. Recarga la página antes de continuar.',
                ]);
            }

            $newAmount = $this->default_amount;

            $quotas = Quota::query()
                ->where('quota_type_id', $this->getKey())
                ->whereIn('status', [
                    QuotaStatus::Pendiente->value,
                    QuotaStatus::Vencida->value,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $eligibleIds = [];

            foreach ($quotas as $quota) {

                if ($quota->amount === $newAmount) {
                    continue;
                }

                if ($quota->transactions()
                    ->lockForUpdate()
                    ->first(['id']) !== null) {
                    continue;
                }

                $eligibleIds[] = $quota->id;
            }

            if ($eligibleIds !== []) {
                DB::table('quotas')
                    ->whereIn('id', $eligibleIds)
                    ->where('quota_type_id', $this->getKey())
                    ->whereIn('status', [
                        QuotaStatus::Pendiente->value,
                        QuotaStatus::Vencida->value,
                    ])
                    ->update([
                        'amount' => $newAmount,
                        'updated_at' => now(),
                    ]);
            }

            if (! parent::save($options)) {
                throw new \RuntimeException(
                    'No se ha podido guardar el tipo de cuota.'
                );
            }

            return true;
        });
    }

    // Relationships
    public function quotas()
    {
        return $this->hasMany(Quota::class, 'quota_type_id');
    }
}
