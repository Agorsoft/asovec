<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Filament\Resources\Transactions\Widgets\TransactionTotals;
use Filament\Actions\CreateAction;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;

class ListTransactions extends ListRecords
{
    use ExposesTableToWidgets;

    protected function getFooterWidgets(): array
    {
        return [TransactionTotals::class];
    }

    protected static string $resource = TransactionResource::class;

    protected static ?string $title = 'Transacciones';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva transacción'),
        ];
    }
}
