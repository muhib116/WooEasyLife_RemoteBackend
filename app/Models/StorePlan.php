<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StorePlan extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        // Nullable limits stay null (unlimited). An integer cast would turn null into 0.
        'grace_days' => 'integer',
        'custom_domain' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function cap(string $column): ?int
    {
        $value = $this->getAttribute($column);

        return $value === null || $value === '' ? null : (int) $value;
    }

    public function stores(): HasMany
    {
        return $this->hasMany(PlatformStore::class);
    }
}
