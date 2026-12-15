<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** @implements CastsAttributes<string, string|DateTimeInterface> */
final class JstWallTime implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        // オフセットなしの文字列は最初から JST。オフセット付きなら同じ瞬間の JST に変換する。
        return CarbonImmutable::parse($value, 'Asia/Tokyo')
            ->setTimezone('Asia/Tokyo')
            ->format($key === 'due_on' ? 'Y-m-d' : 'Y-m-d H:i:s');
    }
}
