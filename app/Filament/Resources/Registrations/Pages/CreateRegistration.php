<?php

namespace App\Filament\Resources\Registrations\Pages;

use App\Enums\EventType;
use App\Enums\RegistrationType;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Registrations\RegistrationResource;
use App\Models\Event;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateRegistration extends CreateRecord
{
    protected static string $resource = RegistrationResource::class;

    #[Locked]
    public ?int $sourceEventId = null;

    public function mount(): void
    {
        $event = null;
        $source = request()->query('from_event');

        if ($source !== null) {
            abort_unless(RegistrationResource::canCreate() && RegistrationResource::canViewAny() && EventResource::canViewAny(), 403);

            $id = filter_var($source, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($id === false, 404);

            $event = $this->authorizedSourceEvent($id);
            abort_unless($event->canAcceptRegistrations(), 403, 'El evento no admite nuevas inscripciones.');
            $this->sourceEventId = $id;
        }

        parent::mount();

        if ($event) {
            $sequence = (int) $event->last_registration_sequence + 1;
            $isSale = $event->event_type === EventType::Venta;

            $this->data = array_replace($this->data ?? [], [
                'event_id' => $event->getKey(),
                'registration_sequence' => $sequence,
                'registration_number' => sprintf('%s-%04d', $event->event_code, $sequence),
                'amount' => $isSale ? null : (float) $event->base_price,
                'surcharge_amount' => $isSale ? null : 0,
                'discount_amount' => $isSale ? null : 0,
                'total_amount' => $isSale ? null : number_format((float) $event->base_price, 2, '.', ''),
            ]);
        }
    }

    private function authorizedSourceEvent(int $id): Event
    {
        abort_unless(RegistrationResource::canCreate() && RegistrationResource::canViewAny() && EventResource::canViewAny(), 403);

        $event = Event::query()->findOrFail($id);
        abort_unless(EventResource::canView($event), 403);

        return $event;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if ($this->sourceEventId !== null) {
            $data['event_id'] = $this->sourceEventId;
        }

        $type = $data['registration_type'] ?? null;

        if ($type instanceof RegistrationType) {
            $type = $type->value;
        }

        if ($type !== RegistrationType::Acompanante->value) {
            return $data;
        }

        // UI uses member_id as sponsor and sponsor_member_id as companion.
        // Persist using model semantics: member_id=companion, sponsor_member_id=sponsor.
        $sponsorId = $data['member_id'] ?? null;
        $companionId = $data['sponsor_member_id'] ?? null;

        $data['member_id'] = $companionId;
        $data['sponsor_member_id'] = $sponsorId;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return parent::handleRecordCreation($data);
    }

    public function create(bool $another = false): void
    {
        try {
            if ($this->sourceEventId !== null) {
                $event = $this->authorizedSourceEvent($this->sourceEventId);

                if (! $event->canAcceptRegistrations()) {
                    throw ValidationException::withMessages(['event_id' => 'El evento no admite nuevas inscripciones.']);
                }

                $selectedEvent = $this->data['event_id'] ?? null;

                if ((! is_int($selectedEvent) && ! is_string($selectedEvent)) || (string) $selectedEvent !== (string) $this->sourceEventId) {
                    throw ValidationException::withMessages(['event_id' => 'No se puede cambiar el evento de origen.']);
                }

                $another = false;
            }

            parent::create($another);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();

            Notification::make()
                ->danger()
                ->title('No se puede guardar la inscripción')
                ->body((string) $message)
                ->send();
        }
    }

    protected function getRedirectUrl(): string
    {
        if ($this->sourceEventId !== null) {
            return EventResource::getUrl('view', ['record' => $this->sourceEventId]);
        }

        return parent::getRedirectUrl();
    }

    protected function getCancelFormAction(): Action
    {
        if ($this->sourceEventId === null) {
            return parent::getCancelFormAction();
        }

        return Action::make('cancel')
            ->label('Cancelar')
            ->color('gray')
            ->url(fn (): string => EventResource::getUrl('view', ['record' => $this->sourceEventId]));
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->hidden();
    }

    protected static ?string $title = 'Nueva inscripción';
}
