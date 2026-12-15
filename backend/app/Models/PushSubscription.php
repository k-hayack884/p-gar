<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PushSubscription extends Model
{
    use StoresUtcDates;

    protected $fillable = [
        'user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'active',
        'deactivated_at', 'deactivation_reason', 'vapid_key_fingerprint',
        'last_success_at', 'last_failure_at', 'last_status_code', 'consecutive_failures',
    ];

    protected $hidden = ['endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $casts = [
        'active' => 'boolean',
        'deactivated_at' => 'immutable_datetime',
        'last_success_at' => 'immutable_datetime',
        'last_failure_at' => 'immutable_datetime',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(PushDelivery::class);
    }
}
