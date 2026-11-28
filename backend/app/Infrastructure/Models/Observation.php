<?php

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

class Observation extends Model
{
    protected $guarded = [];

    protected $hidden = ['client_uuid'];
}
