<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicensePin extends Model
{
    protected $fillable = [
        'pin',
        'points',
        'amount',
        'currency',
        'status',
        'generated_by',
        'used_by',
        'used_at',
        'expires_at',
        'metadata'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'used_at' => 'datetime',
        'expires_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class, 'used_by');
    }

    public function consumptions()
    {
        return $this->hasMany(LicenseConsumption::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')
                  ->orWhere('expires_at', '>', now());
            });
    }

    public function isUsable(): bool
    {
        return $this->status === 'active' && 
               (!$this->expires_at || $this->expires_at > now()) &&
               $this->points > 0;
    }
}