<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Enums\TransactionSourceType;
use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Association;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateTransaction extends CreateRecord
{
    protected static string $resource = TransactionResource::class;

    protected static ?string $title = 'Nueva transacción';

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->hidden();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['source_type'] = TransactionSourceType::Manual->value;
        $data['category_id'] = null;
        $data['parent_transaction_id'] = null;
        $data['reference_type'] = null;
        $data['reference_id'] = null;

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $data['receipt_number'] = Association::nextReceiptNumber();

            return parent::handleRecordCreation($data);
        });
    }
}
