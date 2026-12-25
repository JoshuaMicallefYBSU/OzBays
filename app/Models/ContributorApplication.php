<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContributorApplication extends Model
{
    protected $fillable = [
        'user_id',
        'division',
        'description',
        'experience',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function getUserAttribute(): ?User
    {
        return User::find($this->user_id);
    }

    public function getReviewerAttribute(): ?User
    {
        return User::find($this->reviewed_by);
    }
}
