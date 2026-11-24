<?php

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class Zone extends Model
{
    public const ORCHID_CULTIVATION_TYPE = 'cultivation_type';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['shade_percentage' => 'integer'];
    }
}
