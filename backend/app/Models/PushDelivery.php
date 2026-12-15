<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushDelivery extends Model
{
    use StoresUtcDates;

    protected $fillable = [
        'alert_window_id', 'push_subscription_id', 'status', 'attempts',
        'next_attempt_at', 'claimed_at', 'last_status_code', 'sent_at',
    ];

    protected $casts = [
        'next_attempt_at' => 'immutable_datetime',
        'claimed_at' => 'immutable_datetime',
        'sent_at' => 'immutable_datetime',
    ];

    public function alertWindow(): BelongsTo
    {
        return $this->belongsTo(PushAlertWindow::class, 'alert_window_id');
    }

    public function pushSubscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class);
    }
}
