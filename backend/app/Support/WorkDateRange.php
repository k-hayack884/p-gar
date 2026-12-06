<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class WorkDateRange
{
    private const PAST_DAYS = 30;

    private const FUTURE_MINUTES = 5;

    public static function validate(string $value, string $field): void
    {
        $date = Carbon::parse($value, JapanTime::TIMEZONE)->setTimezone(JapanTime::TIMEZONE);
        $now = Carbon::now(JapanTime::TIMEZONE);
        if ($date->lt($now->copy()->subDays(self::PAST_DAYS)) || $date->gt($now->copy()->addMinutes(self::FUTURE_MINUTES))) {
            throw ValidationException::withMessages([$field => '実施日時は現在の30日前から5分後までの範囲で指定してください。']);
        }
    }
}
