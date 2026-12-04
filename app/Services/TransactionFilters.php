<?php

namespace App\Services;

use App\Enums\EventType;
use App\Enums\TransactionSourceType as Source;
use App\Models\Quota;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Builder;

class TransactionFilters
{
    public static function periodOptions(mixed $typeId): array
    {
        return Quota::query()->whereHas('transactions')
            ->when(filled($typeId), fn (Builder $query) => $query->where('quota_type_id', $typeId))
            ->whereNotNull('period_start')->whereNotNull('period_end')
            ->select(['period_start', 'period_end'])->distinct()->orderByDesc('period_start')->get()
            ->mapWithKeys(fn (Quota $quota): array => [
                $quota->period_start->format('Y-m-d').'|'.$quota->period_end->format('Y-m-d') =>
                    $quota->period_start->format('d/m/Y').' – '.$quota->period_end->format('d/m/Y'),
            ])->all();
    }

    public static function origin(Builder $query, array $data): Builder
    {
        $group = $data['group'] ?? 'all';
        if ($group === 'manual') {
            return $query->where('source_type', Source::Manual->value);
        }
        if ($group === 'cuotas') {
            return $query->whereHasMorph('reference', [Quota::class], function (Builder $quota) use ($data): Builder {
                if (filled($data['quota_type_id'] ?? null)) {
                    $quota->where('quota_type_id', (int) $data['quota_type_id']);
                }
                if (filled($data['period'] ?? null)) {
                    $period = explode('|', (string) $data['period']);
                    if (count($period) !== 2 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $period[0]) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $period[1])) {
                        return $quota->whereRaw('1 = 0');
                    }
                    $quota->whereDate('period_start', $period[0])->whereDate('period_end', $period[1]);
                }
                return $quota;
            });
        }
        if (! in_array($group, ['evento', 'venta_especial'], true)) {
            return $query;
        }
        $eventType = $group === 'evento' ? EventType::Evento : EventType::Venta;
        $query->whereHasMorph('reference', [Registration::class], fn (Builder $registration): Builder => $registration
            ->when(filled($data['event_id'] ?? null), fn (Builder $q) => $q->where('event_id', (int) $data['event_id']))
            ->whereHas('event', fn (Builder $event): Builder => $event->where('event_type', $eventType->value)));

        $sources = match ($data['kind'] ?? null) {
            'base' => [Source::BaseEspecial, Source::BaseInscripcionEvento, Source::ReembolsoEspecial, Source::ReembolsoInscripcionEvento],
            'recargo' => [Source::RecargoEspecial, Source::RecargoEvento, Source::ReembolsoRecargoEspecial, Source::ReembolsoRecargoEvento],
            default => [],
        };
        if ($sources !== []) {
            // Match the actual child breakdown. A refund parent can share the base refund source.
            $values = array_map(fn (Source $source): string => $source->value, $sources);
            $query->where(function (Builder $q) use ($values): void {
                $q->whereHas('childTransactions', fn (Builder $child) => $child->whereIn('source_type', $values))
                    ->orWhere(fn (Builder $legacy) => $legacy->whereDoesntHave('childTransactions')->whereIn('source_type', $values));
            });
        }
        return $query;
    }
}
