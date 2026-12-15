<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PostTarget extends Model
{
    use HasFactory;

    protected $fillable = [
        'post_id',
        'channel_id',
        'status',
        'adapted_body',
        'external_post_id',
        'external_url',
        'idempotency_key',
        'attempts',
        'last_error',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function metrics(): HasMany
    {
        return $this->hasMany(PostMetric::class);
    }

    public function latestMetric(): HasOne
    {
        return $this->hasOne(PostMetric::class)->latestOfMany('collected_at');
    }
}
