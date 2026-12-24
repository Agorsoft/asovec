<?php

namespace App\Filament\Resources\Registrations\Tables;

use App\Enums\EventStatus;
use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Association;
use App\Models\Member;
use App\Models\Registration;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RegistrationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('registration_number')
                    ->label('Nº inscripción')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('event.name')
                    ->label('Evento')
                    ->searchable()
                    ->sortable(),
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
                    ->badge()
                    ->sortable(),
                TextColumn::make('sale_quantities')
                    ->label('Ud. S / A / NS')
                    ->state(fn (Registration $record): ?string => $record->saleQuantitySummary())
                    ->placeholder('—')
                    ->tooltip('Unidades: socio / acompañante / no socio'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->color(fn (RegistrationStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Importe')
                    ->money('EUR')
                    ->sortable(),
                TextColumn::make('surcharge_amount')
                    ->label('Recargo')
                    ->money('EUR')
                    ->sortable(),
                TextColumn::make('discount_amount')
                    ->label('Bonificación')
                    ->money('EUR'),
                TextColumn::make('invitation_amount')
                    ->label('Invitación')
                    ->state(fn (Registration $record): ?string => $record->is_invitation ? $record->invitation_amount : null)
                    ->money('EUR')
                    ->badge()
                    ->color('info')
                    ->placeholder('—'),
                TextColumn::make('total_amount')
                    ->label('Total')
                    ->money('EUR'),
                TextColumn::make('paid_at')
                    ->label('Pagada')
                    ->state(fn (Registration $record) => $record->is_invitation ? null : $record->paid_at)
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_invitation')
                    ->label('Invitaciones')
                    ->trueLabel('Solo invitaciones')
                    ->falseLabel('Sin invitación')
                    ->placeholder('Todas'),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->options([
                        'active' => 'Activas',
                        RegistrationStatus::Pendiente->value => 'Pendientes',
                        RegistrationStatus::Confirmada->value => 'Confirmadas',
                        RegistrationStatus::Cancelada->value => 'Canceladas',
                        'all' => 'Todas',
                    ])
                    ->default('active')
                    ->selectablePlaceholder(false)
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? 'active';

                        return match ($status) {
                            'all' => $query,

                            'active' => $query
                                ->whereIn('status', [
                                    RegistrationStatus::Pendiente->value,
                                    RegistrationStatus::Confirmada->value,
                                ])
                                ->whereHas('event', fn (Builder $q): Builder => $q->where(
                                    'status',
                                    '!=',
                                    EventStatus::Finalizado->value
                                )
                                ),

                            default => $query->where('status', $status),
                        };
                    }),

                SelectFilter::make('event_id')
                    ->label('Evento')
                    ->relationship('event', 'name'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('confirm')
                        ->label('Confirmar')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn (Registration $record): bool => RegistrationResource::canEdit($record) && $record->status === RegistrationStatus::Pendiente)
                        ->schema([
                            Select::make('payment_method')
                                ->label('Método de pago')
                                ->options(fn (): array => Association::paymentMethodOptions())
                                ->default(fn (): ?string => Association::defaultPaymentMethod())
                                ->native(false)
                                ->visible(fn (Registration $record): bool => ! $record->is_invitation)
                                ->required(fn (Registration $record): bool => ! $record->is_invitation),
                            Textarea::make('notes')
                                ->label('Notas')
                                ->rows(3),
                        ])
                        ->action(function (Registration $record, array $data): void {
                            abort_unless(RegistrationResource::canEdit($record), 403);
                            $paymentMethod = $data['payment_method'] ?? null;
                            $paymentMethod = $paymentMethod instanceof PaymentMethod ? $paymentMethod->value : $paymentMethod;

                            $record->confirm(
                                $paymentMethod,
                                filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
                            );

                            Notification::make()
                                ->success()
                                ->title('Inscripción confirmada')
                                ->actions([
                                    Action::make('printReceipt')
                                        ->label('Imprimir recibo A4')
                                        ->url(route('registrations.receipt.show', ['registration' => $record->id, 'type' => 'full']))
                                        ->openUrlInNewTab()
                                        ->button(),
                                ])
                                ->send();
                        }),
                    Action::make('cancel')
                        ->label('Cancelar')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->visible(fn (Registration $record): bool => RegistrationResource::canEdit($record) && $record->status !== RegistrationStatus::Cancelada)
                        ->requiresConfirmation()
                        ->action(function (Registration $record): void {
                            abort_unless(RegistrationResource::canEdit($record), 403);
                            $record->update([
                                'status' => RegistrationStatus::Cancelada,
                            ]);

                            $notification = Notification::make()
                                ->success()
                                ->title('Inscripción cancelada');

                            if ($record->canPrintRefundReceipt()) {
                                $notification->actions([
                                    Action::make('printRefund')
                                        ->label('Imprimir nota de devolución')
                                        ->url(route('registrations.receipt.show', ['registration' => $record->id, 'type' => 'refund']))
                                        ->openUrlInNewTab()
                                        ->button(),
                                ]);
                            }

                            $notification->send();
                        }),
                    ViewAction::make()
                        ->label('Ver'),
                    EditAction::make()
                        ->label('Editar'),
                    Action::make('separator')
                        ->label('—')
                        ->disabled()
                        ->color('gray'),
                    Action::make('printRefundReceipt')
                        ->label('Nota de devolución')
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('warning')
                        ->visible(fn (Registration $record): bool => $record->canPrintRefundReceipt())
                        ->url(fn (Registration $record) => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'refund',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printReceiptFull')
                        ->label('Recibo completo')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record) => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'full',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printReceiptAssociation')
                        ->label('Recibo de asociación')
                        ->icon('heroicon-o-building-office-2')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record) => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'association',
                        ]))
                        ->openUrlInNewTab(),
                    Action::make('printReceiptMember')
                        ->label('Recibo de socio')
                        ->icon('heroicon-o-user')
                        ->color('gray')
                        ->visible(fn (Registration $record): bool => $record->canPrintReceipt())
                        ->url(fn (Registration $record) => route('registrations.receipt.show', [
                            'registration' => $record->id,
                            'type' => 'member',
                        ]))
                        ->openUrlInNewTab(),
                ]),
            ])
            ->toolbarActions([])
            ->emptyStateHeading('No hay inscripciones registradas.');
    }
}
