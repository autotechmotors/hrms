<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Employees\EmployeeLoginService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use RuntimeException;

class LoginController extends Controller
{
    public function __construct(
        private readonly EmployeeLoginService $logins,
    ) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $employeeId = trim($request->string('employee_id')->toString());
        $password = $request->string('password')->toString();
        $user = $this->resolveUser($employeeId);

        if (! $user || ! $user->is_active || ! $user->hasStaffLogin() || ! $this->passwordMatches($user, $password)) {
            AuditLogger::record('login_failed', $user, [], ['employee_id' => $employeeId]);

            return back()
                ->withInput($request->only('employee_id'))
                ->with('error', 'Invalid Employee ID or password.');
        }

        if ($user->requiresMfa()) {
            $request->session()->put('pending_login_id', $user->id);

            return redirect()->route($user->two_factor_confirmed_at ? 'two-factor.challenge' : 'two-factor.setup');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('mfa_passed', true);
        AuditLogger::record('login_succeeded', $user);

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        AuditLogger::record('logout', $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function resolveUser(string $employeeId): ?User
    {
        $user = $this->logins->findUserByEmployeeId($employeeId);
        if ($user) {
            return $user;
        }

        if (str_contains($employeeId, '@')) {
            return User::query()->where('email', strtolower($employeeId))->first();
        }

        return null;
    }

    private function passwordMatches(User $user, string $password): bool
    {
        $stored = (string) $user->password;

        try {
            return Hash::check($password, $stored);
        } catch (RuntimeException) {
            $legacy = ($stored !== '' && password_verify($password, $stored))
                || ($stored !== '' && strlen($stored) === strlen($password) && hash_equals($stored, $password));

            if (! $legacy) {
                return false;
            }

            $user->password = $password;
            $user->save();

            return true;
        }
    }
}
