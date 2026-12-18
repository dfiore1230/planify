<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventChatReport extends Model
{
    use HasFactory;

    protected $fillable = [
        'message_id',
        'reporter_user_id',
        'reason',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(EventChatMessage::class, 'message_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }
}
