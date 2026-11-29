<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ApplicationTrackingEvent extends Model
{
    protected $table = 'career_application_tracking_events';

    protected $fillable = [
        'application_type',
        'application_id',
        'event_type',
        'from_status',
        'to_status',
        'interview_at',
        'interview_information',
        'attendance',
        'attendance_reason',
        'actor_id',
    ];

    protected function casts(): array
    {
        return [
            'interview_at' => 'datetime',
        ];
    }

    public function application(): MorphTo
    {
        return $this->morphTo();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
