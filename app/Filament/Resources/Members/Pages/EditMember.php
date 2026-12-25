<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\MemberStatus;
use App\Enums\QuotaStatus;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Association;
use App\Models\Quota;
use App\Services\AssociationClock;
use App\Services\QuotaPeriodService;
use App\Services\QuotaTypeResolver;
use App\Support\MemberPhoto;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class EditMember extends EditRecord
{
    protected static string $resource = MemberResource::class;

    private bool $optInNewlyActivated = false;

    protected function getAllRelationManagers(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => MemberResource::getUrl('index'))
                ->color('gray'),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->previousUrl ?? $this->getResourceUrl();
    }

    protected function onValidationError(ValidationException $exception): void
    {
        Notification::make()
            ->danger()
            ->title('Errores en el formulario')
            ->body(collect($exception->errors())->flatten()->join("\n"))
            ->persistent()
            ->send();
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        if ($this->record->isSocio() && filled($this->record->photo_path) && MemberPhoto::path($this->record) === null) {
            // An obsolete reference must not become an existing upload in the browser.
            $data['photo_path'] = null;
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->isSocio() && blank($data['photo_path'] ?? null) && filled($this->record->photo_path) && MemberPhoto::path($this->record) === null) {
            // Keep the unresolved reference for diagnostics unless a new photo replaces it.
            unset($data['photo_path']);
        }

        // Capture whether any opt-in is being newly activated before the record is updated.
        $this->optInNewlyActivated =
            (! $this->record->whatsapp_opt_in && (bool) ($data['whatsapp_opt_in'] ?? false)) ||
            (! $this->record->sms_opt_in && (bool) ($data['sms_opt_in'] ?? false)) ||
            (! $this->record->email_opt_in && (bool) ($data['email_opt_in'] ?? false));

        if (Arr::get($data, 'status') === MemberStatus::Activo->value && empty(Arr::get($data, 'joined_at'))) {
            $data['joined_at'] = AssociationClock::today();
        }

        if (
            Arr::get($data, 'status') === MemberStatus::Pendiente->value
            && $this->record->status === MemberStatus::Activo
            && $this->record->hasCurrentPaidQuota()
        ) {
            throw ValidationException::withMessages([
                'status' => 'No se puede cambiar a Pendiente mientras exista una cuota actual pagada. Solo puede pasar a Baja.',
            ]);
        }

        // If status is Baja and no left_at provided, set to today
        if (Arr::get($data, 'status') === MemberStatus::Baja->value && empty(Arr::get($data, 'left_at'))) {
            $data['left_at'] = AssociationClock::today();
        }

        // If trying to activate but no quota selected, revert to Pendiente and notify.
        // Exception: if the member is already Activo with a paid quota, editing other
        // fields must not force re-selection of the quota.
        $alreadyActiveWithPaidQuota = $this->record->status === MemberStatus::Activo
            && $this->record->hasCurrentPaidQuota();

        if (Arr::get($data, 'status') === MemberStatus::Activo->value && empty(Arr::get($data, 'quota_id')) && ! $alreadyActiveWithPaidQuota) {
            $data['status'] = MemberStatus::Pendiente->value;

            $hasAvailableTypes = QuotaTypeResolver::hasAvailableTypes();

            Notification::make()
                ->warning()
                ->title($hasAvailableTypes ? 'No se asignó cuota' : 'No hay tipos de cuota disponibles')
                ->body($hasAvailableTypes
                    ? 'No se seleccionó ningún tipo de cuota. El socio se guardará como Pendiente.'
                    : 'No existen tipos de cuota para activar socios. Cree al menos uno y vuelva a intentarlo.')
                ->send();
        }

        if (Arr::get($data, 'status') === MemberStatus::Activo->value && empty(Arr::get($data, 'member_number'))) {
            $data['member_number'] = (string) Association::nextMemberNumber();
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $state = $this->form->getState();

        // Notify about printing consent sheet before any early returns from quota logic.
        $this->maybeNotifyPrintConsent();

        if (($state['status'] ?? null) === MemberStatus::Activo->value && ! empty($state['quota_id'])) {
            $quotaType = QuotaTypeResolver::resolve((int) $state['quota_id']);

            if ($quotaType) {
                $periodData = QuotaPeriodService::forMember($this->record, $quotaType);

                $paymentMethod = $this->record->payment_method_id;
                $paymentMethodValue = $paymentMethod instanceof \BackedEnum
                    ? $paymentMethod->value
                    : (is_string($paymentMethod) ? $paymentMethod : null);

                $quota = Quota::query()->where('member_id', $this->record->id)
                    ->whereDate('period_start', $periodData['period_start'])
                    ->whereDate('period_end', $periodData['period_end'])
                    ->where('status', '!=', QuotaStatus::Cancelada->value)
                    ->first();

                if ($quota) {
                    if ($quota->status !== QuotaStatus::Pagada) {
                        $quota->markAsPaid($paymentMethodValue ?? 'Transferencia');
                    }

                    return;
                }

                Quota::createAtCurrentTariff([
                    'member_id' => $this->record->id,
                    'quota_type_id' => $quotaType->id,
                    'period_start' => $periodData['period_start'],
                    'period_end' => $periodData['period_end'],
                    'due_date' => $periodData['due_date'],
                    'amount' => QuotaPeriodService::defaultAmount($quotaType) ?? 0,
                    'status' => QuotaStatus::Pagada,
                    'paid_at' => AssociationClock::localDateTime(),
                    'payment_method' => $paymentMethodValue,
                ]);
            }
        }

        if (($state['status'] ?? null) === MemberStatus::Pendiente->value && ! empty($state['quota_id'])) {
            $quotaType = QuotaTypeResolver::resolve((int) $state['quota_id']);

            if ($quotaType) {
                $periodData = QuotaPeriodService::forMember($this->record, $quotaType);

                $existingQuota = Quota::query()
                    ->where('member_id', $this->record->id)
                    ->whereDate('period_start', $periodData['period_start'])
                    ->whereDate('period_end', $periodData['period_end'])
                    ->where('status', '!=', QuotaStatus::Cancelada->value)
                    ->first();

                if (! $existingQuota) {
                    Quota::createAtCurrentTariff([
                        'member_id' => $this->record->id,
                        'quota_type_id' => $quotaType->id,
                        'period_start' => $periodData['period_start'],
                        'period_end' => $periodData['period_end'],
                        'due_date' => $periodData['due_date'],
                        'amount' => QuotaPeriodService::defaultAmount($quotaType) ?? 0,
                        'status' => QuotaStatus::Pendiente,
                    ]);
                }
            }
        }

        // Sincronizar el contador sin permitir retrocesos.
        if (filled($this->record->member_number)) {
            Association::syncLastMemberNumber(
                (string) $this->record->member_number
            );
        }
    }

    private function maybeNotifyPrintConsent(): void
    {
        if (! $this->optInNewlyActivated) {
            return;
        }

        Notification::make()
            ->info()
            ->title('¿Imprimir hoja de consentimiento?')
            ->body('Se han activado nuevas preferencias de comunicación. ¿Deseas imprimir la hoja de consentimiento para que el socio la firme?')
            ->persistent()
            ->actions([
                Action::make('print')
                    ->label('Imprimir')
                    ->button()
                    ->url(route('members.consent.print', $this->record), shouldOpenInNewTab: true),
                Action::make('skip')
                    ->label('Omitir')
                    ->close(),
            ])
            ->send();
    }
}
