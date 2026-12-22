<?php

use App\Enums\MemberStatus;
use App\Enums\MemberType;
use App\Enums\QuotaStatus;
use App\Models\Association;
use App\Models\Member;
use App\Services\WebRestoreGate;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\AssociationClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


Artisan::command('members:sync-last-number', function () {
    return WebRestoreGate::writer(function () {
        $this->comment(
            'Sincronizando el contador de socios...'
        );

        Association::syncLastMemberNumber();

        $association = Association::query()->first();

        $this->info(
            'Association.last_member_number='.
            ($association?->last_member_number ?? 0)
        );
    });
})->purpose('Sincroniza last_member_number con el máximo member_number existente');

Artisan::command('members:apply-overdue-baja', function () {
    return WebRestoreGate::writer(function () {
        $today = AssociationClock::today();

        $members = Member::query()
            ->where('member_type', MemberType::Socio->value)
            ->where('status', MemberStatus::Pendiente->value)
            ->whereHas('quotas', function ($query) use ($today): void {
                $query
                    ->whereNotIn('status', [QuotaStatus::Pagada->value, QuotaStatus::Cancelada->value])
                    ->whereDate('due_date', '<', $today);
            })
            ->get();

        $count = 0;

        foreach ($members as $member) {
            if ($member->applyOverdueBaja($today)) {
                $count++;
            }
        }

        $this->info("Dados de baja por cuota vencida: {$count} socio(s).");
    });
})->purpose('Da de baja a los socios Pendientes que han superado la fecha límite de su cuota');


$scheduleLocalDaily = function (
    string $command,
    string $time
): void {
    $completedKey = null;

    Schedule::command($command)
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->when(function () use (
            $command,
            $time,
            &$completedKey
        ): bool {
            if (
                WebRestoreGate::active()
                || ! Schema::hasColumn('associations', 'timezone')
            ) {
                return false;
            }

            $localNow = AssociationClock::now();

            if ($localNow->format('H:i') < $time) {
                return false;
            }

            $completedKey = 'local_daily_' . hash(
                'sha256',
                $command . '|' .
                $localNow->getTimezone()->getName() . '|' .
                $localNow->toDateString()
            );

            return ! Cache::has($completedKey);
        })
        ->onSuccess(function () use (&$completedKey): void {
            if ($completedKey !== null) {
                Cache::put(
                    $completedKey,
                    true,
                    now()->addDays(3)
                );
            }
        });
};

$scheduleLocalDaily('events:update-statuses', '01:00');

$scheduleLocalDaily('members:apply-overdue-baja', '02:00');
