<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlatformStore extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'blog_id' => 'integer',
        'orders_count' => 'integer',
        'fraud_count' => 'integer',
        'product_count' => 'integer',
        'staff_count' => 'integer',
        'grace_started_at' => 'datetime',
        'provisioned_at' => 'datetime',
        'provision_result' => 'array',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(StorePlan::class, 'store_plan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function accessToken(): BelongsTo
    {
        return $this->belongsTo(AccessToken::class, 'access_token_id');
    }

    public function ssoTokens(): HasMany
    {
        return $this->hasMany(StoreSsoToken::class);
    }
}
