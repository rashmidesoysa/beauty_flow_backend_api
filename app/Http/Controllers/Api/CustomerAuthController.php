<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerLoginRequest;
use App\Http\Requests\CustomerRegisterRequest;
use App\Models\Customer;
use App\Models\User;
use App\Notifications\VerifyCustomerEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CustomerAuthController extends Controller
{
    public function register(CustomerRegisterRequest $request)
    {
        $user = DB::transaction(function () use ($request) {
            $user = User::create([
                'name' => trim($request->fname.' '.$request->lname),
                'email' => strtolower($request->email),
                'password' => Hash::make($request->password),
                'user_type' => User::TYPE_CUSTOMER,
            ]);

            Customer::create([
                'user_id' => $user->id,
                'cus_code' => $this->generateCustomerCode(),
                'fname' => $request->fname,
                'lname' => $request->lname,
                'email' => strtolower($request->email),
                'phone' => $request->phone,
                'address' => $request->address,
                'city' => $request->city,
                'postal_code' => $request->postal_code,
            ]);

            return $user;
        });

        $user->notify(new VerifyCustomerEmail);
        $token = $user->createToken('customer-token', ['role:customer'])->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registration successful. Please check your e-mail to verify your account.',
            'token' => $token,
            'user' => $this->present($user->load('customer')),
        ], 201);
    }

    public function login(CustomerLoginRequest $request)
    {
        $user = User::with('customer')->where('email', strtolower($request->email))->where('user_type', User::TYPE_CUSTOMER)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['success' => false, 'message' => 'Invalid Credentials'], 401);
        }
        if ($user->customer && ! $user->customer->is_active) {
            return response()->json(['success' => false, 'message' => 'Your account has been deactivated. Please contact support.'], 403);
        }

        return response()->json([
            'success' => true,
            'message' => 'Login Success',
            'token' => $user->createToken('customer-token', ['role:customer'])->plainTextToken,
            'user' => $this->present($user),
        ]);
    }

    public function profile(Request $request)
    {
        return response()->json($this->present($request->user()->load('customer')));
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user()->load('customer');
        $customerId = $user->customer?->id;

        $data = $request->validate([
            'fname' => 'required|string|max:100',
            'lname' => 'required|string|max:100',
            'phone' => ['required', 'string', 'regex:/^\+?[0-9 ]{9,15}$/', Rule::unique('_tblm__customer', 'phone')->ignore($customerId)],
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
        ]);

        DB::transaction(function () use ($user, $data) {
            $user->update(['name' => trim($data['fname'].' '.$data['lname'])]);
            $user->customer?->update($data);
        });

        return response()->json(['success' => true, 'message' => 'Profile updated', 'user' => $this->present($user->fresh('customer'))]);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['success' => false, 'message' => 'Validation Error', 'errors' => ['current_password' => ['Current password is incorrect.']]], 422);
        }

        $user->update(['password' => Hash::make($data['password'])]);
        // Sign out every other device.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()?->id)->delete();

        return response()->json(['success' => true, 'message' => 'Password changed successfully']);
    }

    public function verifyEmail(Request $request, int $id, string $hash)
    {
        $user = User::where('user_type', User::TYPE_CUSTOMER)->findOrFail($id);
        $frontend = config('beautyflow.frontend_url');

        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect($frontend.'/customer/login?verified=invalid');
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect($frontend.'/customer/login?verified=1');
    }

    public function resendVerification(Request $request)
    {
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return response()->json(['success' => true, 'message' => 'Your e-mail is already verified.']);
        }
        $user->notify(new VerifyCustomerEmail);

        return response()->json(['success' => true, 'message' => 'Verification e-mail sent.']);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['success' => true, 'message' => 'Logout Success']);
    }

    private function present(User $user): array
    {
        $c = $user->customer;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'user_type' => $user->user_type,
            'email_verified' => $user->hasVerifiedEmail(),
            'customer' => $c ? [
                'id' => $c->id,
                'cus_code' => $c->cus_code,
                'fname' => $c->fname,
                'lname' => $c->lname,
                'phone' => $c->phone,
                'address' => $c->address,
                'city' => $c->city,
                'postal_code' => $c->postal_code,
            ] : null,
        ];
    }

    private function generateCustomerCode(): string
    {
        $latest = Customer::withTrashed()->lockForUpdate()->orderByDesc('id')->value('cus_code');
        $next = $latest ? ((int) substr($latest, 3)) + 1 : 1;

        do {
            $code = 'CUS'.str_pad((string) $next++, 5, '0', STR_PAD_LEFT);
        } while (Customer::withTrashed()->where('cus_code', $code)->exists());

        return $code;
    }
}
