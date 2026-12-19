<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreSsoToken extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'blog_id' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(PlatformStore::class, 'platform_store_id');
    }
}
