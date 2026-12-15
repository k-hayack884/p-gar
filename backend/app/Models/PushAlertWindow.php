<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PushAlertWindow extends Model
{
    // 予報の日時は JST の文字列で扱い、アプリ既定の UTC で再解釈しない。
    protected $fillable = [
        'user_id', 'site_id', 'kind', 'level', 'window_start', 'window_end', 'due_on',
        'notify_after', 'deliver_after', 'notified_at', 'decision_source', 'rule_version',
        'model_version', 'prompt_version', 'evidence_refs', 'reason_codes', 'note',
    ];

    protected $casts = [
        'window_start' => JstWallTime::class,
        'window_end' => JstWallTime::class,
        'notify_after' => JstWallTime::class,
        'deliver_after' => JstWallTime::class,
        'notified_at' => JstWallTime::class,
        'due_on' => JstWallTime::class,
        'evidence_refs' => 'array',
        'reason_codes' => 'array',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(PushDelivery::class, 'alert_window_id');
    }
}
