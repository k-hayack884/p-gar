<?php

namespace App\Infrastructure\Models;

use App\Domain\ValueObjects\OrchidPlant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/** @property Carbon $created_at */
class Plant extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    /** @return Builder<static> */
    public static function orchidQuery(): Builder
    {
        $query = self::query();
        $query->whereIn('category', [...OrchidPlant::CATEGORIES, OrchidPlant::UNIDENTIFIED]);

        return $query;
    }

    protected function casts(): array
    {
        return [
            'mixed_media' => 'array',
            'aliases' => 'array',
        ];
    }
}
