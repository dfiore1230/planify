<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleRefund extends Model
{
    protected $fillable = [
        'sale_id',
        'amount',
        'currency',
        'source',
        'provider_reference',
        'refunded_at',
        'actor_id',
    ];

    protected $casts = [
        'amount' => 'decimal:3',
        'refunded_at' => 'datetime',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
