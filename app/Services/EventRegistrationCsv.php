<?php

namespace App\Services;

use App\Enums\EventType;
use App\Enums\RegistrationType;
use App\Models\Event;
use App\Models\Registration;
use Collator;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EventRegistrationCsv
{
    public static function download(Event $event, Collection $registrations): StreamedResponse
    {
        // Keep the historical registration category, not the current member status.
        $collator = class_exists(Collator::class) ? new Collator('es_ES') : null;
        $compareNames = static fn (string $a, string $b): int => $collator?->compare($a, $b) ?: strcasecmp($a, $b);

        $registrations = $registrations->sort(static function (Registration $a, Registration $b) use ($compareNames): int {
            return (($a->registration_type !== RegistrationType::Socio) <=> ($b->registration_type !== RegistrationType::Socio))
                ?: $compareNames((string) $a->member?->last_name, (string) $b->member?->last_name)
                ?: $compareNames((string) $a->member?->first_name, (string) $b->member?->first_name)
                ?: ($a->registration_sequence <=> $b->registration_sequence)
                ?: ($a->id <=> $b->id);
        });

        return response()->streamDownload(function () use ($event, $registrations): void {
            $stream = fopen('php://output', 'w');

            if ($stream === false) {
                return;
            }

            // UTF-8 BOM for Excel compatibility with accents.
            fwrite($stream, "\xEF\xBB\xBF");

            fputcsv($stream, ['Evento', trim((string) $event->event_code.' - '.(string) $event->name)], ';', '"', '');
            fputcsv($stream, ['Tipo', (string) ($event->event_type?->value ?? '—')], ';', '"', '');
            fputcsv($stream, ['Fecha inicio', (string) ($event->start_date?->format('d/m/Y H:i') ?? '—')], ';', '"', '');
            fputcsv($stream, [], ';', '"', '');

            $isSale = $event->event_type === EventType::Venta;
            fputcsv($stream, [
                'Nº inscripción',
                'Participante',
                'Tipo',
                'Patrocinador',
                'Estado',
                ...($isSale ? ['Ud. socio', 'Ud. acompañante', 'Ud. no socio'] : []),
                'Base',
                'Recargo',
                'Bonificación',
                'Total',
                'Método pago',
                'Pagada',
                'Notas',
                ...($isSale ? [] : ['Invitación', 'Importe exento', 'Confirmación invitación']),
            ], ';', '"', '');

            /** @var Registration $registration */
            foreach ($registrations as $registration) {
                $registration->setRelation('event', $event);
                $base = (float) $registration->amount;
                $surcharge = (float) $registration->surcharge_amount;

                fputcsv($stream, [
                    $registration->registration_number,
                    $registration->member?->full_name_reversed,
                    $registration->registration_type?->value,
                    $registration->sponsorMember?->full_name_reversed,
                    $registration->status?->value,
                    ...($isSale ? array_values($registration->saleQuantities()) : []),
                    number_format($base, 2, ',', '.'),
                    number_format($surcharge, 2, ',', '.'),
                    number_format((float) $registration->discount_amount, 2, ',', '.'),
                    number_format((float) $registration->total_amount, 2, ',', '.'),
                    $registration->is_invitation ? 'Invitación (sin cobro)' : $registration->payment_method,
                    $registration->is_invitation ? null : $registration->paid_at?->format('d/m/Y H:i'),
                    $registration->notes,
                    ...($isSale ? [] : [
                        $registration->is_invitation ? 'Sí' : 'No',
                        number_format((float) $registration->invitation_amount, 2, ',', '.'),
                        $registration->is_invitation ? $registration->paid_at?->format('d/m/Y H:i') : null,
                    ]),
                ], ';', '"', '');
            }

            $units = [0, 0, 0];
            if ($isSale) {
                foreach ($registrations as $registration) {
                    foreach (array_values($registration->saleQuantities()) as $index => $quantity) {
                        $units[$index] += $quantity;
                    }
                }
            }

            fputcsv($stream, [
                'TOTALES', '', '', '', '',
                ...($isSale ? $units : []),
                ...array_map(fn (string $field): string => number_format($registrations->sum(fn (Registration $record): float => (float) $record->{$field}), 2, ',', '.'),
                    ['amount', 'surcharge_amount', 'discount_amount', 'total_amount']),
                '', '', '',
                ...($isSale ? [] : ['', number_format($registrations->sum(fn (Registration $record): float => (float) $record->invitation_amount), 2, ',', '.'), '']),
            ], ';', '"', '');

            fclose($stream);
        }, 'inscripciones_'.($event->event_code ?: 'evento').'_'.now()->format('Ymd_His').'.csv', [
            'Content-Type' => 'text/csv; charset=utf-8',
        ]);
    }
}
