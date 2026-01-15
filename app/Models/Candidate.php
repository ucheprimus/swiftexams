<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Candidate extends Model
{
    protected $fillable = [
        'institution_id',
        'name',
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'class',
        'password',
        'is_active', // Add this field to track active status
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'is_active' => 'boolean', // Add this cast
    ];

    protected $hidden = [
        'password',
    ];

    protected $visible = [
        'id', 'institution_id', 'name', 'email', 'phone', 'gender', 
        'date_of_birth', 'class', 'is_active', 'created_at', 'updated_at'
    ];

    // Default value for is_active
    protected $attributes = [
        'is_active' => true,
    ];

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    // Active scope
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForInstitution($query, $institutionId)
    {
        return $query->where('institution_id', $institutionId);
    }

    public function scopeForClass($query, $class)
    {
        return $query->where('class', $class);
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($candidate) {
            // Generate password if not provided
            if (empty($candidate->password)) {
                $candidate->password = self::generatePassword();
            }
            
            // Store password in uppercase for consistency
            $candidate->password = strtoupper($candidate->password);
            
            // Set default active status
            if (!isset($candidate->is_active)) {
                $candidate->is_active = true;
            }
        });

        static::updating(function ($candidate) {
            // Ensure password is always uppercase when updating
            if ($candidate->isDirty('password')) {
                $candidate->password = strtoupper($candidate->password);
            }
        });
    }

    /**
     * Generate a 6-character alphanumeric password
     */
    public static function generatePassword(): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $password = '';
        
        for ($i = 0; $i < 6; $i++) {
            $password .= $chars[rand(0, strlen($chars) - 1)];
        }
        
        return $password;
    }

    /**
     * Check if provided password matches (case-insensitive)
     */
    public function checkPassword($inputPassword): bool
    {
        return strtoupper($inputPassword) === strtoupper($this->password);
    }

    /**
     * Get the password in uppercase format for display
     */
    public function getDisplayPasswordAttribute(): string
    {
        return strtoupper($this->password);
    }

    /**
     * Accessor to show password when needed
     */
    public function withPassword()
    {
        $this->makeVisible(['password']);
        return $this;
    }
}