<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicenseConsumption extends Model
{
    protected $fillable = [
        'institution_id',
        'license_pin_id',
        'transaction_type',
        'points',
        'balance_before',
        'balance_after',
        'reference',
        'description',
        'metadata'
    ];

    protected $casts = [
        'metadata' => 'array',
    ];

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function licensePin(): BelongsTo
    {
        return $this->belongsTo(LicensePin::class);
    }
}