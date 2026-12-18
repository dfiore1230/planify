<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationSubscription extends Model
{
    use HasFactory;

    protected $fillable = [
        'role_id',
        'provider',
        'provider_customer_id',
        'provider_subscription_id',
        'status',
        'plan_key',
        'billing_term',
        'current_period_end',
        'grace_ends_at',
        'canceled_at',
        'metadata',
    ];

    protected $casts = [
        'current_period_end' => 'datetime',
        'grace_ends_at' => 'datetime',
        'canceled_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
