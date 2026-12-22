<?php

use App\Models\Association;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;

function localScheduledEvent(string $command): Event
{
    return collect(app(Schedule::class)->events())
        ->firstOrFail(fn (Event $event): bool =>
            str_contains($event->command ?? '', $command)
        );
}

function freezeScheduleTime(string $utc): void
{
    Date::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
}

afterEach(function (): void {
    Date::setTestNow();
});

it('programacion respeta la hora local', function (
    string $command,
    string $before,
    string $after
) {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    $event = localScheduledEvent($command);

    freezeScheduleTime($before);
    expect($event->filtersPass(app()))->toBeFalse();

    freezeScheduleTime($after);
    expect($event->filtersPass(app()))->toBeTrue();
})->with([
    'eventos' => [
        'events:update-statuses',
        '2027-01-01 23:45:00',
        '2027-01-02 00:00:00',
    ],
    'bajas' => [
        'members:apply-overdue-baja',
        '2027-01-02 00:45:00',
        '2027-01-02 01:00:00',
    ],
]);

it('programacion reintenta fallos y evita repetir exitos', function (
    string $command
) {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    $event = localScheduledEvent($command);

    freezeScheduleTime('2027-01-02 08:00:00');

    expect($event->filtersPass(app()))->toBeTrue();

    $event->finish(app(), 1);

    expect($event->filtersPass(app()))->toBeTrue();

    $event->finish(app(), 0);

    expect($event->filtersPass(app()))->toBeFalse();

    freezeScheduleTime('2027-01-03 08:00:00');

    expect($event->filtersPass(app()))->toBeTrue();
})->with([
    'events:update-statuses',
    'members:apply-overdue-baja',
]);

it('programacion recupera la hora omitida en primavera', function () {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    $event = localScheduledEvent('members:apply-overdue-baja');

    freezeScheduleTime('2027-03-28 00:45:00');
    expect($event->filtersPass(app()))->toBeFalse();

    freezeScheduleTime('2027-03-28 01:00:00');
    expect($event->filtersPass(app()))->toBeTrue();

    $event->finish(app(), 0);

    expect($event->filtersPass(app()))->toBeFalse();
});

it('programacion no repite la hora duplicada en otono', function () {
    Association::factory()->create([
        'timezone' => 'Europe/Madrid',
    ]);

    $event = localScheduledEvent('members:apply-overdue-baja');

    freezeScheduleTime('2027-10-31 00:00:00');
    expect($event->filtersPass(app()))->toBeTrue();

    $event->finish(app(), 0);

    freezeScheduleTime('2027-10-31 01:00:00');
    expect($event->filtersPass(app()))->toBeFalse();
});
