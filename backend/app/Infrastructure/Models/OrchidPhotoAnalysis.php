<?php

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class OrchidPhotoAnalysis extends Model
{
    protected $hidden = ['original_response'];

    protected $fillable = ['photo_id', 'findings', 'original_response', 'correction', 'failure_reason'];

    protected $casts = ['findings' => 'array', 'correction' => 'array'];

    public function effectiveFindings(): array
    {
        return array_replace($this->getAttribute('findings') ?? [], $this->getAttribute('correction') ?? []);
    }
}
