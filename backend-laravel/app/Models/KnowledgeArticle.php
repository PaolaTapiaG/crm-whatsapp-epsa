<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KnowledgeArticle extends Model
{
    protected $fillable = ['title', 'answer', 'keywords', 'published', 'valid_from', 'valid_until', 'source'];

    protected $casts = ['published' => 'boolean', 'valid_from' => 'datetime', 'valid_until' => 'datetime'];

    public function scopeAvailable($query)
    {
        return $query->where('published', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()));
    }
}
