<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeedbackReply extends Model
{
    protected $fillable = [
        'feedback_id',
        'user_id',
        'body',
    ];

    public function feedback()
    {
        return $this->belongsTo(Feedback::class);
    }

    public function getUserAttribute(): ?User
    {
        return User::find($this->user_id);
    }
}
