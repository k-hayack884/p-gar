<?php

namespace App\Models;

trait StoresUtcDates
{
    // immutable_datetime の標準の書き込みは入力のタイムゾーンのまま書式化する。
    public function fromDateTime($value)
    {
        return empty($value) ? $value : $this->asDateTime($value)->toImmutable()->utc()->format($this->getDateFormat());
    }
}
