<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Models\Quota;
use App\Models\Registration;
use App\Models\User;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use App\Services\WhatsAppRecordCommunication;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;

final class WhatsAppRecordAction
{
    public static function make(): Action
    {
        return Action::make('sendWhatsApp')
            ->label('Enviar WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->visible(fn (Quota|Registration|null $record): bool => WhatsAppRecordCommunication::context(User::current(), $record) !== null)
            ->modalHeading(fn (Quota|Registration $record): string => 'Enviar WhatsApp — '.($record instanceof Quota ? 'Cuota' : 'Inscripción'))
            ->modalDescription(function (Quota|Registration $record): string {
                $context = WhatsAppRecordCommunication::context(User::current(), $record->fresh());

                return $context === null
                    ? 'Los datos han cambiado. Cierra el formulario y vuelve a abrirlo.'
                    : 'Destinatario: '.$context['member']->full_name.' (+'.$context['phone'].'). Revisa el texto y utiliza la cuenta de WhatsApp de la asociación. El envío es manual.';
            })
            ->modalSubmitActionLabel('Preparar mensaje')
            ->modalCancelActionLabel('Cancelar')
            ->fillForm(function (Quota|Registration $record): array {
                $context = WhatsAppRecordCommunication::context(User::current(), $record->fresh());

                return [
                    'recipient_phone' => $context['phone'] ?? null,
                    'context_snapshot' => $context['fingerprint'] ?? null,
                    'message' => $context['message'] ?? '',
                ];
            })
            ->schema([
                Hidden::make('recipient_phone')->required(),
                Hidden::make('context_snapshot')->required(),
                Textarea::make('message')
                    ->label('Mensaje')
                    ->required()
                    ->rows(6)
                    ->maxLength(WhatsAppCommunication::MAX_MESSAGE_LENGTH)
                    ->helperText('Revisa el importe, fechas y destinatario. No incluyas datos bancarios, información sensible ni enlaces privados. Los PDF se adjuntan manualmente desde WhatsApp.')
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if ($error = WhatsAppCommunication::messageError($value)) {
                                $fail($error);
                            }
                        },
                    ]),
            ])
            ->action(function (Quota|Registration $record, array $data): void {
                $prepared = WhatsAppOpenTicket::issueForRecord(
                    User::current(),
                    $record,
                    $data['context_snapshot'] ?? null,
                    $data['recipient_phone'] ?? null,
                    $data['message'] ?? null,
                    session()->getId(),
                );

                if ($prepared === null) {
                    Notification::make()
                        ->danger()
                        ->title('No se puede abrir WhatsApp')
                        ->body('Comprueba los permisos, el teléfono, la autorización y el estado del registro. Cierra el formulario y vuelve a abrirlo.')
                        ->send();

                    return;
                }

                WhatsAppMemberAction::preparedNotification($prepared['ticket'], $data['recipient_phone'], $prepared['document'])->send();
            });
    }
}
