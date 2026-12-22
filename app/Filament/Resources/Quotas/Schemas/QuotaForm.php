<?php

namespace App\Filament\Resources\Quotas\Schemas;

use App\Enums\MemberStatus;
use App\Enums\QuotaStatus;
use App\Models\Member;
use App\Models\QuotaType;
use App\Services\QuotaPeriodService;
use App\Services\QuotaTypeResolver;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use App\Models\Quota;
use App\Models\Association;

class QuotaForm
{
    protected static function isClosed(?Quota $record): bool
    {
        return $record !== null && in_array($record->status, [
            QuotaStatus::Pagada,
            QuotaStatus::Cancelada,
        ], true);
    }

    public static function statusOptions(?string $operation = null): array
    {
        $statuses = $operation === 'edit'
            ? QuotaStatus::cases()
            : [QuotaStatus::Pendiente, QuotaStatus::Pagada];

        return collect($statuses)
            ->mapWithKeys(fn (QuotaStatus $status): array => [$status->value => $status->label()])
            ->all();
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Información del Socio')
                    ->schema([
                        Select::make('member_id')
                            ->relationship('member', 'member_number')
                            ->getOptionLabelFromRecordUsing(fn ($record): string => $record->member_number_formatted.' · '.$record->full_name)
                            ->label('Socio')
                            ->helperText(function (Get $get): ?string {
                                $id = $get('member_id');
                                $member = is_scalar($id) && filled($id) ? Member::query()->find($id) : null;

                                return $member?->isSocio() && $member->status === MemberStatus::Baja
                                    ? 'Socio de baja: un nuevo pago de una cuota vigente lo reactivará, conservando su número e historial.'
                                    : null;
                            })
                            ->searchable(['member_number', 'first_name', 'last_name'])
                            ->preload()
                            ->live()
                            ->afterStateHydrated(function (
                                mixed $state,
                                Get $get,
                                Set $set,
                                ?Quota $record
                            ): void {
                                if (self::isClosed($record)) {
                                    $set('payment_method', $record->payment_method);
                                    $set(
                                        'member_payment_method_badge',
                                        $record->payment_method ?: 'Sin método registrado'
                                    );
                                    return;
                                }
                                self::syncQuotaContext(
                                    filled($state) ? (int) $state : null,
                                    self::currentQuotaTypeId($get),
                                    $set,
                                    $get,
                                );
                            })
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                $set('payment_method', null);
                                self::syncQuotaContext(
                                    filled($state) ? (int) $state : null,
                                    self::currentQuotaTypeId($get),
                                    $set,
                                    $get,
                                    true,
                                );
                            })
                            ->disabled(fn (?Quota $record): bool => $record !== null)
                            ->dehydrated()
                            ->required()
                            ->columnSpanFull(),
                        Select::make('quota_type_id')
                            ->label('Tipo de cuota')
                            ->options(fn (Get $get): array => QuotaTypeResolver::options(self::currentQuotaTypeId($get)))
                            ->default(fn (): ?int => QuotaTypeResolver::defaultQuotaTypeId())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->disabled(fn (Get $get, ?Quota $record): bool =>
                                self::isClosed($record) || ! filled($get('member_id'))
                            )
                            ->visible(fn (Get $get): bool => filled($get('member_id')))
                            ->helperText(fn (Get $get): ?string => filled($get('member_id')) && ! QuotaTypeResolver::hasAvailableTypes(self::currentQuotaTypeId($get))
                                ? 'No hay tipos de cuota vigentes para el periodo por defecto.'
                                : null)
                            ->live()
                            ->afterStateHydrated(function (
                                mixed $state,
                                Get $get,
                                Set $set,
                                ?Quota $record
                            ): void {
                                if (self::isClosed($record)) {
                                    return;
                                }
                                if (! filled($get('member_id'))) {
                                    return;
                                }
                                self::syncQuotaContext(
                                    (int) $get('member_id'),
                                    filled($state) ? (int) $state : null,
                                    $set,
                                    $get,
                                );
                            })
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                if (! filled($get('member_id'))) {
                                    return;
                                }

                                self::syncQuotaContext(
                                    (int) $get('member_id'),
                                    filled($state) ? (int) $state : null,
                                    $set,
                                    $get,
                                    true,
                                );
                            })
                            ->columnSpanFull(),

                        TextInput::make('member_payment_method_badge')
                            ->label('Método habitual del socio')
                            ->default('Selecciona un socio')
                            ->readOnly()
                            ->dehydrated(false)
                            ->visible(fn (?Quota $record): bool =>
                                ! self::isClosed($record)
                            )
                            ->columnSpan(1),

                        Select::make('payment_method')
                            ->label('Método de pago de la cuota')
                            ->options(fn (): array =>
                                Association::paymentMethodOptions()
                            )
                            ->native(false)
                            ->disabled(fn (Get $get, ?Quota $record): bool =>
                                self::isClosed($record)
                                || ! filled($get('member_id'))
                            )
                            ->visible(fn (?Quota $record): bool =>
                                ! self::isClosed($record)
                            )
                            ->required(fn (Get $get): bool =>
                                $get('status') === QuotaStatus::Pagada->value
                            )
                            ->helperText(
                                'No modifica el método habitual del socio.'
                            )
                            ->columnSpan(1),

                        TextInput::make('registered_payment_method')
                            ->label('Método de pago registrado')
                            ->afterStateHydrated(
                                fn (TextInput $component, ?Quota $record) =>
                                    $component->state($record?->payment_method)
                            )
                            ->readOnly()
                            ->dehydrated(false)
                            ->visible(fn (?Quota $record): bool =>
                                self::isClosed($record)
                            )
                            ->columnSpanFull(),

                        DatePicker::make('due_date')
                            ->label('Fecha de Vencimiento')
                            ->displayFormat('d/m/Y')
                            ->required(fn (Get $get): bool => $get('status') !== QuotaStatus::Pagada->value)
                            ->visible(fn (Get $get): bool => $get('status') !== QuotaStatus::Pagada->value)
                            ->readOnly(),
                        TextInput::make('receipt_number')
                            ->label('Nº recibo')
                            ->readOnly()
                            ->unique(ignoreRecord: true),
                    ])
                    ->columns(2),
                Section::make('Información de la Cuota')
                    ->schema([
                        DatePicker::make('period_start')
                            ->label('Periodo desde')
                            ->displayFormat('d/m/Y')
                            ->required()
                            ->readOnly(),
                        DatePicker::make('period_end')
                            ->label('Periodo hasta')
                            ->displayFormat('d/m/Y')
                            ->required()
                            ->readOnly(),
                        TextInput::make('amount')
                            ->label('Importe')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated(false)
                            ->prefix('EUR')
                            ->helperText('Importe establecido por el tipo de cuota.'),
                        Select::make('status')
                            ->options(fn (string $operation): array => self::statusOptions($operation))
                            ->label('Estado')
                            ->default(QuotaStatus::Pendiente->value)
                            ->live()
                            ->disabled(fn (?Quota $record): bool => self::isClosed($record))
                            ->required(),
                        DatePicker::make('paid_at')
                            ->label('Fecha de pago')
                            ->displayFormat('d/m/Y')
                            ->readOnly(),
                    ])
                    ->columns(2),
                Textarea::make('notes')
                    ->label('Notas')
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    protected static function currentQuotaTypeId(Get $get): ?int
    {
        $quotaTypeId = $get('quota_type_id');

        return filled($quotaTypeId) ? (int) $quotaTypeId : null;
    }

    protected static function syncQuotaContext(
        ?int $memberId,
        ?int $quotaTypeId,
        Set $set,
        Get $get,
        bool $force = false,
    ): void {
        if (! $memberId) {
            $set('payment_method', null);
            $set('member_payment_method_badge', 'Selecciona un socio');
            $set('quota_type_id', null);

            if ($force) {
                self::resetComputedFields($set);
            }

            return;
        }

        $member = Member::query()->find($memberId);

        if (! $member) {
            $set('payment_method', null);
            $set('member_payment_method_badge', 'Selecciona un socio');

            if ($force) {
                self::resetComputedFields($set);
            }

            return;
        }

        $memberPaymentMethod = $member->payment_method_id ?? null;

        if ($memberPaymentMethod instanceof \BackedEnum) {
            $memberPaymentMethodValue = $memberPaymentMethod->value;
        } else {
            $memberPaymentMethodValue = filled($memberPaymentMethod) ? (string) $memberPaymentMethod : null;
        }

        if (! filled($get('payment_method'))) {
            $options = Association::paymentMethodOptions();

            $set(
                'payment_method',
                $memberPaymentMethodValue !== null
                    && array_key_exists(
                        $memberPaymentMethodValue,
                        $options
                    )
                    ? $memberPaymentMethodValue
                    : Association::defaultPaymentMethod()
            );
        }
        $set('member_payment_method_badge', filled($memberPaymentMethodValue) ? $memberPaymentMethodValue : 'Sin método configurado');

        $resolvedQuotaTypeId = QuotaTypeResolver::defaultQuotaTypeId($quotaTypeId);

        if ($resolvedQuotaTypeId !== $quotaTypeId) {
            $set('quota_type_id', $resolvedQuotaTypeId);
        }

        $quotaType = QuotaTypeResolver::resolve($resolvedQuotaTypeId);

        if (! $quotaType instanceof QuotaType) {
            if ($force) {
                self::resetComputedFields($set);
            }

            return;
        }

        if ($force || ! filled($get('amount'))) {
            $set('amount', QuotaPeriodService::defaultAmount($quotaType));
        }

        if ($force || ! filled($get('period_start')) || ! filled($get('period_end')) || ! filled($get('due_date'))) {
            $dates = QuotaPeriodService::forMember($member, $quotaType);

            $set('period_start', $dates['period_start']);
            $set('period_end', $dates['period_end']);
            $set('due_date', $dates['due_date']);
        }
    }

    protected static function resetComputedFields(Set $set): void
    {
        $set('amount', null);
        $set('period_start', null);
        $set('period_end', null);
        $set('due_date', null);
    }
}
