<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class NewsArticle extends Model
{
    protected $fillable = [
        'subject',
        'excerpt',
        'body',
        'image',
        'user_id',
    ];

    public function getUserAttribute(): ?User
    {
        return User::find($this->user_id);
    }

    public function getExcerptAttribute(?string $value): string
    {
        if (!empty($value)) {
            return $value;
        }

        return Str::limit(strip_tags($this->body), 140);
    }

    public function getAuthorAttribute(): string
    {
        if (!$this->user) {
            return 'Unknown';
        }

        return $this->user->fullName('F') . ', ' . $this->user->highestRole()->name;
    }

    public function getImageUrlAttribute(): string
    {
        if (!$this->image) {
            return asset('brand/ozbays-logo-on-dark.png');
        }

        return asset('storage/' . $this->image);
    }

    public function getHasCustomImageAttribute(): bool
    {
        return !empty($this->image);
    }
}
