<?php

namespace App\Filament\Resources\Transactions\Widgets;

use App\Enums\TransactionType;
use App\Filament\Resources\Transactions\Pages\ListTransactions;
use App\Filament\Resources\Transactions\TransactionResource;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TransactionTotals extends StatsOverviewWidget
{
    use InteractsWithPageTable;

    protected ?string $pollingInterval = '15s';

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return TransactionResource::canViewAny();
    }

    protected function getTablePage(): string
    {
        return ListTransactions::class;
    }

    protected function getStats(): array
    {
        $query = $this->getPageTableQuery();

        $totals = (clone $query)->reorder()->toBase()
            ->select([])
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) as income', [TransactionType::Ingreso->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount ELSE 0 END), 0) as expense', [TransactionType::Gasto->value])
            ->first();

        $income = (float) ($totals->income ?? 0);
        $expense = (float) ($totals->expense ?? 0);
        $balance = round($income - $expense, 2);
        $money = fn (float $value): string => number_format($value, 2, ',', '.').' €';

        return [
            Stat::make('Total ingresos', $money($income))
                ->description('Todos los registros filtrados')
                ->color('success'),
            Stat::make('Total gastos', $money($expense))
                ->description('Todos los registros filtrados')
                ->color('danger'),
            Stat::make('Saldo neto', $money($balance))
                ->description('Ingresos menos gastos')
                ->color($balance < 0 ? 'danger' : ($balance > 0 ? 'success' : 'gray')),
        ];
    }
}
