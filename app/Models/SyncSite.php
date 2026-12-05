<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SyncSite extends Model
{
    protected $fillable = [
        'name',
        'url',
        'api_key',
        'default_language',
        'supported_languages',
        'sync_new_yachts',
        'sync_used_yachts',
        'sync_charter_yachts',
        'sync_euronautic_yachts',
        'sync_all_brands',
        'brand_restrictions',
        'is_active',
        'order',
        'last_synced_at',
        'last_sync_result',
        'last_config_hash',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'supported_languages' => 'array',
        'sync_new_yachts' => 'boolean',
        'sync_used_yachts' => 'boolean',
        'sync_charter_yachts' => 'boolean',
        'sync_euronautic_yachts' => 'boolean',
        'sync_all_brands' => 'boolean',
        'brand_restrictions' => 'array',
        'last_synced_at' => 'datetime',
        'last_sync_result' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('order');
    }
    public function syncStatuses()
    {
        return $this->hasMany(\App\Models\SyncStatus::class);
    }

    public function usedYachts(): BelongsToMany
    {
        return $this->belongsToMany(UsedYacht::class, 'used_yacht_sync_site')
            ->withTimestamps();
    }
}
