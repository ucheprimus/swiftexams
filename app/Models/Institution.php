<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Institution extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'domain',
        'contact_email',
        'contact_phone',
        'address',
        'logo',
        'license_balance',
        'is_active',
        'settings',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'license_balance' => 'integer',
        'settings' => 'array',
    ];

    // Relationships
    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function licenseConsumptions()
    {
        return $this->hasMany(LicenseConsumption::class);
    }

    // Methods
    public function hasSufficientLicense($points)
    {
        return $this->license_balance >= $points;
    }

    public function consumeLicense($points, $reference, $description = null, $metadata = null)
    {
        if (!$this->hasSufficientLicense($points)) {
            throw new \Exception('Insufficient license balance');
        }

        $balance_before = $this->license_balance;
        $this->license_balance -= $points;
        $this->save();

        // Record consumption
        LicenseConsumption::create([
            'institution_id' => $this->id,
            'transaction_type' => 'exam',
            'points' => $points,
            'balance_before' => $balance_before,
            'balance_after' => $this->license_balance,
            'reference' => $reference,
            'description' => $description,
            'metadata' => $metadata,
        ]);

        return true;
    }


    // app/Models/Institution.php (add methods)
public function licensePins()
{
    return $this->hasMany(LicensePin::class, 'used_by');
}

public function candidates()
{
    return $this->hasMany(Candidate::class);
}

public function activeLicensePins()
{
    return $this->licensePins()->active();
}






    public function exams()
    {
        return $this->hasMany(Exam::class);
    }



    public function examAssignments()
    {
        return $this->hasMany(ExamAssignment::class);
    }
}