<?php

namespace App\Filament\Resources\Transactions\Tables;

use App\Enums\EventType;
use App\Enums\TransactionSourceType;
use App\Enums\TransactionType;
use App\Models\Event;
use App\Models\QuotaType;
use App\Services\TransactionFilters;
use App\Models\Transaction;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\DatePicker;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->headerActions([
                Action::make('exportTransactions')
                    ->label('Exportar')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->schema([
                        CheckboxList::make('optional_columns')
                            ->label('Columnas opcionales')
                            ->options([
                                'payment_method' => 'Método Pago',
                                'receipt_number' => 'Número Recibo',
                                'notes' => 'Notas',
                            ])
                            ->columns(1),
                    ])
                    ->modalHeading('Exportar transacciones')
                    ->modalSubmitActionLabel('Descargar CSV')
                    ->action(function (array $data, $livewire): StreamedResponse {
                        $selectedOptionalColumns = collect($data['optional_columns'] ?? [])
                            ->filter(fn (mixed $column): bool => is_string($column) && filled($column))
                            ->values()
                            ->all();

                        $headers = [
                            'Fecha',
                            'Tipo',
                            'Importe',
                            'Origen',
                            'Descripción',
                        ];

                        foreach ($selectedOptionalColumns as $column) {
                            $headers[] = match ($column) {
                                'payment_method' => 'Método Pago',
                                'receipt_number' => 'Número Recibo',
                                'notes' => 'Notas',
                                default => $column,
                            };
                        }

                        $query = $livewire->getTableQueryForExport();

                        $transactions = $query->get();

                        return response()->streamDownload(function () use ($headers, $transactions, $selectedOptionalColumns): void {
                            $stream = fopen('php://output', 'w');

                            if ($stream === false) {
                                return;
                            }

                            // UTF-8 BOM for Excel compatibility with accents.
                            fwrite($stream, "\xEF\xBB\xBF");

                            fputcsv($stream, $headers, ';', '"', '');

                            /** @var Transaction $transaction */
                            foreach ($transactions as $transaction) {
                                $row = [
                                    $transaction->date?->format('d/m/Y'),
                                    $transaction->type?->value,
                                    number_format((float) $transaction->amount, 2, ',', '.'),
                                    $transaction->sourceLabel(),
                                    $transaction->description,
                                ];

                                foreach ($selectedOptionalColumns as $column) {
                                    $row[] = match ($column) {
                                        'payment_method' => $transaction->payment_method,
                                        'receipt_number' => $transaction->receipt_number,
                                        'notes' => $transaction->notes,
                                        default => null,
                                    };
                                }

                                fputcsv($stream, $row, ';', '"', '');
                            }

                            foreach ([
                                'TOTAL INGRESOS' => $transactions->where('type', TransactionType::Ingreso)->sum('amount'),
                                'TOTAL GASTOS' => $transactions->where('type', TransactionType::Gasto)->sum('amount'),
                                'SALDO NETO' => $transactions->sum(fn (Transaction $record): float => (float) $record->amount * ($record->type === TransactionType::Ingreso ? 1 : -1)),
                            ] as $label => $total) {
                                fputcsv($stream, ['', $label, number_format($total, 2, ',', '.'), '', '', ...array_fill(0, count($selectedOptionalColumns), '')], ';', '"', '');
                            }
                            fclose($stream);
                        }, 'transacciones_export_'.now()->format('Ymd_His').'.csv', [
                            'Content-Type' => 'text/csv; charset=utf-8',
                        ]);
                    }),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->root()
                ->with('childTransactions')
            )
            ->defaultSort('date', direction: 'desc')
            ->columns([
                TextColumn::make('date')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('type')
                    ->label('Tipo')
                    ->badge()
                    ->color(fn (TransactionType $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('amount')
                    ->label('Importe')
                    ->money('EUR', locale: 'es_ES')
                    ->summarize([
                        Sum::make()->label('Ingresos')->query(fn (QueryBuilder $query) => $query->where('type', TransactionType::Ingreso->value))->money('EUR', locale: 'es_ES'),
                        Sum::make()->label('Gastos')->query(fn (QueryBuilder $query) => $query->where('type', TransactionType::Gasto->value))->money('EUR', locale: 'es_ES'),
                        Summarizer::make()->label('Saldo neto')->using(fn (QueryBuilder $query): float => (float) $query
                            ->select([])->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount WHEN type = ? THEN -amount ELSE 0 END), 0) as aggregate', [TransactionType::Ingreso->value, TransactionType::Gasto->value])->value('aggregate'))->money('EUR', locale: 'es_ES'),
                    ])
                    ->sortable(),
                TextColumn::make('source_label')
                    ->label('Origen')
                    ->state(fn (Transaction $record): string => $record->sourceLabel())
                    ->badge(),
                TextColumn::make('description')
                    ->label('Descripción')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('child_breakdown')
                    ->label('Desglose')
                    ->state(fn (Transaction $record): array => $record->childTransactions
                        ->map(fn (Transaction $child): string => $child->sourceLabel().' · '.number_format((float) $child->amount, 2, ',', '.').' EUR')
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('—'),
                TextColumn::make('payment_method')
                    ->label('Método')
                    ->toggleable(),
                TextColumn::make('receipt_number')
                    ->label('Recibo')
                    ->searchable()
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('origen')
                    ->label('Origen y detalle')
                    ->schema([
                        Select::make('group')->label('Origen')->options([
                            'all' => 'Todos', 'manual' => 'Manual', 'cuotas' => 'Cuotas',
                            'evento' => 'Evento', 'venta_especial' => 'Venta especial',
                        ])->default('all')->selectablePlaceholder(false)->live()
                            ->afterStateUpdated(function (Set $set): void {
                                foreach (['quota_type_id', 'period', 'event_id', 'kind'] as $field) {
                                    $set($field, null);
                                }
                            }),
                        Select::make('quota_type_id')->label('Tipo de cuota')->searchable()->live()
                            ->visible(fn (Get $get): bool => $get('group') === 'cuotas')
                            ->options(fn (): array => QuotaType::query()->whereHas('quotas.transactions')->orderBy('name')->pluck('name', 'id')->all())
                            ->afterStateUpdated(fn (Set $set) => $set('period', null)),
                        Select::make('period')->label('Periodo de cuota')->searchable()
                            ->visible(fn (Get $get): bool => $get('group') === 'cuotas')
                            ->options(fn (Get $get): array => TransactionFilters::periodOptions($get('quota_type_id'))),
                        Select::make('event_id')->label('Evento / venta especial')->searchable()
                            ->visible(fn (Get $get): bool => in_array($get('group'), ['evento', 'venta_especial'], true))
                            ->helperText('Solo se muestran eventos con movimientos contables registrados.')
                            ->options(fn (Get $get): array => Event::query()
                                ->where('event_type', $get('group') === 'venta_especial' ? EventType::Venta->value : EventType::Evento->value)
                                ->whereHas('registrations.transactions')->orderByDesc('start_date')->get()
                                ->mapWithKeys(fn (Event $event): array => [$event->id => ($event->event_code ?? 'SIN-CODIGO').' · '.$event->name])->all()),
                        Select::make('kind')->label('Contiene partida de')->options([
                            'base' => 'Base neta de bonificaciones', 'recargo' => 'Recargo',
                        ])->visible(fn (Get $get): bool => in_array($get('group'), ['evento', 'venta_especial'], true))
                            ->helperText('Incluye devoluciones. El importe mostrado sigue siendo el total del movimiento, no el de la partida.'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => TransactionFilters::origin($query, $data)),
                Filter::make('dates')->label('Fechas contables')->schema([
                    DatePicker::make('from')->label('Desde'),
                    DatePicker::make('until')->label('Hasta'),
                ])->query(fn (Builder $query, array $data): Builder => $query
                    ->when(filled($data['from'] ?? null), fn (Builder $q) => $q->whereDate('date', '>=', $data['from']))
                    ->when(filled($data['until'] ?? null), fn (Builder $q) => $q->whereDate('date', '<=', $data['until']))),
                SelectFilter::make('type')->label('Tipo de movimiento')->options([
                    TransactionType::Ingreso->value => 'Ingresos', TransactionType::Gasto->value => 'Gastos',
                ]),
                SelectFilter::make('payment_method')->label('Método de pago')->options(fn (): array => Transaction::query()->root()
                    ->whereNotNull('payment_method')->where('payment_method', '!=', '')->distinct()->orderBy('payment_method')->pluck('payment_method', 'payment_method')->all()),
            ])
            ->deferFilters(false)
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make()
                        ->label('Ver'),
                    EditAction::make()
                        ->label('Editar')
                        ->disabled(fn (Transaction $record): bool => $record->source_type !== TransactionSourceType::Manual),
                ]),
            ])
            ->emptyStateHeading('No hay transacciones registradas.');
    }
}
