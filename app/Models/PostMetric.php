<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostMetric extends Model
{
    use HasFactory;

    protected $fillable = [
        'post_target_id',
        'views',
        'likes',
        'reposts',
        'comments',
        'subscribers_count',
        'collected_at',
    ];

    protected function casts(): array
    {
        return [
            'views' => 'integer',
            'likes' => 'integer',
            'reposts' => 'integer',
            'comments' => 'integer',
            'subscribers_count' => 'integer',
            'collected_at' => 'datetime',
        ];
    }

    public function postTarget(): BelongsTo
    {
        return $this->belongsTo(PostTarget::class);
    }
}
