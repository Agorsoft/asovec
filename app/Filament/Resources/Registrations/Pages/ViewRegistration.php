<?php

namespace App\Filament\Resources\Registrations\Pages;

use App\Enums\PaymentMethod;
use App\Enums\RegistrationStatus;
use App\Filament\Actions\WhatsAppRecordAction;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Association;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewRegistration extends ViewRecord
{
    protected static string $resource = RegistrationResource::class;

    protected static ?string $title = 'Ver inscripción';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => RegistrationResource::getUrl('index'))
                ->color('gray'),
            Action::make('confirm')
                ->label('Confirmar')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => RegistrationResource::canEdit($this->record) && $this->record->status === RegistrationStatus::Pendiente)
                ->schema([
                    Select::make('payment_method')
                        ->label('Método de pago')
                        ->options(fn (): array => Association::paymentMethodOptions())
                        ->default(fn (): ?string => Association::defaultPaymentMethod())
                        ->native(false)
                        ->visible(fn (): bool => ! $this->record->is_invitation)
                        ->required(fn (): bool => ! $this->record->is_invitation),
                    Textarea::make('notes')
                        ->label('Notas')
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    abort_unless(RegistrationResource::canEdit($this->record), 403);
                    $paymentMethod = $data['payment_method'] ?? null;
                    $paymentMethod = $paymentMethod instanceof PaymentMethod ? $paymentMethod->value : $paymentMethod;

                    $this->record->confirm(
                        $paymentMethod,
                        filled($data['notes'] ?? null) ? (string) $data['notes'] : null,
                    );

                    $this->record->refresh();

                    Notification::make()
                        ->success()
                        ->title('Inscripción confirmada')
                        ->actions([
                            Action::make('printReceipt')
                                ->label('Imprimir recibo A4')
                                ->url(route('registrations.receipt.show', ['registration' => $this->record->id, 'type' => 'full']))
                                ->openUrlInNewTab()
                                ->button(),
                        ])
                        ->send();
                }),
            WhatsAppRecordAction::make()
                ->record(fn () => $this->getRecord()),
            ActionGroup::make([
                Action::make('printReceiptFull')
                    ->label('Recibo completo')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('gray')
                    ->visible(fn (): bool => $this->record->canPrintReceipt())
                    ->url(fn () => route('registrations.receipt.show', [
                        'registration' => $this->record->id,
                        'type' => 'full',
                    ]))
                    ->openUrlInNewTab(),
                Action::make('printReceiptAssociation')
                    ->label('Recibo de asociación')
                    ->icon('heroicon-o-building-office-2')
                    ->color('gray')
                    ->visible(fn (): bool => $this->record->canPrintReceipt())
                    ->url(fn () => route('registrations.receipt.show', [
                        'registration' => $this->record->id,
                        'type' => 'association',
                    ]))
                    ->openUrlInNewTab(),
                Action::make('printReceiptMember')
                    ->label('Recibo de participante')
                    ->icon('heroicon-o-user')
                    ->color('gray')
                    ->visible(fn (): bool => $this->record->canPrintReceipt())
                    ->url(fn () => route('registrations.receipt.show', [
                        'registration' => $this->record->id,
                        'type' => 'member',
                    ]))
                    ->openUrlInNewTab(),
                Action::make('printRefundReceipt')
                    ->label('Nota de devolución')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible(fn (): bool => $this->record->canPrintRefundReceipt())
                    ->url(fn () => route('registrations.receipt.show', [
                        'registration' => $this->record->id,
                        'type' => 'refund',
                    ]))
                    ->openUrlInNewTab(),
            ])
                ->label('Imprimir')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(fn (): bool => $this->record->canPrintReceipt() || $this->record->canPrintRefundReceipt())
                ->button(),
            EditAction::make()
                ->label('Editar'),
            Action::make('cancel')
                ->label('Cancelar')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(fn (): bool => RegistrationResource::canEdit($this->record) && $this->record->status !== RegistrationStatus::Cancelada)
                ->requiresConfirmation()
                ->action(function (): void {
                    abort_unless(RegistrationResource::canEdit($this->record), 403);
                    $this->record->update([
                        'status' => RegistrationStatus::Cancelada,
                    ]);

                    $this->record->refresh();

                    $notification = Notification::make()
                        ->success()
                        ->title('Inscripción cancelada');

                    if ($this->record->canPrintRefundReceipt()) {
                        $notification->actions([
                            Action::make('printRefund')
                                ->label('Imprimir nota de devolución')
                                ->url(route('registrations.receipt.show', ['registration' => $this->record->id, 'type' => 'refund']))
                                ->openUrlInNewTab()
                                ->button(),
                        ]);
                    }

                    $notification->send();
                }),
        ];
    }
}
