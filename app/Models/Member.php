<?php

namespace App\Models;

use App\Enums\Gender;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\PaymentMethod;
use App\Enums\QuotaStatus;
use App\Enums\SepaMandateStatus;
use App\Enums\SepaSequenceType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Services\AssociationClock;

class Member extends Model
{
    use HasFactory;

    protected $table = 'members';

    public function save(array $options = [])
    {
        if (! $this->exists || ! $this->isDirty('status')) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options) {
            $current = static::query()
                ->lockForUpdate()
                ->findOrFail($this->getKey());

            if ($current->status !== $this->getOriginal('status')) {
                throw ValidationException::withMessages([
                    'status' => 'El estado del socio ha cambiado. Recarga la página antes de continuar.',
                ]);
            }

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::deleting(function (self $member): void {
            if ($member->hasProtectedHistory()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'member' => 'No se puede eliminar una persona con historial de cuotas o inscripciones.',
                ]);
            }
        });

        static::updated(function (self $member): void {
            if (
                $member->wasChanged('status')
                && $member->status === MemberStatus::Baja
                && $member->getRawOriginal('status') === MemberStatus::Pendiente->value
            ) {
                $pendingQuotas = $member->quotas()
                    ->where('status', QuotaStatus::Pendiente->value)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($pendingQuotas as $quota) {
                    $hasTransactions = $quota->transactions()
                        ->lockForUpdate()
                        ->first(['id']) !== null;

                    if ($hasTransactions) {
                        throw ValidationException::withMessages([
                            'status' => 'No se puede dar de baja al socio porque tiene cuotas pendientes con movimientos económicos asociados.',
                        ]);
                    }
                }

                if ($pendingQuotas->isNotEmpty()) {
                    $member->quotas()
                        ->whereIn('id', $pendingQuotas->modelKeys())
                        ->where('status', QuotaStatus::Pendiente->value)
                        ->update([
                            'status' => QuotaStatus::Cancelada->value,
                        ]);
                }
            }
        });
    }

    protected $attributes = [
        'gender' => Gender::NoDefinido,
        'member_type' => MemberType::Socio,
        'status' => MemberStatus::Pendiente,
    ];

    protected $fillable = [
        'member_number',
        'first_name',
        'last_name',
        'dni',
        'email',
        'phone',
        'address',
        'city',
        'province',
        'postal_code',
        'birth_date',
        'gender',
        'photo_path',
        'payment_method_id',
        'sepa_mandate_reference',
        'sepa_mandate_signed_at',
        'sepa_mandate_status',
        'sepa_sequence_type',
        'bank_account_holder',
        'bank_iban',
        'bank_bic',
        'member_type',
        'status',
        'joined_at',
        'left_at',
        'whatsapp_opt_in',
        'sms_opt_in',
        'email_opt_in',
        'notes',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'joined_at' => 'date',
        'left_at' => 'date',
        'gender' => Gender::class,
        'member_type' => MemberType::class,
        'payment_method_id' => PaymentMethod::class,
        'status' => MemberStatus::class,
        'sepa_mandate_signed_at' => 'date',
        'sepa_mandate_status' => SepaMandateStatus::class,
        'sepa_sequence_type' => SepaSequenceType::class,
        'whatsapp_opt_in' => 'boolean',
        'sms_opt_in' => 'boolean',
        'email_opt_in' => 'boolean',
    ];

    public function setFirstNameAttribute(?string $value): void
    {
        $this->attributes['first_name'] = $value === null ? null : mb_strtoupper($value, 'UTF-8');
    }

    public function setLastNameAttribute(?string $value): void
    {
        $this->attributes['last_name'] = $value === null ? null : mb_strtoupper($value, 'UTF-8');
    }

    public function isNoSocio(): bool
    {
        if ($this->member_type instanceof MemberType) {
            return $this->member_type === MemberType::NoSocio;
        }

        return (string) $this->member_type === MemberType::NoSocio->value;
    }

    public function isSocio(): bool
    {
        return ! $this->isNoSocio();
    }

    public function hasCurrentPaidQuota(?CarbonInterface $at = null): bool
    {
        $at ??= AssociationClock::now();

        return $this->quotas()
            ->where('status', QuotaStatus::Pagada)
            ->whereDate('period_start', '<=', $at->toDateString())
            ->whereDate('period_end', '>=', $at->toDateString())
            ->exists();
    }

    // Relationships
    public function quotas()
    {
        return $this->hasMany(Quota::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    public function registrations()
    {
        return $this->hasMany(Registration::class);
    }

    public function sponsoredRegistrations()
    {
        return $this->hasMany(Registration::class, 'sponsor_member_id');
    }

    // Accessors
    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function getFullNameReversedAttribute(): string
    {
        return trim("{$this->last_name}, {$this->first_name}");
    }

    public function getMemberNumberFormattedAttribute(): string
    {
        return (string) ($this->member_number ?? '');
    }

    public function applyOverdueBaja(string $today): bool
    {
        return DB::transaction(function () use ($today): bool {
            $current = static::query()
                ->lockForUpdate()
                ->find($this->getKey());

            if (
                ! $current
                || ! $current->isSocio()
                || $current->status !== MemberStatus::Pendiente
            ) {
                return false;
            }

            $overdueQuota = $current->quotas()
                ->whereNotIn('status', [
                    QuotaStatus::Pagada->value,
                    QuotaStatus::Cancelada->value,
                ])
                ->whereDate('due_date', '<', $today)
                ->lockForUpdate()
                ->first(['id']);

            if (! $overdueQuota) {
                return false;
            }

            return $current->update([
                'status' => MemberStatus::Baja,
            ]);
        });
    }

    public function hasProtectedHistory(): bool
    {
        return Quota::query()
            ->where('member_id', $this->getKey())
            ->exists()
            || Registration::query()
                ->where('member_id', $this->getKey())
                ->exists()
            || Registration::query()
                ->where('sponsor_member_id', $this->getKey())
                ->exists();
    }
}
