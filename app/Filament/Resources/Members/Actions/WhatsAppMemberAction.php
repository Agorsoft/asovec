<?php

namespace App\Filament\Resources\Members\Actions;

use App\Models\Member;
use App\Models\User;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;

final class WhatsAppMemberAction
{
    public static function make(): Action
    {
        return Action::make('sendWhatsApp')
            ->label('Enviar WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('success')
            ->visible(fn (?Member $record): bool => WhatsAppCommunication::canAccess(User::current())
                && WhatsAppCommunication::recipientPhone($record) !== null)
            ->modalHeading(fn (Member $record): string => 'Enviar WhatsApp a '.$record->full_name)
            ->modalDescription(fn (Member $record): string => 'Destinatario: +'.WhatsAppCommunication::recipientPhone($record).'. Comprueba que utilizas la cuenta de WhatsApp de la asociación. Podrás abrir la conversación en otra pestaña. El mensaje no se enviará hasta que lo confirmes en WhatsApp.')
            ->modalSubmitActionLabel('Preparar mensaje')
            ->modalCancelActionLabel('Cancelar')
            ->fillForm(fn (Member $record): array => [
                'recipient_phone' => WhatsAppCommunication::recipientPhone($record),
                'message' => '',
            ])
            ->schema([
                Hidden::make('recipient_phone')->required(),
                Textarea::make('message')
                    ->label('Mensaje')
                    ->placeholder('Escribe aquí tu mensaje…')
                    ->required()
                    ->rows(6)
                    ->maxLength(WhatsAppCommunication::MAX_MESSAGE_LENGTH)
                    ->helperText('No incluyas datos bancarios, información sensible ni enlaces privados. El texto se transferirá a WhatsApp al abrir la conversación.')
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if ($error = WhatsAppCommunication::messageError($value)) {
                                $fail($error);
                            }
                        },
                    ]),
            ])
            ->action(function (Member $record, array $data): void {
                $ticket = WhatsAppOpenTicket::issue(
                    User::current(),
                    $record,
                    $data['recipient_phone'] ?? null,
                    $data['message'] ?? null,
                    session()->getId(),
                );

                if ($ticket === null) {
                    Notification::make()
                        ->danger()
                        ->title('No se puede abrir WhatsApp')
                        ->body('Comprueba los permisos, la autorización y el teléfono del destinatario. Cierra el formulario y vuelve a abrirlo.')
                        ->send();

                    return;
                }

                self::preparedNotification($ticket, $data['recipient_phone'])->send();
            });
    }

    public static function preparedNotification(string $ticket, string $recipientPhone, ?array $document = null): Notification
    {
        $actions = [
            Action::make('openWhatsApp')
                ->label('Abrir WhatsApp')
                ->color('success')
                ->button()
                ->url(route('members.whatsapp.open', ['ticket' => $ticket]), shouldOpenInNewTab: true)
                ->extraAttributes(['rel' => 'noopener noreferrer'])
                ->close(),
        ];

        $body = 'Destinatario: +'.$recipientPhone.'. Abre WhatsApp en otra pestaña para revisar y enviar el mensaje. El enlace caduca en 5 minutos.';

        if ($document !== null) {
            $body .= ' Si quieres enviar el documento, abre y descarga primero el PDF y adjúntalo manualmente en WhatsApp.';
            array_unshift($actions, Action::make('openWhatsAppDocument')
                ->label($document['label'])
                ->color('gray')
                ->button()
                ->url($document['url'], shouldOpenInNewTab: true)
                ->extraAttributes(['rel' => 'noopener noreferrer']));
        }

        return Notification::make()
            ->success()
            ->title('Mensaje preparado')
            ->body($body)
            ->persistent()
            ->actions($actions);
    }
}
