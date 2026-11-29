<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class StaffRegistration extends Model
{
    protected $table = 'staff_registrations';

    protected $fillable = [
        'applicant_id',
        'reviewed_by',
        'full_name',
        'email',
        'birth_date',
        'date_of_birth',
        'gender',
        'address',
        'location',
        'phone',
        'education',
        'position',
        'document_path',
        'status',
        'reference',
        'job_id',
        'job_title',
        'company',
        'headline',
        'expected_salary',
        'availability',
        'portfolio_url',
        'summary',
        'privacy_consent_at',
        'experiences',
        'education_details',
        'skills',
        'cv_path',
        'documents',
        'interview_at',
        'interview_information',
        'interview_attendance',
        'interview_attendance_reason',
        'interview_confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'date_of_birth' => 'date',
            'privacy_consent_at' => 'datetime',
            'interview_at' => 'datetime',
            'interview_confirmed_at' => 'datetime',
            'experiences' => 'array',
            'education_details' => 'array',
            'skills' => 'array',
            'documents' => 'array',
        ];
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function careerOpening(): BelongsTo
    {
        return $this->belongsTo(CareerOpening::class, 'job_id', 'opening_key');
    }

    public function trackingEvents(): MorphMany
    {
        return $this->morphMany(ApplicationTrackingEvent::class, 'application');
    }
}
