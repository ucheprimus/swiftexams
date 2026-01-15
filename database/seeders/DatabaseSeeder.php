<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Institution;
use Spatie\Permission\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Create roles
        $superAdminRole = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'api']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $examinerRole = Role::firstOrCreate(['name' => 'examiner', 'guard_name' => 'api']);
        $studentRole = Role::firstOrCreate(['name' => 'student', 'guard_name' => 'api']);
        
        // Create Super Admin
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'superadmin@swiftexamz.com',
            'password' => Hash::make('password'),
            'is_super_admin' => true,
        ]);
        $superAdmin->assignRole($superAdminRole);
        
        // Create demo institution
        $demoInstitution = Institution::create([
            'name' => 'Demo University',
            'code' => 'DEMO001',
            'contact_email' => 'admin@demouniversity.edu',
            'contact_phone' => '+1234567890',
            'address' => '123 Education Street, Knowledge City',
            'license_balance' => 500,
            'is_active' => true,
        ]);
        
        // Create institution admin
        $institutionAdmin = User::create([
            'name' => 'Institution Admin',
            'email' => 'admin@demouniversity.edu',
            'password' => Hash::make('password'),
            'institution_id' => $demoInstitution->id,
            'is_super_admin' => false,
        ]);
        $institutionAdmin->assignRole($adminRole);
        
        // Generate some demo license pins
        $licenseService = new \App\Services\LicenseService();
        $licenseService->generateLicensePins(10, 100, 50.00);
        $licenseService->generateLicensePins(5, 500, 200.00);
        
        $this->command->info('Database seeded successfully!');
        $this->command->info('Super Admin: superadmin@swiftexamz.com / password');
        $this->command->info('Institution Admin: admin@demouniversity.edu / password');
    }
}