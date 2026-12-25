<?php

namespace App\Filament\Resources\Events\RelationManagers;

use App\Enums\EventType;
use App\Enums\RegistrationStatus;
use App\Enums\RegistrationType;
use App\Filament\Actions\WhatsAppRecordAction;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Member;
use App\Models\Registration;
use App\Models\User;
use App\Services\EventRegistrationCsv;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

class RegistrationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrations';

    protected static ?string $title = 'Inscripciones';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (User::current()?->hasPermission('registrations.view') ?? false)
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos de Inscripción')
                    ->schema([
                        TextEntry::make('registration_number')
                            ->label('Nº inscripción')
                            ->placeholder('—')
                            ->columnSpanFull(),
                        TextEntry::make('member.full_name')
                            ->label('Participante')
                            ->placeholder('—')
                            ->columnSpan(3),
                        TextEntry::make('registration_type')
                            ->label('Tipo de inscripción')
                            ->badge()
                            ->columnSpan(2),
                        TextEntry::make('status')
                            ->label('Estado')
                            ->placeholder('—')
                            ->badge()
                            ->color(fn (?RegistrationStatus $state): string => $state?->color() ?? 'gray')
                            ->columnSpan(1),
                        TextEntry::make('sponsorMember.full_name')
                            ->label('Patrocinador')
                            ->placeholder('—')
                            ->visible(fn (Registration $record): bool => $record->registration_type === RegistrationType::Acompanante)
                            ->columnSpanFull(),
                        TextEntry::make('payment_method')
                            ->label('Método de pago')
                            ->state(fn (Registration $record): ?string => $record->is_invitation ? 'Invitación (sin cobro)' : $record->payment_method)
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('paid_at')
                            ->label(fn (Registration $record): string => $record->is_invitation ? 'Fecha de confirmación' : 'Fecha de pago')
                            ->date('d/m/Y')
                            ->placeholder('—')
                            ->columnSpan(1),
                        TextEntry::make('amount')
                            ->label('Importe base')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('surcharge_amount')
                            ->label('Recargo')
                            ->money('EUR')
                            ->columnSpan(1),
                        TextEntry::make('discount_amount')
                            ->label('Bonificación')
                            ->money('EUR'),
                        TextEntry::make('invitation_amount')
                            ->label('Gratuidad por invitación')
                            ->money('EUR')
                            ->visible(fn (Registration $record): bool => $record->is_invitation),
                        TextEntry::make('total_amount')
                            ->label('Importe total')
                            ->state(fn (Registration $record): string => $record->total_amount)
                            ->money('EUR')
                            ->weight(FontWeight::Bold)
                            ->columnSpan(1),
                    ])
                    ->columnSpan(1)
                    ->columns(6),
                Section::make('Unidades de compra')
                    ->visible(fn (Registration $record): bool => $record->isVentaEspecial())
                    ->schema([
                        TextEntry::make('sale_member_units')->label('Socio')->state(fn (Registration $record): int => $record->saleQuantities()['member_quantity'] ?? 0),
                        TextEntry::make('sale_companion_units')->label('Acompañante')->state(fn (Registration $record): int => $record->saleQuantities()['companion_quantity'] ?? 0),
                        TextEntry::make('sale_non_member_units')->label('No socio')->state(fn (Registration $record): int => $record->saleQuantities()['non_member_quantity'] ?? 0),
                    ])->columns(3)->columnSpanFull(),
                Section::make('Invitación')
                    ->visible(fn (Registration $record): bool => $record->is_invitation)
                    ->schema([
                        TextEntry::make('invitation_reason')->label('Motivo')->placeholder('—'),
                        TextEntry::make('invitationAuthor.name')->label('Autorizada por')->placeholder('—'),
                    ])->columns(2)->columnSpanFull(),
                TextEntry::make('notes')
                    ->label('Notas')
                    ->placeholder('—')
                    ->columnSpanFull(),
            ])->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('registration_number')
            ->headerActions([
                Action::make('addRegistration')
                    ->label('Añadir inscripción')
                    ->icon('heroicon-o-plus')
                    ->visible(fn (): bool => RegistrationResource::canCreate()
                        && RegistrationResource::canViewAny()
                        && EventResource::canView($this->getOwnerRecord())
                        && $this->getOwnerRecord()->canAcceptRegistrations())
                    ->url(fn (): string => RegistrationResource::getUrl('create', ['from_event' => $this->getOwnerRecord()->getKey()])),
                Action::make('exportFilteredRegistrations')
                    ->label('Exportar listado filtrado')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->visible(fn (): bool => User::current()?->hasPermission('registrations.view') ?? false)
                    ->action(function () {
                        abort_unless(User::current()?->hasPermission('registrations.view'), 403);

                        return EventRegistrationCsv::download(
                            $this->getOwnerRecord(),
                            $this->getTableQueryForExport()->with(['member', 'sponsorMember'])->get(),
                        );
                    }),
            ])
            ->columns([
                TextColumn::make('registration_number')
                    ->label('Nº inscripción')
                    ->searchable(),
                TextColumn::make('member.full_name_reversed')
                    ->label('Participante')
                    ->placeholder('—')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query
                            ->orderBy(
                                Member::query()
                                    ->select('last_name')
                                    ->whereColumn('members.id', 'registrations.member_id'),
                                $direction
                            )
                            ->orderBy(
                                Member::query()
                                    ->select('first_name')
                                    ->whereColumn('members.id', 'registrations.member_id'),
                                $direction
                            );
                    })
                    ->searchable(['last_name', 'first_name']),
                TextColumn::make('registration_type')
                    ->label('Tipo')
                    ->badge(),
                TextColumn::make('member_quantity')
                    ->label('Ud. socio')
                    ->visible(fn (): bool => $this->getOwnerRecord()->event_type === EventType::Venta)
                    ->state(fn (Registration $record): int => $record->saleQuantities()['member_quantity'] ?? 0)
                    ->summarize(Summarizer::make()->using(fn (QueryBuilder $query): int => (int) $query
                        ->select([])->selectRaw('COALESCE(SUM(CASE WHEN member_quantity IS NULL THEN CASE WHEN registration_type = ? THEN 1 ELSE 0 END ELSE COALESCE(member_quantity, 0) END), 0) as aggregate', [RegistrationType::Socio->value])->value('aggregate'))),
                TextColumn::make('companion_quantity')
                    ->label('Ud. acomp.')
                    ->visible(fn (): bool => $this->getOwnerRecord()->event_type === EventType::Venta)
                    ->state(fn (Registration $record): int => $record->saleQuantities()['companion_quantity'] ?? 0)
                    ->summarize(Summarizer::make()->using(fn (QueryBuilder $query): int => (int) $query
                        ->select([])->selectRaw('COALESCE(SUM(CASE WHEN member_quantity IS NULL THEN CASE WHEN registration_type = ? THEN 1 ELSE 0 END ELSE COALESCE(companion_quantity, 0) END), 0) as aggregate', [RegistrationType::Acompanante->value])->value('aggregate'))),
                TextColumn::make('non_member_quantity')
                    ->label('Ud. no socio')
                    ->visible(fn (): bool => $this->getOwnerRecord()->event_type === EventType::Venta)
                    ->state(fn (Registration $record): int => $record->saleQuantities()['non_member_quantity'] ?? 0)
                    ->summarize(Summarizer::make()->using(fn (QueryBuilder $query): int => (int) $query
                        ->select([])->selectRaw('COALESCE(SUM(CASE WHEN member_quantity IS NULL THEN CASE WHEN registration_type = ? THEN 1 ELSE 0 END ELSE COALESCE(non_member_quantity, 0) END), 0) as aggregate', [RegistrationType::NoSocio->value])->value('aggregate'))),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (RegistrationStatus $state): string => $state->color()),
                TextColumn::make('amount')
                    ->label('Base')
                    ->money('EUR')
                    ->summarize(Sum::make()->money('EUR', locale: 'es_ES')),
                TextColumn::make('surcharge_amount')
                    ->label('Recargo')
                    ->money('EUR')
                    ->summarize(Sum::make()->money('EUR', locale: 'es_ES')),
                TextColumn::make('discount_amount')
                    ->label('Bonificación')
                    ->money('EUR')
                    ->summarize(Sum::make()->money('EUR', locale: 'es_ES')),
                TextColumn::make('invitation_amount')
                    ->label('Invitación')
                    ->state(fn (Registration $record): ?string => $record->is_invitation ? $record->invitation_amount : null)
                    ->money('EUR')
                    ->badge()
                    ->color('info')
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->getOwnerRecord()->event_type === EventType::Evento)
                    ->summarize(Summarizer::make()->using(fn (QueryBuilder $query): float => (float) $query
                        ->select([])->selectRaw('COALESCE(SUM('.Registration::INVITATION_AMOUNT_SQL.'), 0) as aggregate')->value('aggregate'))->money('EUR', locale: 'es_ES')),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->money('EUR')
                    ->summarize(Summarizer::make()->using(fn (QueryBuilder $query): float => (float) $query
                        ->select([])->selectRaw('COALESCE(SUM('.Registration::TOTAL_AMOUNT_SQL.'), 0) as aggregate')->value('aggregate'))->money('EUR', locale: 'es_ES')),
                TextColumn::make('paid_at')
                    ->label('Pagada')
                    ->state(fn (Registration $record) => $record->is_invitation ? null : $record->paid_at)
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('is_invitation')
                    ->label('Invitaciones')
                    ->trueLabel('Solo invitaciones')
                    ->falseLabel('Sin invitación')
                    ->placeholder('Todas'),
                Filter::make('status')
                    ->label('Estado')
                    ->schema([
                        Select::make('scope')->label('Estado')->options([
                            'active' => 'Activas (sin canceladas)',
                            'pending' => 'Pendientes',
                            'confirmed' => 'Confirmadas',
                            'cancelled' => 'Canceladas',
                            'all' => 'Todas',
                        ])->default('active')->selectablePlaceholder(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['scope'] ?? 'active') {
                        'all' => $query,
                        'pending' => $query->where('status', RegistrationStatus::Pendiente->value),
                        'confirmed' => $query->where('status', RegistrationStatus::Confirmada->value),
                        'cancelled' => $query->where('status', RegistrationStatus::Cancelada->value),
                        default => $query->where('status', '!=', RegistrationStatus::Cancelada->value),
                    }),
            ])
            ->deferFilters(false)
            ->summaries(pageCondition: false, allTableCondition: true)
            ->recordActions([
                ViewAction::make(),
                WhatsAppRecordAction::make(),
                EditAction::make()->url(fn (Registration $record): ?string => $record->isVentaEspecial() ? RegistrationResource::getUrl('edit', ['record' => $record]) : null)
                    ->visible(fn (Registration $record): bool => RegistrationResource::canEdit($record)),
            ]);
    }
}
