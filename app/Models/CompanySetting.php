<?php

namespace App\Models;

use App\Models\Concerns\AuditsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class CompanySetting extends Model
{
    use AuditsChanges;

    protected $fillable = [
        'company_id',
        'block_inactive_enabled',
        'block_inactive_days',
        'out_inactive_minutes',
        'out_lock_paused',
        'hikvision_public_ips',
        'default_department_id',
        'auto_assign_department_on_create',
        'auto_assign_department_on_code_update',
        'holiday_day_start',
        'holiday_day_end',
        'holiday_night_start',
        'holiday_night_end',
    ];

    protected static function booted(): void
    {
        $clear = function (self $setting): void {
            Cache::forget('hikvision.public_ips.all');
            Cache::forget('hikvision.public_ips.'.$setting->company_id);
            Cache::forget('hikvision.active_public_ip');
        };
        static::saved($clear);
        static::deleted($clear);
    }

    protected function casts(): array
    {
        return [
            'block_inactive_enabled' => 'boolean',
            'block_inactive_days' => 'integer',
            'out_inactive_minutes' => 'integer',
            'out_lock_paused' => 'boolean',
            'hikvision_public_ips' => 'array',
            'default_department_id' => 'integer',
            'auto_assign_department_on_create' => 'boolean',
            'auto_assign_department_on_code_update' => 'boolean',
        ];
    }

    /**
     * Normalized Day & Night holiday default clock windows (`HH:MM`) plus computed midpoint end for half-day presets.
     *
     * @return array{day: array{start: string, end: string, half_end: string}, night: array{start: string, end: string, half_end: string}}
     */
    public function holidayShiftWindows(): array
    {
        $fmt = static function (mixed $raw, string $fallback): string {
            $str = trim((string) $raw);
            if (preg_match('/^(\d{2}:\d{2})/', $str, $m)) {
                return $m[1];
            }

            return $fallback;
        };

        $dayStart = $fmt($this->holiday_day_start, '08:00');
        $dayEnd = $fmt($this->holiday_day_end, '19:00');
        $nightStart = $fmt($this->holiday_night_start, '20:00');
        $nightEnd = $fmt($this->holiday_night_end, '07:00');

        return [
            'day' => [
                'start' => $dayStart,
                'end' => $dayEnd,
                'half_end' => \App\Services\Operations\HolidayResolver::halfEnd($dayStart, $dayEnd),
            ],
            'night' => [
                'start' => $nightStart,
                'end' => $nightEnd,
                'half_end' => \App\Services\Operations\HolidayResolver::halfEnd($nightStart, $nightEnd),
            ],
        ];
    }

    /**
     * Valid public WAN IPs stored directly on this company setting, preserving priority order.
     *
     * @return list<string>
     */
    public function publicIps(): array
    {
        return self::normalizePublicIps((array) ($this->hikvision_public_ips ?? []));
    }

    /**
     * Ordered list of configured public WAN IPs from company settings plus .env fallbacks.
     *
     * @return list<string>
     */
    public static function configuredPublicIps(?int $companyId = null): array
    {
        $fromDb = [];
        try {
            if (Schema::hasTable('company_settings') && Schema::hasColumn('company_settings', 'hikvision_public_ips')) {
                $cacheKey = $companyId ? 'hikvision.public_ips.'.$companyId : 'hikvision.public_ips.all';
                $fromDb = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($companyId): array {
                    $query = static::query()->orderBy('id');
                    if ($companyId !== null && $companyId > 0) {
                        $query->where('company_id', $companyId);
                    }
                    $collected = [];
                    foreach ($query->pluck('hikvision_public_ips') as $row) {
                        if (is_array($row)) {
                            array_push($collected, ...$row);
                        } elseif (is_string($row) && $row !== '') {
                            $decoded = json_decode($row, true);
                            if (is_array($decoded)) {
                                array_push($collected, ...$decoded);
                            }
                        }
                    }

                    return self::normalizePublicIps($collected);
                });
            }
        } catch (\Throwable) {
            $fromDb = [];
        }

        $env = [];
        foreach ([config('hikvision.public_host'), config('hikvision.host')] as $candidate) {
            $host = self::cleanPublicCandidate((string) $candidate);
            if ($host !== '') {
                $env[] = $host;
            }
        }

        return self::normalizePublicIps(array_merge($fromDb, $env));
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return list<string>
     */
    public static function normalizePublicIps(array $raw): array
    {
        $clean = [];
        $seen = [];
        foreach ($raw as $item) {
            $host = self::cleanPublicCandidate((string) $item);
            if ($host === '') {
                continue;
            }
            $key = strtolower($host);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = $host;
        }

        return $clean;
    }

    public static function cleanPublicCandidate(string $value): string
    {
        $host = trim((string) preg_replace('#^https?://#i', '', trim($value)));
        $host = explode('/', $host)[0];
        if (str_contains($host, ':')) {
            $host = explode(':', $host)[0];
        }
        $host = trim($host);
        if ($host === '' || $host === 'localhost') {
            return '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

            return $isPublic ? $host : '';
        }

        return '';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function defaultDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'default_department_id');
    }

    public static function forCompany(int $companyId): self
    {
        return static::query()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'block_inactive_enabled' => false,
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 10,
                'out_lock_paused' => false,
                'auto_assign_department_on_create' => true,
                'auto_assign_department_on_code_update' => true,
            ]
        );
    }
}
