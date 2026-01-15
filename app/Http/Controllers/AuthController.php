<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    // REMOVED: No constructor needed, CSRF will be handled properly
    // public function __construct()
    // {
    //     // Exempt login and register from CSRF verification
    //     $this->middleware('auth:sanctum')->except(['login', 'register']);
    // }

    /**
     * Register a new institution admin
     */
    public function register(Request $request)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'institution_name' => ['required', 'string', 'max:255'],
            'institution_code' => ['required', 'string', 'max:50', 'unique:institutions,code'],
            'contact_email' => ['required', 'email'],
            'contact_phone' => ['nullable', 'string'],
        ]);

        // Create institution
        $institution = \App\Models\Institution::create([
            'name' => $request->institution_name,
            'code' => $request->institution_code,
            'contact_email' => $request->contact_email,
            'contact_phone' => $request->contact_phone,
            'license_balance' => 0,
            'is_active' => true,
        ]);

        // Create admin user
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'institution_id' => $institution->id,
            'is_super_admin' => false,
        ]);

        // Assign admin role
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $user->assignRole($adminRole);

        // Generate token
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'institution' => $institution,
            'access_token' => $token,
            'token_type' => 'Bearer',
        ], 201);
    }

    /**
     * Login user
     */

    public function login(Request $request)
{
    $credentials = $request->validate([
        'email' => 'required|email',
        'password' => 'required'
    ]);

    if (!Auth::attempt($credentials)) {
        return response()->json([
            'success' => false,
            'message' => 'Invalid credentials'
        ], 401);
    }

    $user = Auth::user();
    $user->load('roles'); // Load Spatie roles
    
    $token = $user->createToken('auth-token')->plainTextToken;

    // Get role from Spatie
    $roleName = $user->roles->first()?->name ?? 'user';

    return response()->json([
        'success' => true,
        'message' => 'Login successful',
        'user' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $roleName, // ← Get from Spatie roles
            'is_super_admin' => (bool) $user->is_super_admin,
            'institution_id' => $user->institution_id,
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
        ],
        'token' => $token
    ]);
}
    /**
     * Logout user
     */
    public function logout(Request $request)
    {
// Even better
$request->user()->tokens()->delete(); // Delete all tokens
        return response()->json([
            'message' => 'Logged out successfully'
        ]);
    }

    /**
     * Get current user
     */
    public function me(Request $request)
    {
        $user = $request->user();
        $user->load(['institution', 'roles']);
        
        return response()->json([
            'user' => $user,
            'institution' => $user->institution,
            'permissions' => $user->getAllPermissions()->pluck('name'),
        ]);
    }
}