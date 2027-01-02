<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class AuditLogger
{
    public static bool $enabled = true;

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function record(
        string $event,
        ?Model $model = null,
        array $old = [],
        array $new = [],
        ?int $companyId = null,
    ): void {
        if (! self::$enabled) {
            return;
        }

        $old = self::clean($old);
        $new = self::clean($new);

        if ($event === 'updated' && $old === [] && $new === []) {
            return;
        }

        $request = request();
        $route = $request->route();
        $subject = $model instanceof Employee ? $model->getKey() : $model?->employee_id;
        if ($model instanceof User && in_array($event, ['login_failed', 'login_succeeded', 'mfa_failed', 'logout'], true)) {
            $subject = $model->employee?->id;
            $companyId ??= $model->employee?->company_id ?? app(Workspace::class)->company($model)?->id;
        }
        if (! $subject && $route?->parameter('employee') instanceof Employee) {
            $subject = $route->parameter('employee')->id;
        }
        $companyId ??= self::companyId($model);
        if (! $companyId && $route && Auth::check()) {
            $companyId = app(Workspace::class)->company(Auth::user())?->id;
        }

        AuditLog::query()->create([
            'user_id' => Auth::id(),
            'company_id' => $companyId,
            'employee_id' => $subject,
            'route_name' => $route?->getName() ?: ($route?->uri() === 'login' ? 'login' : null),
            'auditable_type' => $model ? $model::class : null,
            'auditable_id' => $model?->getKey(),
            'event' => $event,
            'old_values' => $old === [] ? null : $old,
            'new_values' => $new === [] ? null : $new,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
        $request->attributes->set('audit.recorded', true);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutAuditing(callable $callback): mixed
    {
        $previous = self::$enabled;
        self::$enabled = false;

        try {
            return $callback();
        } finally {
            self::$enabled = $previous;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function clean(array $values): array
    {
        foreach ($values as $key => $value) {
            if (preg_match('/password|passwd|token|secret|recovery_codes|account_number|hikvision_public_ips|file_path|private_ip|aadhaar|^pan$|credential|private_key|api_key|biometric|^_?otp$|^pin$|^signature$|^(created|updated)_at$/i', (string) $key)) {
                unset($values[$key]);
            } elseif (is_array($value)) {
                $values[$key] = self::clean($value);
            }
        }

        return $values;
    }

    private static function companyId(?Model $model): ?int
    {
        if ($model === null) {
            return null;
        }

        if ($model instanceof Company) {
            return $model->exists ? (int) $model->getKey() : null;
        }

        if (isset($model->company_id)) {
            return (int) $model->company_id;
        }

        if (isset($model->employee_id)) {
            return Employee::query()->whereKey($model->employee_id)->value('company_id');
        }

        return null;
    }
}
