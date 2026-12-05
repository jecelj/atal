<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class EuronauticYacht extends CharterYacht
{
    protected static function booted(): void
    {
        static::addGlobalScope('euronautic', static fn (Builder $query) => $query->where('type', 'euronautic'));
        static::creating(static function (self $yacht): void {
            $yacht->type = 'euronautic';
        });
    }
}
