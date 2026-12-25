<?php

namespace App\Filament\Pages;

use App\Enums\EventType;
use App\Filament\Resources\Members\Actions\WhatsAppMemberAction;
use App\Models\Event;
use App\Models\Member;
use App\Models\User;
use App\Services\WhatsAppCenter;
use App\Services\WhatsAppCommunication;
use App\Services\WhatsAppOpenTicket;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

class WhatsAppCenterPage extends Page
{
    protected static ?string $navigationLabel = 'Centro de comunicaciones';

    protected static ?string $title = 'Centro de comunicaciones';

    protected static UnitEnum|string|null $navigationGroup = 'Comunicaciones';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.whatsapp-center';

    public array $filters = [];

    #[Locked]
    public array $appliedFilters = [];

    #[Locked]
    public int $resultPage = 1;

    #[Locked]
    public array $selected = [];

    #[Locked]
    public array $prepared = [];

    public string $template = 'general';

    public string $draft = '';

    #[Locked]
    public ?int $reviewId = null;

    #[Locked]
    public ?string $reviewName = null;

    public string $message = '';

    public static function canAccess(): bool
    {
        return WhatsAppCommunication::canAccess(User::current());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->filters = $this->appliedFilters = WhatsAppCenter::defaults();
        $this->draft = WhatsAppCenter::templates()['general']['message'];
    }

    private function query(): Builder
    {
        abort_unless(static::canAccess(), 403);

        $query = WhatsAppCenter::query(User::current(), $this->appliedFilters);
        abort_if($query === null, 403);

        return $query;
    }

    public function getViewData(): array
    {
        $query = $this->query();
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / WhatsAppCenter::PAGE_SIZE));

        $columns = ['id', 'member_number', 'first_name', 'last_name', 'member_type', 'status', 'phone', 'whatsapp_opt_in'];

        return [
            'candidates' => $query->forPage(min($this->resultPage, $pages), WhatsAppCenter::PAGE_SIZE)->get($columns),
            'total' => $total,
            'templateOptions' => WhatsAppCenter::templateOptions(User::current()),
            'pages' => $pages,
            'queue' => Member::query()->whereKey(array_keys($this->selected))->orderBy('last_name')->orderBy('first_name')->get($columns)->keyBy('id'),
            'canFilterQuotas' => WhatsAppCenter::canFilterQuotas(User::current()),
            'canFilterEvents' => WhatsAppCenter::canFilterEvents(User::current()),
            'events' => WhatsAppCenter::canFilterEvents(User::current())
                ? Event::query()->where('event_type', EventType::Evento->value)->orderByDesc('start_date')->orderBy('id')->pluck('name', 'id')
                : [],
        ];
    }

    public function applyFilters(): void
    {
        abort_unless(static::canAccess(), 403);

        $filters = WhatsAppCenter::filters(User::current(), $this->filters);

        if ($filters === null) {
            throw ValidationException::withMessages(['filters' => 'Revisa los filtros y tus permisos.']);
        }

        $this->filters = $this->appliedFilters = $filters;
        $this->resultPage = 1;
        $this->clearSelection();
    }

    public function changePage(int $page): void
    {
        $pages = max(1, (int) ceil($this->query()->count() / WhatsAppCenter::PAGE_SIZE));
        $this->resultPage = max(1, min($page, $pages));
    }

    public function selectRecipient(int $id): void
    {
        $member = $this->query()->find($id);
        $phone = WhatsAppCommunication::recipientPhone($member);

        if ($phone === null) {
            throw ValidationException::withMessages(['selection' => 'Este destinatario ya no cumple los filtros o no dispone de autorización y teléfono válido.']);
        }

        $this->addRecipients([$id => $phone]);
    }

    public function selectPage(): void
    {
        $query = $this->query();
        $pages = max(1, (int) ceil((clone $query)->count() / WhatsAppCenter::PAGE_SIZE));
        $members = $query->forPage(min($this->resultPage, $pages), WhatsAppCenter::PAGE_SIZE)->get();
        $recipients = [];

        foreach ($members as $member) {
            if ($phone = WhatsAppCommunication::recipientPhone($member)) {
                $recipients[$member->id] = $phone;
            }
        }

        $this->addRecipients($recipients);
    }

    private function addRecipients(array $recipients): void
    {
        $selection = $this->selected + $recipients;

        if (count($selection) > WhatsAppCenter::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['selection' => 'Puedes seleccionar hasta '.WhatsAppCenter::MAX_RECIPIENTS.' destinatarios por tanda.']);
        }

        $this->resetErrorBag('selection');
        $this->selected = $selection;
    }

    public function removeRecipient(int $id): void
    {
        $this->query();
        unset($this->selected[$id], $this->prepared[$id]);

        if ($this->reviewId === $id) {
            $this->closeReview();
        }
    }

    public function clearSelection(): void
    {
        $this->query();
        $this->selected = [];
        $this->prepared = [];
        $this->closeReview();
        $this->resetErrorBag();
    }

    public function loadTemplate(): void
    {
        $this->query();
        $message = WhatsAppCenter::templateMessage(User::current(), $this->template);

        if ($message === null) {
            throw ValidationException::withMessages(['draft' => 'Selecciona una plantilla activa y válida.']);
        }

        $this->draft = $message;
        $this->closeReview();
        $this->resetErrorBag('draft');
    }

    public function reviewRecipient(int $id): void
    {
        $member = $this->selectedMember($id);
        $message = WhatsAppCenter::personalize($member, $this->draft);

        if ($message === null) {
            throw ValidationException::withMessages(['draft' => 'Revisa el texto, las variables permitidas y la longitud del mensaje personalizado.']);
        }

        $this->reviewId = $id;
        $this->reviewName = $member->full_name;
        $this->message = $message;
        $this->resetErrorBag();
    }

    private function selectedMember(int $id): Member
    {
        $member = $this->query()->find($id);
        $phone = WhatsAppCommunication::recipientPhone($member);

        if ($phone === null || ! isset($this->selected[$id]) || ! hash_equals($this->selected[$id], $phone)) {
            throw ValidationException::withMessages(['selection' => 'El destinatario ha cambiado o ya no cumple los requisitos. Retíralo de la selección y vuelve a añadirlo si procede.']);
        }

        return $member;
    }

    public function prepareMessage(): void
    {
        $this->query();

        if ($this->reviewId === null) {
            throw ValidationException::withMessages(['message' => 'Selecciona y revisa primero un destinatario.']);
        }

        $member = $this->selectedMember($this->reviewId);

        if ($member->full_name !== $this->reviewName) {
            throw ValidationException::withMessages(['message' => 'El nombre del destinatario ha cambiado. Vuelve a revisar el mensaje.']);
        }

        if ($error = WhatsAppCommunication::messageError($this->message)) {
            throw ValidationException::withMessages(['message' => $error]);
        }

        $phone = $this->selected[$this->reviewId];
        $ticket = WhatsAppOpenTicket::issueForSelection(
            User::current(),
            $member,
            $this->appliedFilters,
            $phone,
            $this->message,
            session()->getId(),
        );

        if ($ticket === null) {
            throw ValidationException::withMessages(['selection' => 'El destinatario ya no cumple los requisitos. Revisa la selección.']);
        }

        $this->prepared[$this->reviewId] = true;
        $this->closeReview();
        WhatsAppMemberAction::preparedNotification($ticket, $phone)->send();
    }

    public function closeReview(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->reviewId = null;
        $this->reviewName = null;
        $this->message = '';
        $this->resetErrorBag('message');
    }
}
