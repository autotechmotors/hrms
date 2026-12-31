<?php

namespace App\Providers;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeCustomField;
use App\Models\EmployeeType;
use App\Models\EmploymentStatus;
use App\Models\User;
use App\Models\WorkCalendar;
use App\Events\OutDoorAuthorizationRequested;
use App\Listeners\SyncOutDoorAuthorization;
use App\Services\AccessScope;
use App\Services\Workspace;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Event;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AccessScope::class);
        $this->app->singleton(Workspace::class);
    }

    public function boot(): void
    {
        Paginator::useBootstrapFive();

        Event::listen(OutDoorAuthorizationRequested::class, SyncOutDoorAuthorization::class);

        Password::defaults(function () {
            return Password::min(8)->mixedCase()->numbers();
        });

        View::composer('*', function ($view): void {
            if (! auth()->check()) {
                return;
            }

            $workspace = app(Workspace::class);
            $view->with('workspaceCompany', $workspace->company(auth()->user()));
        });

        Blade::if('permission', function (string $permission): bool {
            return auth()->check() && auth()->user()->hasPermission($permission);
        });

        Gate::before(function ($user) {
            return $user instanceof User && $user->isSuperAdmin() ? true : null;
        });

        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) ($request->input('employee_id') ?: $request->input('email')));

            return Limit::perMinute(5)->by($key.'|'.$request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->session()->get('pending_login_id').'|'.$request->ip());
        });

        RateLimiter::for('password-email', function (Request $request) {
            return Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip());
        });

        $this->bindVisible('company', Company::class);
        $this->bindVisible('department', Department::class);
        $this->bindVisible('employee_type', EmployeeType::class);
        $this->bindVisible('employment_status', EmploymentStatus::class);
        $this->bindVisible('workCalendar', WorkCalendar::class);
        $this->bindVisible('customField', EmployeeCustomField::class);
        $this->bindVisible('employee', Employee::class);
        $this->bindVisible('user', User::class);
    }

    private function bindVisible(string $key, string $model): void
    {
        Route::bind($key, function (string $value) use ($model) {
            abort_unless(auth()->check(), 401);
            $record = $model::query()->visibleTo(auth()->user())->whereKey($value)->first();
            abort_unless($record, 404);

            return $record;
        });
    }
}
