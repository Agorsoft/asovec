<?php

namespace App\Filament\Resources\Registrations\Schemas;

use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\Gender;
use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Filament\Resources\Registrations\Pages\CreateRegistration;
use App\Models\Association;
use App\Models\Event;
use App\Models\Member;
use App\Models\Registration;
use App\Services\AssociationClock;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Livewire\Component;

class RegistrationForm
{
    /**
     * @return array<string, string>
     */
    public static function registrationTypeOptions(?Event $event): array
    {
        $options = [
            RegistrationType::Socio->value => RegistrationType::Socio->getLabel(),
            RegistrationType::NoSocio->value => RegistrationType::NoSocio->getLabel(),
        ];

        if ($event && $event->event_type !== EventType::Venta && (int) $event->max_companions_per_member > 0) {
            $options[RegistrationType::Acompanante->value] = RegistrationType::Acompanante->getLabel();
        }

        return $options;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos del Evento')
                    ->schema([
                        Select::make('event_id')
                            ->label('Evento')
                            ->relationship(
                                name: 'event',
                                titleAttribute: 'name',
                                modifyQueryUsing: function (
                                    $query,
                                    ?Registration $record
                                ) {
                                    return $query
                                        ->where(function ($query) use ($record): void {
                                            $query->where(function ($query): void {
                                                $query
                                                    ->where('status', EventStatus::Abierto->value)
                                                    ->where(function ($query): void {
                                                        $query
                                                            ->whereNull('registration_deadline')
                                                            ->orWhereDate(
                                                                'registration_deadline',
                                                                '>=',
                                                                AssociationClock::today()
                                                            );
                                                    });
                                            });

                                            if ($record) {
                                                $query->orWhere('id', $record->event_id);
                                            }
                                        })
                                        ->orderBy('start_date', 'desc')
                                        ->orderBy('name');
                                },
                            )
                            ->searchable()
                            ->preload()
                            ->required()
                            ->live()
                            ->disabled(fn (?Registration $record, Component $livewire): bool => $record !== null
                                || ($livewire instanceof CreateRegistration && $livewire->sourceEventId !== null))
                            ->dehydrated(fn (?Registration $record): bool => $record === null)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                if (DirectSaleForm::isSale($get) && self::currentType($get) === RegistrationType::Acompanante) {
                                    $set('registration_type', null);
                                }
                                if (self::currentEvent($get)?->event_type !== EventType::Evento) {
                                    if ($get('is_invitation')) {
                                        $set('payment_method', Association::defaultPaymentMethod());
                                    }
                                    $set('is_invitation', false);
                                    $set('invitation_reason', null);
                                }
                                DirectSaleForm::reset($get, $set);
                                self::syncEventContext($get, $set);
                                self::syncPricing($get, $set);
                                self::syncParticipantState($get, $set);
                            })
                            ->columnSpan(5),
                        TextInput::make('registration_number')
                            ->label('Nº inscripción')
                            ->readOnly()
                            ->dehydrated(false)
                            ->placeholder('Se asigna al guardar')
                            ->columnSpan(4),
                        TextEntry::make('sale_unit_prices')
                            ->label('Precios unitarios de la venta')
                            ->state(function (Get $get): string {
                                $event = self::currentEvent($get);

                                return $event ? sprintf(
                                    'Base: %s € || Bonif. socio: %s € || Bonif. acompañante: %s € || Recargo acompañante: %s € || Recargo no socio: %s €',
                                    number_format((float) $event->base_price, 2, ',', '.'),
                                    number_format((float) $event->member_discount, 2, ',', '.'),
                                    number_format((float) $event->companion_discount, 2, ',', '.'),
                                    number_format((float) $event->companion_surcharge, 2, ',', '.'),
                                    number_format((float) $event->non_member_surcharge, 2, ',', '.'),
                                ) : '';
                            })
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create' && DirectSaleForm::isSale($get))
                            ->columnSpanFull(),
                        TextInput::make('registration_sequence')
                            ->label('Secuencia')
                            ->readOnly()
                            ->dehydrated(false)
                            ->placeholder('Se asigna al guardar')
                            ->numeric()
                            ->visible(false)
                            ->columnSpan(1),
                        TextInput::make('amount')
                            ->dehydrated(false)
                            ->label('Importe base')
                            ->readOnly()
                            ->required()
                            ->numeric()
                            ->prefix('EUR')
                            ->columnSpan(2),
                        TextInput::make('surcharge_amount')
                            ->dehydrated(false)
                            ->label('Recargo')
                            ->readOnly()
                            ->required()
                            ->numeric()
                            ->default(0)
                            ->prefix('EUR')
                            ->columnSpan(2),
                        TextInput::make('discount_amount')
                            ->label('Bonificación')
                            ->readOnly()
                            ->dehydrated(false)
                            ->numeric()
                            ->default(0)
                            ->prefix('EUR')
                            ->columnSpan(2),
                        TextInput::make('total_amount')
                            ->label('Importe total')
                            ->afterStateHydrated(function (mixed $state, Get $get, Set $set, ?Registration $record): void {
                                if ($record) {
                                    $set('total_amount', $record->total_amount);

                                    return;
                                }
                                self::syncTotalAmount($get, $set);
                            })
                            ->readOnly()
                            ->dehydrated(false)
                            ->prefix('EUR')
                            ->columnSpan(3),
                        Checkbox::make('is_invitation')
                            ->label('Inscripción gratuita (invitación)')
                            ->helperText('No genera cobro ni movimiento contable. Conserva la tarifa original.')
                            ->default(false)
                            ->live()
                            ->visible(fn (Get $get, ?Registration $record): bool => $record?->is_invitation || ($record === null && self::currentEvent($get)?->event_type === EventType::Evento))
                            ->disabled(fn (?Registration $record): bool => $record !== null)
                            ->dehydrated(fn (?Registration $record): bool => $record === null)
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                if ($state) {
                                    $set('payment_method', null);
                                    $set('paid_at', null);
                                } else {
                                    $set('invitation_reason', null);
                                    $set('payment_method', Association::defaultPaymentMethod());
                                }
                                self::syncTotalAmount($get, $set);
                            })
                            ->columnSpanFull(),
                        TextEntry::make('invitation_amount')
                            ->label('Importe bonificado por invitación')
                            ->state(fn (Get $get, ?Registration $record): string => $record ? $record->invitation_amount : number_format((float) $get('amount') + (float) $get('surcharge_amount') - (float) $get('discount_amount'), 2, '.', ''))
                            ->money('EUR')
                            ->visible(fn (Get $get): bool => (bool) $get('is_invitation'))
                            ->columnSpan(3),
                        Textarea::make('invitation_reason')
                            ->label('Motivo de la invitación (opcional)')
                            ->maxLength(500)
                            ->rows(2)
                            ->visible(fn (Get $get): bool => (bool) $get('is_invitation'))
                            ->disabled(fn (?Registration $record): bool => $record !== null)
                            ->dehydrated(fn (?Registration $record): bool => $record === null)
                            ->columnSpan(6),
                    ])
                    ->columnSpan(1)
                    ->columns(9),
                Section::make('Datos de Inscripción')
                    ->schema([
                        Select::make('registration_type')
                            ->label(fn (Get $get): string => DirectSaleForm::isSale($get) ? 'Tipo de comprador' : 'Tipo de inscripción')
                            ->options(function (Get $get, ?Registration $record): array {
                                $options = self::registrationTypeOptions(
                                    self::currentEvent($get)
                                );

                                if ($record?->registration_type) {
                                    $options[$record->registration_type->value] =
                                        $record->registration_type->getLabel();
                                }

                                return $options;
                            })
                            ->disabled(fn (?Registration $record): bool => $record !== null)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                DirectSaleForm::reset($get, $set);
                                self::syncPricing($get, $set);
                                self::syncParticipantState($get, $set);
                            })
                            ->columnSpan(1),
                        Select::make('member_id')
                            ->label(fn (Get $get): string => self::participantLabel($get))
                            ->options(function (Get $get, ?Registration $record): array {
                                if (! $record) {
                                    return self::memberOptions($get);
                                }

                                $member = $record->registration_type === RegistrationType::Acompanante
                                    && ! $record->isVentaEspecial()
                                        ? $record->sponsorMember
                                        : $record->member;

                                if (! $member) {
                                    return [];
                                }

                                $showNumber = in_array($record->registration_type, [
                                    RegistrationType::Socio,
                                    RegistrationType::Acompanante,
                                ], true);

                                $label = $showNumber && filled($member->member_number_formatted)
                                    ? $member->member_number_formatted.' · '.$member->full_name
                                    : $member->full_name;

                                return [$member->id => $label];
                            })
                            ->searchable()
                            ->preload()
                            ->live()
                            ->disabled(fn (?Registration $record): bool => $record !== null)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                if (DirectSaleForm::isSale($get)) {
                                    DirectSaleForm::reset($get, $set);
                                    DirectSaleForm::syncPricing($get, $set);
                                } else {
                                    self::notifyPendingMemberForNoSocio($get);
                                }
                            })
                            ->required()
                            ->createOptionAction(fn (Action $action, Get $get): Action => $action->hidden(
                                fn (): bool => ! self::canCreateMemberOption(self::currentType($get)),
                            ))
                            ->createOptionForm(fn (Get $get): ?array => self::currentType($get) === RegistrationType::NoSocio
                                ? self::nonMemberCreateForm()
                                : null)
                            ->createOptionUsing(fn (array $data): int => self::createNonMember($data))
                            ->columnSpan(2),
                        Select::make('sponsor_member_id')
                            ->label('Acompañante')
                            ->disabled(fn (?Registration $record): bool => $record !== null)
                            ->options(function (Get $get, ?Registration $record): array {
                                if ($record) {
                                    return $record->member
                                        ? [$record->member_id => $record->member->full_name]
                                        : [];
                                }

                                return self::sponsorOptions($get);
                            })
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function (Get $get): void {
                                self::notifyPendingCompanionForAcompanante($get);
                            })
                            ->createOptionAction(fn (Action $action, Get $get): Action => $action->hidden(
                                fn (): bool => ! self::canCreateSponsorOption(self::currentType($get)),
                            ))
                            ->createOptionForm(fn (Get $get): ?array => self::currentType($get) === RegistrationType::Acompanante
                                ? self::nonMemberCreateForm()
                                : null)
                            ->createOptionUsing(fn (array $data): int => self::createNonMember($data))
                            ->visible(fn (Get $get): bool => ! DirectSaleForm::isSale($get) && self::currentType($get) === RegistrationType::Acompanante)
                            ->columnSpanFull(),
                        Select::make('status')
                            ->label('Estado')
                            ->options(fn (?Registration $record): array => match (
                                $record?->status
                            ) {
                                RegistrationStatus::Cancelada => [
                                    RegistrationStatus::Cancelada->value => 'Cancelada',
                                ],
                                RegistrationStatus::Confirmada => [
                                    RegistrationStatus::Confirmada->value => 'Confirmada',
                                    RegistrationStatus::Cancelada->value => 'Cancelada',
                                ],
                                default => [
                                    RegistrationStatus::Pendiente->value => 'Pendiente',
                                    RegistrationStatus::Confirmada->value => 'Confirmada',
                                ],
                            })
                            ->default(RegistrationStatus::Pendiente)
                            ->required()
                            ->columnSpan(1),
                        Select::make('payment_method')
                            ->label('Método de pago')
                            ->visible(fn (Get $get): bool => ! $get('is_invitation'))
                            ->disabled(fn (?Registration $record): bool => self::isClosed($record))
                            ->options(fn (): array => Association::paymentMethodOptions())
                            ->default(fn (): ?string => Association::defaultPaymentMethod())
                            ->required(fn (Get $get): bool => ! $get('is_invitation'))
                            ->columnSpan(1),
                        DatePicker::make('paid_at')
                            ->label('Fecha de pago')
                            ->visible(fn (Get $get): bool => ! $get('is_invitation'))
                            ->disabled(fn (?Registration $record): bool => self::isClosed($record))
                            ->displayFormat('d/m/Y')
                            ->columnSpan(1),
                    ])
                    ->columnSpan(1)
                    ->columns(3),
                DirectSaleForm::section(),
                Textarea::make('notes')
                    ->label('Notas')
                    ->rows(3)
                    ->columnSpanFull(),
                Hidden::make('ui_mode_acompanante')
                    ->dehydrated(false)
                    ->default(false),
            ])->columns(2);
    }

    protected static function syncPricing(Get $get, Set $set): void
    {
        if (DirectSaleForm::isSale($get)) {
            DirectSaleForm::syncPricing($get, $set);

            return;
        }

        $eventId = $get('event_id');
        $registrationTypeValue = $get('registration_type');

        if (! filled($eventId) || ! filled($registrationTypeValue)) {
            return;
        }

        $event = Event::query()->find((int) $eventId);
        $registrationType = $registrationTypeValue instanceof RegistrationType
            ? $registrationTypeValue
            : RegistrationType::tryFrom((string) $registrationTypeValue);

        if (! $event || ! $registrationType) {
            return;
        }

        $pricing = $event->priceFor($registrationType);

        $set('amount', $pricing['amount']);
        $set('surcharge_amount', $pricing['surcharge_amount']);
        $set('discount_amount', $pricing['discount_amount']);
        self::syncTotalAmount($get, $set);
    }

    protected static function syncEventContext(Get $get, Set $set): void
    {
        $event = self::currentEvent($get);

        if (! $event) {
            $set('registration_sequence', null);
            $set('registration_number', null);
            $set('amount', null);
            $set('surcharge_amount', 0);
            $set('discount_amount', 0);
            self::syncTotalAmount($get, $set);

            return;
        }

        $nextSequence = (int) $event->last_registration_sequence + 1;
        $set('registration_sequence', $nextSequence);
        $set('registration_number', sprintf('%s-%04d', $event->event_code, $nextSequence));

        if (! filled($get('registration_type'))) {
            $set('amount', (float) $event->base_price);
            $set('surcharge_amount', 0);
            $set('discount_amount', 0);
            self::syncTotalAmount($get, $set);
        }
    }

    protected static function syncTotalAmount(Get $get, Set $set): void
    {
        if (! filled($get('event_id')) && ! filled($get('amount')) && ! filled($get('surcharge_amount'))) {
            $set('total_amount', null);

            return;
        }

        $set(
            'total_amount',
            $get('is_invitation') ? '0.00' : number_format((float) $get('amount') + (float) $get('surcharge_amount') - (float) $get('discount_amount'), 2, '.', ''),
        );
    }

    protected static function syncParticipantState(Get $get, Set $set): void
    {
        $type = self::currentType($get);

        if (! $type) {
            $set('member_id', null);
            $set('sponsor_member_id', null);
            $set('ui_mode_acompanante', false);

            return;
        }

        $set('ui_mode_acompanante', $type === RegistrationType::Acompanante);

        $memberOptions = self::memberOptions($get);
        $sponsorOptions = self::sponsorOptions($get);

        if (! array_key_exists((string) $get('member_id'), $memberOptions)) {
            $set('member_id', DirectSaleForm::isSale($get) ? null : array_key_first($memberOptions));
        }

        if ($type === RegistrationType::Acompanante) {
            if (! array_key_exists((string) $get('sponsor_member_id'), $sponsorOptions)) {
                $set('sponsor_member_id', array_key_first($sponsorOptions));
            }

            return;
        }

        $set('sponsor_member_id', null);
    }

    protected static function currentEvent(Get $get): ?Event
    {
        $eventId = $get('event_id');

        if (! filled($eventId)) {
            return null;
        }

        return Event::query()->find((int) $eventId);
    }

    protected static function currentType(Get $get): ?RegistrationType
    {
        $value = $get('registration_type');

        if ($value instanceof RegistrationType) {
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        return RegistrationType::tryFrom($value);
    }

    public static function canCreateMemberOption(?RegistrationType $type): bool
    {
        return $type === RegistrationType::NoSocio;
    }

    public static function canCreateSponsorOption(?RegistrationType $type): bool
    {
        return $type === RegistrationType::Acompanante;
    }

    protected static function participantLabel(Get $get): string
    {
        if (DirectSaleForm::isSale($get)) {
            return 'Comprador';
        }

        return self::currentType($get) === RegistrationType::Acompanante
            ? 'Socio patrocinador'
            : 'Participante';
    }

    /**
     * @return array<string, string>
     */
    protected static function memberOptions(Get $get): array
    {
        $type = self::currentType($get);

        if (! $type) {
            return [];
        }

        $query = Member::query()->orderBy('last_name')->orderBy('first_name');

        if ($type === RegistrationType::Socio) {
            $query
                ->where('member_type', MemberType::Socio->value)
                ->whereIn('status', [MemberStatus::Activo->value, MemberStatus::Pendiente->value]);
        } elseif ($type === RegistrationType::NoSocio) {
            $query->where(function ($subQuery): void {
                $subQuery
                    ->where('member_type', MemberType::NoSocio->value)
                    ->orWhere(function ($innerQuery): void {
                        $innerQuery
                            ->where('member_type', MemberType::Socio->value)
                            ->whereIn('status', [MemberStatus::Pendiente->value, MemberStatus::Baja->value]);
                    });
            });
        } elseif ($type === RegistrationType::Acompanante) {
            $query
                ->where('member_type', MemberType::Socio->value)
                ->where('status', MemberStatus::Activo->value);
        }

        return $query
            ->get()
            ->mapWithKeys(fn (Member $member): array => [
                (string) $member->id => $type === RegistrationType::Socio
                    ? trim("{$member->member_number_formatted} · {$member->full_name}")
                    : $member->full_name,
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected static function sponsorOptions(Get $get): array
    {
        if (self::currentType($get) !== RegistrationType::Acompanante) {
            return [];
        }

        return Member::query()
            ->where(function ($query): void {
                $query
                    ->where('member_type', MemberType::NoSocio->value)
                    ->orWhere(function ($innerQuery): void {
                        $innerQuery
                            ->where('member_type', MemberType::Socio->value)
                            ->where('status', '!=', MemberStatus::Activo->value);
                    });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(fn (Member $member): array => [
                (string) $member->id => $member->full_name,
            ])
            ->all();
    }

    protected static function notifyPendingMemberForNoSocio(Get $get): void
    {
        if (self::currentType($get) !== RegistrationType::NoSocio) {
            return;
        }

        $memberId = $get('member_id');

        if (! filled($memberId)) {
            return;
        }

        $member = Member::query()->find((int) $memberId);

        if (! $member) {
            return;
        }

        if ($member->member_type !== MemberType::Socio || $member->status !== MemberStatus::Pendiente) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('Participante no válido para No Socio')
            ->body('El participante consta como socio pendiente. Deberá darse de baja o continuar con el pago de la cuota.')
            ->send();
    }

    protected static function notifyPendingCompanionForAcompanante(Get $get): void
    {
        if (self::currentType($get) !== RegistrationType::Acompanante) {
            return;
        }

        $companionId = $get('sponsor_member_id');

        if (! filled($companionId)) {
            return;
        }

        $member = Member::query()->find((int) $companionId);

        if (! $member) {
            return;
        }

        if ($member->member_type !== MemberType::Socio || $member->status !== MemberStatus::Pendiente) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('Acompañante en estado pendiente')
            ->body('El acompañante consta como socio pendiente de pago de cuota y pagará como acompañante.')
            ->send();
    }

    /**
     * @return array<int, mixed>
     */
    protected static function nonMemberCreateForm(): array
    {
        return [
            Section::make('Datos del no socio')
                ->schema([
                    TextInput::make('first_name')
                        ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                        ->label('Nombre')
                        ->required()
                        ->maxLength(255)
                        ->columnSpan(2),
                    TextInput::make('last_name')
                        ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                        ->label('Apellidos')
                        ->required()
                        ->maxLength(255)
                        ->columnSpan(4),
                    TextInput::make('dni')
                        ->label('DNI')
                        ->maxLength(30)
                        ->columnSpan(3),
                    Select::make('gender')
                        ->label('Género')
                        ->options(Gender::class)
                        ->default(Gender::NoDefinido)
                        ->required()
                        ->columnSpan(3),
                ])
                ->columns(6),
            Section::make('Datos de contacto')
                ->schema([
                    TextInput::make('address')
                        ->label('Dirección')
                        ->maxLength(255)
                        ->columnSpan(4),
                    TextInput::make('postal_code')
                        ->label('C.P.')
                        ->maxLength(20)
                        ->columnSpan(1),
                    TextInput::make('city')
                        ->label('Ciudad')
                        ->maxLength(255)
                        ->columnSpan(2),
                    TextInput::make('province')
                        ->label('Provincia')
                        ->maxLength(255)
                        ->columnSpan(2),
                    TextInput::make('phone')
                        ->label('Teléfono')
                        ->maxLength(30)
                        ->live(onBlur: true)
                        ->columnSpan(2),
                    TextInput::make('email')
                        ->label('Email')
                        ->email()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->columnSpan(3),
                ])
                ->columns(9),
            Section::make('Comunicaciones')
                ->schema([
                    Checkbox::make('whatsapp_opt_in')
                        ->label('WhatsApp')
                        ->disabled(fn (Get $get): bool => ! filled($get('phone')))
                        ->helperText(fn (Get $get): ?string => filled($get('phone')) ? null : 'Requiere teléfono')
                        ->columnSpan(1),
                    Checkbox::make('sms_opt_in')
                        ->label('Mensaje SMS')
                        ->disabled(fn (Get $get): bool => ! filled($get('phone')))
                        ->helperText(fn (Get $get): ?string => filled($get('phone')) ? null : 'Requiere teléfono')
                        ->columnSpan(1),
                    Checkbox::make('email_opt_in')
                        ->label('Correo electrónico')
                        ->disabled(fn (Get $get): bool => ! filled($get('email')))
                        ->helperText(fn (Get $get): ?string => filled($get('email')) ? null : 'Requiere correo electrónico')
                        ->columnSpan(1),
                ])->columns(3)->columnSpanFull(),
            Hidden::make('member_type')
                ->default(MemberType::NoSocio->value),
        ];
    }

    protected static function createNonMember(array $data): int
    {
        $member = Member::query()->create([
            'first_name' => (string) ($data['first_name'] ?? ''),
            'last_name' => (string) ($data['last_name'] ?? ''),
            'dni' => filled($data['dni'] ?? null) ? (string) $data['dni'] : null,
            'member_number' => null,
            'email' => filled($data['email'] ?? null) ? (string) $data['email'] : null,
            'phone' => filled($data['phone'] ?? null) ? (string) $data['phone'] : null,
            'address' => filled($data['address'] ?? null) ? (string) $data['address'] : null,
            'city' => filled($data['city'] ?? null) ? (string) $data['city'] : null,
            'province' => filled($data['province'] ?? null) ? (string) $data['province'] : null,
            'postal_code' => filled($data['postal_code'] ?? null) ? (string) $data['postal_code'] : null,
            'gender' => $data['gender'] ?? Gender::NoDefinido->value,
            'whatsapp_opt_in' => $data['whatsapp_opt_in'] ?? false,
            'sms_opt_in' => $data['sms_opt_in'] ?? false,
            'email_opt_in' => $data['email_opt_in'] ?? false,
            'member_type' => MemberType::NoSocio->value,
            'status' => MemberStatus::Pendiente->value,
        ]);

        if ($member->whatsapp_opt_in || $member->sms_opt_in || $member->email_opt_in) {
            Notification::make()
                ->info()
                ->title('¿Imprimir hoja de consentimiento?')
                ->body('El interesado tiene preferencias de comunicación marcadas. ¿Deseas imprimir la hoja de consentimiento para que la firme?')
                ->persistent()
                ->actions([
                    Action::make('print')
                        ->label('Imprimir')
                        ->button()
                        ->url(route('members.consent.print', $member->id), shouldOpenInNewTab: true),
                    Action::make('skip')
                        ->label('Omitir')
                        ->close(),
                ])
                ->send();
        }

        return $member->id;
    }

    /**
     * @return array<string, string>
     */
    public static function paymentMethodOptions(): array
    {
        return Association::paymentMethodOptions();
    }

    public static function defaultPaymentMethod(): ?string
    {
        return Association::defaultPaymentMethod();
    }

    protected static function isClosed(?Registration $record): bool
    {
        return $record !== null
            && in_array($record->status, [
                RegistrationStatus::Confirmada,
                RegistrationStatus::Cancelada,
            ], true);
    }
}
