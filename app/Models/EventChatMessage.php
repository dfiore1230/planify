<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventChatMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_id',
        'author_user_id',
        'body',
        'image_url',
        'deleted_at',
    ];

    protected $casts = [
        'event_id' => 'integer',
        'author_user_id' => 'integer',
        'deleted_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(EventChatReport::class, 'message_id');
    }
}
