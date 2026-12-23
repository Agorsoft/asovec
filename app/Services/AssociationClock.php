<?php

namespace App\Services;

use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final class AssociationClock
{
    public static function timezone(): string
    {
        $timezone = DB::table('associations')
            ->orderBy('id')
            ->value('timezone')
            ?? config('app.association_timezone', 'UTC');

        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new UnexpectedValueException(
                'La zona horaria de la asociación no es válida.'
            );
        }

        return $timezone;
    }

    public static function now(): CarbonInterface
    {
        return Date::now(self::timezone());
    }

    public static function today(): string
    {
        return self::now()->toDateString();
    }

    public static function localDateTime(): string
    {
        return self::now()->toDateTimeString();
    }

    public static function year(): int
    {
        return self::now()->year;
    }
}
