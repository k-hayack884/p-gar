<?php

namespace App\Infrastructure\Weather;

use DateTimeImmutable;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

final class OpenMeteoClient
{
    public const TIMEZONE = 'Asia/Tokyo';

    private const VARIABLES = ['temperature_2m', 'precipitation', 'relative_humidity_2m', 'wind_gusts_10m'];

    /** @return list<array<string, string|int|float>> */
    public function forecast(string $latitude, string $longitude): array
    {
        $payload = Http::acceptJson()->timeout(10)->get('https://api.open-meteo.com/v1/forecast', [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'hourly' => implode(',', self::VARIABLES),
            'timezone' => self::TIMEZONE,
        ])->throw()->json();

        $hourly = $payload['hourly'] ?? null;
        $times = is_array($hourly) ? ($hourly['time'] ?? null) : null;
        if (! is_array($times) || ! array_is_list($times) || $times === []) {
            throw new UnexpectedValueException('Missing hourly forecast times.');
        }

        foreach (self::VARIABLES as $variable) {
            $values = $hourly[$variable] ?? null;
            if (! is_array($values) || ! array_is_list($values) || count($values) !== count($times)) {
                throw new UnexpectedValueException('Invalid hourly forecast series.');
            }
        }

        $rows = [];
        $previous = '';
        foreach ($times as $index => $value) {
            $time = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value) : false;
            if ($time === false || $time->format('Y-m-d\TH:i') !== $value || $value <= $previous) {
                throw new UnexpectedValueException('Invalid or unordered hourly forecast time.');
            }

            $row = ['time' => $value];
            foreach (self::VARIABLES as $variable) {
                $reading = $hourly[$variable][$index];
                if ((! is_int($reading) && ! is_float($reading)) || ! is_finite($reading)) {
                    throw new UnexpectedValueException('Invalid hourly forecast reading.');
                }
                $row[$variable] = $reading;
            }

            $rows[] = $row;
            $previous = $value;
        }

        return $rows;
    }
}
