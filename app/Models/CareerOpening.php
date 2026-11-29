<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CareerOpening extends Model
{
    protected $fillable = [
        'opening_key',
        'type',
        'title',
        'category',
        'major',
        'location',
        'work_system',
        'education',
        'qualifications',
        'description',
        'benefits',
        'duration',
        'status',
    ];

    public function staffRegistrations(): HasMany
    {
        return $this->hasMany(StaffRegistration::class, 'job_id', 'opening_key');
    }

    public function internshipRegistrations(): HasMany
    {
        return $this->hasMany(InternshipRegistration::class, 'job_id', 'opening_key');
    }
}
