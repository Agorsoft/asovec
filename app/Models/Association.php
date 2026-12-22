<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentPeriod;
use Database\Factories\AssociationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use App\Services\AssociationClock;

#[Fillable([
    'name',
    'tax_id',
    'registration_entity',
    'registration_number',
    'email',
    'phone',
    'address',
    'postal_code',
    'city',
    'province',
    'country',
    'timezone',
    'website',
    'logo_path',
    'payment_methods',
    'observations',
    'payment_period',
    'receipt_number_mask',
    'last_member_number',
    'last_receipt_number',
    'iban',
    'bic',
    'creditor_identifier',
    'bank_name',
    'bank_branch',
    'bank_address',
    'bank_postal_code',
    'bank_city',
    'bank_province',
    'bank_country',
    'installed_at',
    'role_permissions',
    'use_email',
    'mail_mailer',
    'mail_host',
    'mail_port',
    'mail_encryption',
    'mail_username',
    'mail_password',
    'mail_from_address',
    'mail_from_name',
])]
class Association extends Model
{
    /** @use HasFactory<AssociationFactory> */
    use HasFactory;

    protected $hidden = [
        'mail_password',
    ];

    public const RECEIPT_NUMBER_MASK_PATTERN =
    '/\A\{(YYYY|Y:([1-4]))\}-\{(NNNN|N:([1-9]|1[0-9]))\}\z/';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'receipt_number_mask' => '{Y:2}-{N:4}',
        'last_member_number' => 0,
        'last_receipt_number' => 0,
    ];

    /**
     * Obtiene el siguiente número de socio correlativo e incrementa el contador.
     */

    public static function nextMemberNumber(): int
    {
        return DB::transaction(function (): int {
            $association = static::query()
                ->lockForUpdate()
                ->first();

            if (! $association) {
                $association = static::create([
                    'name' => 'Asociación',
                    'last_member_number' => 0,
                    'last_receipt_number' => 0,
                    'receipt_number_mask' => '{Y:2}-{N:4}',
                ]);
            }

            $maximum = max(
                static::parseMemberNumber(
                    (string) $association->getRawOriginal('last_member_number')
                ),
                static::maxPersistedMemberNumber()
            );

            if ($maximum >= PHP_INT_MAX) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'member_number' => 'Se ha alcanzado el límite de numeración de socios.',
                ]);
            }

            $candidate = $maximum + 1;

            $association->update([
                'last_member_number' => $candidate,
            ]);

            return $candidate;
        });
    }

    public static function syncLastMemberNumber(
        ?string $memberNumber = null
    ): void {
        DB::transaction(function () use ($memberNumber): void {
            $association = static::query()
                ->lockForUpdate()
                ->first();

            $maximum = max(
                static::maxPersistedMemberNumber(),
                static::parseMemberNumber($memberNumber ?? '')
            );

            if (! $association) {
                if ($maximum > 0) {
                    static::create([
                        'name' => 'Asociación',
                        'last_member_number' => $maximum,
                        'last_receipt_number' => 0,
                        'receipt_number_mask' => '{Y:2}-{N:4}',
                    ]);
                }

                return;
            }

            $current = static::parseMemberNumber(
                (string) $association->getRawOriginal('last_member_number')
            );

            if ($maximum > $current) {
                $association->update([
                    'last_member_number' => $maximum,
                ]);
            }
        });
    }

    protected static function maxPersistedMemberNumber(): int
    {
        $maximum = 0;

        $members = DB::table('members')
            ->select('member_number')
            ->whereNotNull('member_number')
            ->cursor();

        foreach ($members as $member) {
            $maximum = max(
                $maximum,
                static::parseMemberNumber(
                    (string) $member->member_number
                )
            );
        }

        return $maximum;
    }

    protected static function parseMemberNumber(string $number): int
    {
        if (! preg_match('/\A[0-9]+\z/', $number)) {
            return 0;
        }

        $number = ltrim($number, '0');

        if ($number === '') {
            return 0;
        }

        $limit = (string) PHP_INT_MAX;

        if (
            strlen($number) > strlen($limit)
            || (
                strlen($number) === strlen($limit)
                && strcmp($number, $limit) > 0
            )
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'member_number' => 'Existe un número de socio o contador que supera el límite de numeración.',
            ]);
        }

        return (int) $number;
    }

    /**
     * Obtiene el siguiente número de recibo y actualiza el contador en asociación.
     */
    public static function nextReceiptNumber(): string
    {
        return DB::transaction(function (): string {
            $association = static::query()
                ->lockForUpdate()
                ->first();

            if (! $association) {
                $association = static::create([
                    'name' => 'Asociación',
                    'last_member_number' => 0,
                    'last_receipt_number' => 0,
                    'receipt_number_mask' => '{Y:2}-{N:4}',
                ]);
            }

            $next = max(
                (int) $association->last_receipt_number,
                static::maxPersistedReceiptSequence()
            );

            do {
                if ($next >= PHP_INT_MAX) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'receipt_number' => 'Se ha alcanzado el límite de numeración de recibos.',
                    ]);
                }

                $next++;

                $receiptNumber = static::formatReceiptNumber(
                    $next,
                    (string) $association->receipt_number_mask
                );

            } while (static::receiptNumberExists($receiptNumber));

            $association->update([
                'last_receipt_number' => $next,
            ]);

            return $receiptNumber;
        });
    }

    protected static function maxPersistedReceiptSequence(): int
    {
        $maximum = 0;

        foreach (['quotas', 'transactions'] as $table) {
            $receipts = DB::table($table)
                ->select('receipt_number')
                ->whereNotNull('receipt_number')
                ->distinct()
                ->cursor();

            foreach ($receipts as $receipt) {
                $number = trim((string) $receipt->receipt_number);

                if (! preg_match(
                    '/\A[0-9]{1,4}-([0-9]+)\z/',
                    $number,
                    $matches
                )) {
                    continue;
                }

                $sequence = ltrim($matches[1], '0');

                if ($sequence === '') {
                    continue;
                }

                $limit = (string) PHP_INT_MAX;

                if (
                    strlen($sequence) > strlen($limit)
                    || (
                        strlen($sequence) === strlen($limit)
                        && strcmp($sequence, $limit) > 0
                    )
                ) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'receipt_number' => 'Existe un recibo histórico que supera el límite de numeración.',
                    ]);
                }

                $maximum = max($maximum, (int) $sequence);
            }
        }

        return $maximum;
    }

    protected static function receiptNumberExists(string $number): bool
    {
        return DB::table('quotas')
            ->where('receipt_number', $number)
            ->exists()
            || DB::table('transactions')
                ->where('receipt_number', $number)
                ->exists();
    }

    /**
     * @return array<string, string>
     */
    public static function paymentMethodOptions(): array
    {
        $association = static::query()->first();

        if (! $association) {
            return collect(PaymentMethod::cases())
                ->mapWithKeys(fn (PaymentMethod $paymentMethod): array => [$paymentMethod->value => $paymentMethod->label()])
                ->all();
        }

        $options = collect($association->payment_methods ?? [])
            ->mapWithKeys(function (mixed $paymentMethod): array {
                if ($paymentMethod instanceof PaymentMethod) {
                    return [$paymentMethod->value => $paymentMethod->label()];
                }

                if (is_string($paymentMethod)) {
                    $enum = PaymentMethod::tryFrom($paymentMethod);

                    return [$paymentMethod => $enum?->label() ?? $paymentMethod];
                }

                return [];
            })
            ->all();

        if ($options !== []) {
            return $options;
        }

        return collect(PaymentMethod::cases())
            ->mapWithKeys(fn (PaymentMethod $paymentMethod): array => [$paymentMethod->value => $paymentMethod->label()])
            ->all();
    }

    public static function defaultPaymentMethod(): ?string
    {
        $options = static::paymentMethodOptions();

        return count($options) === 1 ? array_key_first($options) : null;
    }


    protected static function formatReceiptNumber(
        int $sequence,
        string $mask
    ): string {
        if (! preg_match(
            static::RECEIPT_NUMBER_MASK_PATTERN,
            $mask,
            $matches,
            PREG_UNMATCHED_AS_NULL
        )) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'receipt_number_mask' => 'La máscara de recibo no tiene un formato válido.',
            ]);
        }

        $yearDigits = (int) ($matches[2] ?? 4);

        $numberDigits = (int) ($matches[4] ?? 4);

        $year = substr(
            (string) AssociationClock::year(),
            -$yearDigits
        );

        $number = str_pad(
            (string) $sequence,
            $numberDigits,
            '0',
            STR_PAD_LEFT
        );

        return "{$year}-{$number}";
    }


    /**
     * @return array<string, string|object>
     */
    protected function casts(): array
    {
        return [
            'payment_methods' => AsEnumCollection::of(PaymentMethod::class),
            'payment_period' => PaymentPeriod::class,
            'last_member_number' => 'integer',
            'last_receipt_number' => 'integer',
            'installed_at' => 'datetime',
            'role_permissions' => 'array',
            'use_email' => 'boolean',
            'mail_port' => 'integer',
            'mail_password' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $association): void {
            $attributes = $association->getAttributes();

            \Illuminate\Support\Facades\Validator::make(
                $attributes,
                [
                    'timezone' => [
                        'sometimes',
                        'nullable',
                        'string',
                        'max:64',
                        'timezone',
                    ],
                ],
                [
                    'timezone.timezone' =>
                        'Selecciona una zona horaria válida.',
                ]
            )->validate();

            $numbering = array_intersect_key(
                $attributes,
                array_flip([
                    'receipt_number_mask',
                    'last_member_number',
                    'last_receipt_number',
                ])
            );

            \Illuminate\Support\Facades\Validator::make(
                $numbering,
                [
                    'receipt_number_mask' => [
                        'sometimes',
                        'required',
                        'string',
                        'regex:'.static::RECEIPT_NUMBER_MASK_PATTERN,
                    ],
                    'last_member_number' => [
                        'sometimes',
                        'required',
                        'integer',
                        'min:0',
                        'max:'.PHP_INT_MAX,
                    ],
                    'last_receipt_number' => [
                        'sometimes',
                        'required',
                        'integer',
                        'min:0',
                        'max:'.PHP_INT_MAX,
                    ],
                ],
                [
                    'receipt_number_mask.regex' =>
                        'La máscara de recibo no tiene un formato válido.',

                    'last_member_number.integer' =>
                        'El contador de socios debe ser un número entero.',

                    'last_receipt_number.integer' =>
                        'El contador de recibos debe ser un número entero.',
                ]
            )->validate();
        });
    }

}
