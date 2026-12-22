<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Member;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ConvertNonMember extends EditMember
{
    protected static ?string $title = 'Convertir en socio';

    protected ?bool $hasDatabaseTransactions = true;

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        abort_unless(
            MemberResource::canEdit($this->getRecord())
            && $this->getRecord()->isNoSocio(),
            403
        );
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['member_type'] = MemberType::Socio->value;
        $data['status'] = MemberStatus::Pendiente->value;
        $data['member_number'] = null;
        $data['joined_at'] = null;
        $data['left_at'] = null;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $member = Member::query()
            ->lockForUpdate()
            ->findOrFail($this->getRecord()->getKey());

        abort_unless(MemberResource::canEdit($member), 403);

        if (! $member->isNoSocio()) {
            throw ValidationException::withMessages([
                'data.status' =>
                    'Este registro ya ha sido convertido en socio.',
            ]);
        }

        $data['member_type'] = MemberType::Socio->value;
        $data['member_number'] = null;

        return parent::mutateFormDataBeforeSave($data);
    }

    protected function handleRecordUpdate(
        Model $record,
        array $data
    ): Model {
        $data['member_type'] = MemberType::Socio->value;

        return parent::handleRecordUpdate($record, $data);
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Convertido a socio correctamente';
    }

    protected function getRedirectUrl(): ?string
    {
        return MemberResource::getUrl('view', [
            'record' => $this->getRecord(),
        ]);
    }

    protected function getCancelFormAction(): \Filament\Actions\Action
    {
        return parent::getCancelFormAction()
            ->url(fn (): string => MemberResource::getUrl(
                'view-non-member',
                ['record' => $this->getRecord()]
            ));
    }
}