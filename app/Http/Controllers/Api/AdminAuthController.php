<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminLoginRequest;
use App\Http\Requests\AdminRegisterRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AdminAuthController extends Controller
{
    /**
     * Create another administrator. Only callable by an authenticated admin
     * (the first admin is created with `php artisan beautyflow:create-admin`).
     */
    public function register(AdminRegisterRequest $request)
    {
        $user = User::create([
            'name' => $request->name,
            'email' => strtolower($request->email),
            'password' => Hash::make($request->password),
            'user_type' => User::TYPE_ADMIN,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return response()->json([
            'success' => true,
            'message' => 'Administrator account created',
            'user' => $this->present($user),
        ], 201);
    }

    public function login(AdminLoginRequest $request)
    {
        $user = User::where('email', strtolower($request->email))->where('user_type', User::TYPE_ADMIN)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['success' => false, 'message' => 'Invalid credentials'], 401);
        }

        $token = $user->createToken('admin-token', ['role:admin'])->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Login successful',
            'token' => $token,
            'user' => $this->present($user),
        ]);
    }

    public function profile(Request $request)
    {
        return response()->json(['success' => true, 'user' => $this->present($request->user())]);
    }

    public function checkAuth(Request $request)
    {
        return response()->json(['success' => true, 'authenticated' => true, 'user' => $this->present($request->user())]);
    }

    public function admins()
    {
        return response()->json([
            'success' => true,
            'data' => User::admins()->orderBy('name')->get()->map(fn ($u) => $this->present($u) + ['created_at' => $u->created_at]),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['success' => true, 'message' => 'Logged out successfully']);
    }

    private function present(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'user_type' => $user->user_type];
    }
}
