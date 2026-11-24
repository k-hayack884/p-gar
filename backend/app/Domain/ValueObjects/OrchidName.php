<?php

namespace App\Domain\ValueObjects;

final class OrchidName
{
    public static function normalize(string $name): string
    {
        $words = trim((string) preg_replace('/[\s.]+/u', ' ', mb_strtolower($name)));

        return (string) preg_replace('/^den(?= )/', 'dendrobium', $words);
    }
}
