<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Candidate extends Model
{
    protected $fillable = [
        'institution_id',
        'name',
        'registration_number', // ADD THIS
        'email',
        'phone',
        'gender',
        'date_of_birth',
        'class',
        'password',
        'is_active',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'is_active' => 'boolean',
    ];

    protected $hidden = [
        'password',
    ];

    protected $visible = [
        'id', 'institution_id', 'name', 'registration_number', // ADD THIS
        'email', 'phone', 'gender', 'date_of_birth', 'class', 
        'is_active', 'created_at', 'updated_at'
    ];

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
            // Generate registration number if not provided
            if (empty($candidate->registration_number)) {
                $candidate->registration_number = self::generateRegistrationNumber($candidate->institution);
            }
            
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
     * Generate a registration number
     */
    public static function generateRegistrationNumber($institution = null): string
    {
        // Format: STU-{timestamp}-{random}
        $timestamp = time();
        $random = strtoupper(substr(md5(uniqid()), 0, 4));
        
        $institutionCode = $institution?->code ?? 'STU';
        $registrationNumber = $institutionCode . '-' . $timestamp . '-' . $random;
        
        // Ensure uniqueness
        $counter = 1;
        $baseNumber = $registrationNumber;
        while (self::where('registration_number', $registrationNumber)->exists()) {
            $registrationNumber = $baseNumber . '-' . $counter;
            $counter++;
        }
        
        return $registrationNumber;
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
     * Check if provided credential matches (registration number or password)
     */
    public function checkCredential($input): bool
    {
        $inputUpper = strtoupper($input);
        
        // Check registration number (exact match)
        if (strtoupper($this->registration_number) === $inputUpper) {
            return true;
        }
        
        // Check password (exact match)
        if (strtoupper($this->password) === $inputUpper) {
            return true;
        }
        
        return false;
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

    /**
     * Get candidate by registration number
     */
    public static function findByRegistrationNumber($registrationNumber)
    {
        return self::where('registration_number', $registrationNumber)
            ->orWhere('registration_number', strtoupper($registrationNumber))
            ->first();
    }
}