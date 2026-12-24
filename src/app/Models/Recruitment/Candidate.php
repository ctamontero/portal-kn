<?php

namespace App\Models\Recruitment;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** 2.45 · Candidato en proceso de selección. */
class Candidate extends Model
{
    protected $table = 'recruitment_candidates';

    protected $fillable = ['name', 'code', 'position', 'phone', 'email', 'notes', 'employee_id', 'created_by'];

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class, 'candidate_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
