<?php

namespace App\Filament\Resources\Transactions\Pages;

use App\Filament\Resources\Transactions\TransactionResource;
use App\Models\Transaction;
use App\Services\TransactionReceiptService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use App\Services\TransactionRelationsService;
use Illuminate\Database\Eloquent\Collection;

class ViewTransaction extends ViewRecord
{
    protected static string $resource = TransactionResource::class;

    protected static ?string $title = 'Ver transacción';

    protected ?Collection $relatedTransactionsCache = null;

    protected function getRelatedTransactions(): Collection
    {
        return $this->relatedTransactionsCache ??=
            TransactionRelationsService::related(
                $this->getRecord()
            );
    }

    protected function canPrintReceipt(): bool
    {
        $record = $this->getRecord();

        return $record instanceof Transaction
            && TransactionReceiptService::canPrint($record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToListing')
                ->label('Volver al listado')
                ->icon('heroicon-o-arrow-left')
                ->url(fn () => TransactionResource::getUrl('index'))
                ->color('gray'),

            ActionGroup::make([
                Action::make('printReceiptFull')
                    ->label('Justificante completo A4')
                    ->icon('heroicon-o-printer')
                    ->url(fn (): ?string =>
                        TransactionReceiptService::url(
                            $this->getRecord(),
                            'full'
                        )
                    )
                    ->openUrlInNewTab(),

                Action::make('printReceiptAssociation')
                    ->label('Original asociación A5')
                    ->icon('heroicon-o-building-office-2')
                    ->url(fn (): ?string =>
                        TransactionReceiptService::url(
                            $this->getRecord(),
                            'association'
                        )
                    )
                    ->openUrlInNewTab(),

                Action::make('printReceiptRecipient')
                    ->label('Copia interesado A5')
                    ->icon('heroicon-o-user')
                    ->url(fn (): ?string =>
                        TransactionReceiptService::url(
                            $this->getRecord(),
                            'recipient'
                        )
                    )
                    ->openUrlInNewTab(),
            ])
                ->label('Imprimir')
                ->icon('heroicon-o-printer')
                ->button()
                ->visible(fn (): bool => $this->canPrintReceipt()),

            ActionGroup::make(
                $this->getRelatedTransactions()
                    ->map(fn (Transaction $related): Action =>
                        Action::make('relatedTransaction'.$related->id)
                            ->label(
                                TransactionRelationsService::label($related)
                            )
                            ->icon('heroicon-o-arrow-top-right-on-square')
                            ->url(
                                TransactionRelationsService::url($related)
                            )
                    )
                    ->all()
            )
                ->label('Movimientos relacionados')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->button()
                ->visible(fn (): bool =>
                    $this->getRelatedTransactions()->isNotEmpty()
                ),
                
            EditAction::make()
                ->label('Editar'),
        ];
    }
}
