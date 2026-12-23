<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureMfaPassed
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Blocking someone also ends the session they already have open.
        if ($user?->employee?->is_blocked) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() || $request->ajax()
                ? response()->json(['message' => 'This login is suspended.'], 401)
                : redirect()->route('login')->with('error', 'This login is suspended.');
        }

        if ($user && $user->requiresMfa() && $request->session()->get('mfa_passed') !== true) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Sign in again and complete the authenticator check.');
        }

        return $next($request);
    }
}
