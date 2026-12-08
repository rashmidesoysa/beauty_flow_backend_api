<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role-based access control. Usage: ->middleware('role:A') for admins,
 * ->middleware('role:C') for customers.
 */
class EnsureUserType
{
    public function handle(Request $request, Closure $next, string ...$types): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if (! in_array($user->user_type, $types, true)) {
            return response()->json(['success' => false, 'message' => 'You do not have permission to perform this action.'], 403);
        }

        if ($user->user_type === User::TYPE_CUSTOMER && $user->customer && ! $user->customer->is_active) {
            return response()->json(['success' => false, 'message' => 'Your account has been deactivated. Please contact support.'], 403);
        }

        return $next($request);
    }
}
