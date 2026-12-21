<?php

namespace App\Services\Devices;

use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;

class HikvisionAttendance
{
    public function __construct(
        private readonly HikvisionEvents $events,
        private readonly DeviceSync $sync,
        private readonly PunchForward $forward,
        private readonly DevicePeople $people,
    ) {}

    /**
     * Pull face rows the machines already show for one calendar day and store
     * scans that HRMS does not. A face entry is kept even when it is not a Thank you.
     * Does not move the minute-pull cursor.
     *
     * @return array{stored: int, held: int, scanned: int, succeeded: int, truncated: bool, rebuilt: int, failed: list<string>, errors: array<string, array{host: string, auth: bool, message: string}>}
     */
    public function pullDay(Carbon $day): array
    {
        app(HikvisionTerminals::class)->ensure();
        $targets = $this->targets();
        $password = $this->secret();
        if ($password === '' && ! collect($targets)->contains(fn (array $target) => $target['password'] !== '')) {
            throw new RuntimeException('Set the face terminal password in Devices, then sync missing punches again.');
        }

        $from = $day->copy()->timezone('Asia/Kolkata')->startOfDay();
        $to = $from->copy()->endOfDay();
        if ($to->greaterThan(now('Asia/Kolkata'))) {
            $to = now('Asia/Kolkata');
        }

        $stored = 0;
        $held = 0;
        $scanned = 0;
        $succeeded = 0;
        $truncated = false;
        $failed = [];
        $errors = [];

        usort($targets, function (array $left, array $right): int {
            $rank = static fn (?Device $device): int => match ($device?->punch_role) {
                Device::ROLE_IN => 0,
                Device::ROLE_OUT => 2,
                default => 1,
            };

            return $rank($left['device']) <=> $rank($right['device']);
        });

        foreach ($targets as $target) {
            $device = $target['device'];
            if ($device && ! $device->recordsAttendance()) {
                continue;
            }
            $registerId = $target['register'];
            $host = $target['host'];
            $username = $target['username'] !== '' ? $target['username'] : (string) config('hikvision.username');
            $secret = $target['password'] !== '' ? $target['password'] : $password;
            $pageTruncated = false;
            if ($secret === '') {
                $message = 'Set the terminal password in Devices.';
                $this->mark($device, $registerId, 'offline');
                $failed[] = $registerId;
                $errors[$registerId] = ['host' => $host, 'auth' => true, 'message' => $message];
                DeviceLog::debug('hikvision pullDay skipped', ['register_id' => $registerId, 'host' => $host, 'error' => $message]);

                continue;
            }
            try {
                $scans = $this->events->faceScans($host, $username, $secret, $from, $to, 200, $pageTruncated, false, true);
            } catch (HikvisionAuthException $exception) {
                $this->mark($device, $registerId, 'offline');
                $failed[] = $registerId;
                $errors[$registerId] = ['host' => $host, 'auth' => true, 'message' => $exception->getMessage()];
                DeviceLog::debug('hikvision pullDay auth failed', ['register_id' => $registerId, 'host' => $host, 'error' => $exception->getMessage()]);

                continue;
            } catch (RuntimeException $exception) {
                $this->mark($device, $registerId, 'offline');
                $failed[] = $registerId;
                $errors[$registerId] = ['host' => $host, 'auth' => false, 'message' => $exception->getMessage()];
                DeviceLog::debug('hikvision pullDay failed', ['register_id' => $registerId, 'host' => $host, 'error' => $exception->getMessage()]);

                continue;
            }
            $succeeded++;
            $truncated = $truncated || $pageTruncated;
            $device = $device ?? $this->deviceFor($registerId, $host);
            foreach ($scans as $scan) {
                $scanned++;
                $result = $this->publish($device, $scan, true, false);
                if ($result['held']) {
                    $held++;
                }
                if ($result['stored']) {
                    $stored++;
                }
            }
        }

        $rebuilt = $this->rebuildDayPunches($day);

        return [
            'stored' => $stored,
            'held' => $held,
            'scanned' => $scanned,
            'succeeded' => $succeeded,
            'truncated' => $truncated,
            'rebuilt' => $rebuilt,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * Rebuild sessions for everyone who has a punch on this date.
     */
    private function rebuildDayPunches(Carbon $day): int
    {
        $workDay = $day->copy()
            ->timezone((string) config('app.timezone', 'Asia/Kolkata'))
            ->startOfDay();

        $ids = \App\Models\AttendancePunch::query()
            ->where('punched_at', '>=', $workDay->copy()->startOfDay())
            ->where('punched_at', '<', $workDay->copy()->addDay()->startOfDay())
            ->distinct()
            ->pluck('employee_id');

        $done = 0;
        Employee::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->each(function (Employee $employee) use ($workDay, &$done): void {
                $this->sync->rebuildDay($employee, $workDay->copy());
                $done++;
            });

        return $done;
    }

    /**
     * @return array{stored: int, held: int, added: int, paused: bool}
     */
    public function pull(bool $full = true): array
    {
        app(HikvisionTerminals::class)->ensure();
        $password = $this->secret();
        if ($password === '') {
            throw new RuntimeException('Set HIKVISION_PASSWORD to the face terminal login, then run hikvision:pull again.');
        }
        if (! Cache::add('hikvision.pulling', 1, now()->addSeconds(20))) {
            return ['stored' => 0, 'held' => 0, 'added' => 0, 'paused' => false];
        }

        try {
            return $this->pullUnlocked($password, $full);
        } finally {
            Cache::forget('hikvision.pulling');
        }
    }

    /**
     * @return array{stored: int, held: int, added: int, paused: bool}
     */
    private function pullUnlocked(string $password, bool $full): array
    {
        $this->alignClocks();
        $imported = $full ? $this->importHeld() : ['stored' => 0, 'added' => 0];
        $stored = $imported['stored'];
        $held = 0;
        $added = $imported['added'];
        $paused = false;
        foreach ($this->targets() as $target) {
            $registerId = $target['register'];
            $host = $target['host'];
            $device = $target['device'] ?? $this->deviceFor($registerId, $host);
            $username = $target['username'] !== '' ? $target['username'] : (string) config('hikvision.username');
            $secret = $target['password'] !== '' ? $target['password'] : $password;
            try {
                $result = $this->pullTarget($device, $host, $username, $secret, $full);
            } catch (HikvisionAuthException $exception) {
                throw $exception;
            } catch (RuntimeException) {
                $this->mark($device, $registerId, 'offline');

                continue;
            }
            $stored += $result['stored'];
            $held += $result['held'];
            $added += $result['added'];
            $paused = $paused || $result['paused'];
        }

        return ['stored' => $stored, 'held' => $held, 'added' => $added, 'paused' => $paused];
    }

    /**
     * @return array{stored: int, added: int}
     */
    private function importHeld(): array
    {
        $dir = (string) config('devices.forward_dir');
        if (! is_dir($dir)) {
            return ['stored' => 0, 'added' => 0];
        }

        $indexPath = $dir.DIRECTORY_SEPARATOR.'.local-index';
        $done = [];
        if (is_file($indexPath)) {
            $decoded = json_decode((string) file_get_contents($indexPath), true);
            $done = is_array($decoded) ? $decoded : [];
        } else {
            foreach (File::files($dir) as $file) {
                if (str_ends_with(strtolower($file->getFilename()), '.json')) {
                    $done[$file->getFilename()] = 1;
                }
            }
            if ($done !== []) {
                File::put($indexPath, json_encode($done));
            }

            return ['stored' => 0, 'added' => 0];
        }

        $stored = 0;
        $added = 0;
        $changed = false;
        foreach (File::files($dir) as $file) {
            $name = $file->getFilename();
            if (! str_ends_with(strtolower($name), '.json') || isset($done[$name])) {
                continue;
            }
            $done[$name] = 1;
            $changed = true;
            $payload = json_decode(File::get($file->getPathname()), true);
            if (! is_array($payload)) {
                continue;
            }
            $registerId = (string) ($payload['register_id'] ?? '');
            $device = Device::query()->get()->first(fn (Device $row) => strcasecmp((string) $row->register_id, $registerId) === 0);
            $event = $payload['event'] ?? null;
            $data = is_array($event) ? ($event['Data'] ?? null) : null;
            if (! $device || ! is_array($event) || ! is_array($data)) {
                continue;
            }
            $userId = trim((string) ($data['UserID'] ?? ''));
            if ($userId === '' || ! $device->isHikvision()) {
                continue;
            }
            $added += $this->preparePerson($device, $userId, (string) ($data['UserName'] ?? $userId), $payload['image'] ?? null);
            $result = $this->sync->receive($device, [
                'RegisterID' => $registerId,
                'NotifyInfo' => ['Events' => [$event]],
            ], (string) ($payload['seq'] ?? ''), isset($payload['image']) ? (string) $payload['image'] : null);
            $stored += (int) ($result['saved'] ?? 0);
        }
        if ($changed) {
            File::put($indexPath, json_encode($done));
        }

        return ['stored' => $stored, 'added' => $added];
    }

    /**
     * @return array{stored: int, held: int, added: int, paused: bool}
     */
    private function pullTarget(Device $device, string $host, string $username, string $password, bool $full): array
    {
        $block = 'hikvision.auth.'.hash('sha256', $host.'|'.$password);
        if (Cache::get($block)) {
            return ['stored' => 0, 'held' => 0, 'added' => 0, 'paused' => true];
        }

        $cursorId = $device->exists ? 'device.'.$device->id : (string) $device->register_id;
        $from = $this->cursor($cursorId);
        $to = now();
        $truncated = false;
        try {
            $scans = $this->events->faceScans($host, $username, $password, $from, $to, 40, $truncated);
        } catch (HikvisionAuthException $exception) {
            Cache::put($block, 1, now()->addMinutes(20));
            $this->mark($device, (string) $device->register_id, 'offline');
            throw $exception;
        } catch (RuntimeException $exception) {
            $this->mark($device, (string) $device->register_id, 'offline');
            throw $exception;
        }

        $stored = 0;
        $held = 0;
        $added = 0;
        $finished = ! $truncated;
        foreach ($scans as $scan) {
            $result = $this->publish($device, $scan);
            if ($result['added']) {
                $added++;
            }
            if ($result['held']) {
                $held++;
            }
            if (! $result['done']) {
                $finished = false;
                Cache::put($this->cursorKey($cursorId), Carbon::createFromTimestampUTC($scan['utc'])->toIso8601String(), now()->addDays(40));
                break;
            }
            if ($result['stored']) {
                $stored++;
            }
            Cache::put($this->cursorKey($cursorId), Carbon::createFromTimestampUTC($scan['utc'])->addSecond()->toIso8601String(), now()->addDays(40));
        }
        // A truncated page must not jump the cursor to now, or later scans in that window are lost.
        if ($finished) {
            $next = $to->copy()->subSeconds(20);
            $current = Cache::get($this->cursorKey($cursorId));
            if (is_string($current) && $current !== '' && Carbon::parse($current)->greaterThan($next)) {
                $next = Carbon::parse($current);
            }
            Cache::put($this->cursorKey($cursorId), $next->toIso8601String(), now()->addDays(40));
        }
        if ($full) {
            $added += $this->importEnrolled($device, $host, $username, $password);
        }

        return ['stored' => $stored, 'held' => $held, 'added' => $added, 'paused' => false];
    }

    /**
     * @param  array{serial: string, user_id: string, name: string, utc: int, type: string, image: ?string}  $scan
     * @return array{done: bool, stored: bool, held: bool, added: bool}
     */
    private function publish(Device $device, array $scan, bool $ignoreSkips = false, bool $recalculate = true): array
    {
        $event = [
            'Code' => 'AccessControl',
            'Data' => [
                'ErrorCode' => 0,
                'Type' => $scan['type'],
                'RealUTC' => $scan['utc'],
                'UserID' => $scan['user_id'],
                'UserName' => $scan['name'],
                'SN' => (string) $device->register_id,
            ],
        ];
        $local = null;
        $added = false;
        if ($device->exists) {
            $added = $this->preparePerson($device, $scan['user_id'], $scan['name'], $scan['image']) === 1;
            $local = $this->sync->receive($device, [
                'RegisterID' => (string) $device->register_id,
                'NotifyInfo' => ['Events' => [$event]],
            ], $scan['serial'], $scan['image'], $ignoreSkips, $recalculate);
        }
        $forward = $this->forward->outcome($device, $event, $scan['serial'], $scan['image'], $ignoreSkips);
        $localSaved = (int) ($local['saved'] ?? 0);
        $stored = $localSaved > 0 || ($forward === 'sent' && ($local === null || ($local['pending'] ?? false)));
        $done = in_array($forward, ['sent', 'queued'], true)
            || ($forward === 'skipped' && $local !== null && ! ($local['pending'] ?? true));

        return [
            'done' => $done,
            'stored' => $done && $stored,
            'held' => $forward === 'queued' || ($forward === 'skipped' && $local !== null && ($local['pending'] ?? false)),
            'added' => $added,
        ];
    }

    private function importEnrolled(Device $device, string $host, string $username, string $password): int
    {
        if (! $device->exists) {
            return 0;
        }

        $countKey = 'hikvision.users.'.$device->register_id;
        $attemptKey = 'hikvision.enroll.attempt.'.$device->register_id;
        $count = $this->events->userCount($host, $username, $password);
        $known = Cache::get($countKey);
        if ($count !== null && $known !== null && (int) $known === $count) {
            return 0;
        }
        if ($count === null && Cache::has($attemptKey)) {
            return 0;
        }
        Cache::put($attemptKey, 1, now()->addMinutes(10));

        try {
            $people = $this->events->enrolledOn($host, $username, $password, now());
        } catch (RuntimeException $exception) {
            DeviceLog::debug('hikvision enrolled people', ['error' => $exception->getMessage()]);

            return 0;
        }
        if ($count !== null) {
            Cache::put($countKey, $count, now()->addDays(40));
        }

        $added = 0;
        foreach ($people as $person) {
            $employeeId = Employee::query()
                ->where('company_id', $device->company_id)
                ->where('employee_code', $person['user_id'])
                ->value('id');
            $hasFace = $employeeId && EmployeeCredential::query()
                ->where('employee_id', $employeeId)
                ->where('kind', 'face')
                ->exists();
            $image = $hasFace ? null : $this->events->facePhoto($host, $username, $password, $person['user_id'], $person['face_url']);
            $added += $this->preparePerson($device, $person['user_id'], $person['name'], $image);
            if (! $employeeId) {
                $employeeId = Employee::query()
                    ->where('company_id', $device->company_id)
                    ->where('employee_code', $person['user_id'])
                    ->value('id');
            }
            if (! $employeeId) {
                continue;
            }
            $dismissed = DeviceTerminalUser::query()
                ->where('device_id', $device->id)
                ->where('user_id', $person['user_id'])
                ->whereNotNull('dismissed_at')
                ->exists();
            if ($dismissed) {
                continue;
            }
            DeviceTerminalUser::query()->updateOrCreate(
                ['device_id' => $device->id, 'user_id' => $person['user_id']],
                ['name' => $person['name'], 'employee_id' => $employeeId],
            );
        }

        return $added;
    }

    private function preparePerson(Device $device, string $userId, string $name, ?string $image): int
    {
        $exists = Employee::query()
            ->where('company_id', $device->company_id)
            ->where('employee_code', $userId)
            ->exists();
        $employee = $this->people->ensure($device, $userId, $name);
        if (! $employee) {
            return 0;
        }
        if (is_string($image) && $image !== '' && ! EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->exists()) {
            $this->people->storeItem($employee, ['PhotoData' => [$image]]);
        }

        return $exists ? 0 : 1;
    }

    private function secret(): string
    {
        foreach (Device::query()->orderBy('id')->get() as $device) {
            if ($device->isHikvision() && trim((string) $device->password) !== '') {
                return $device->terminalPassword();
            }
        }

        return trim((string) config('hikvision.password'));
    }

    private function alignClocks(): void
    {
        $fallbackPassword = $this->secret();
        foreach ($this->targets() as $target) {
            $host = $target['host'];
            $username = $target['username'] !== '' ? $target['username'] : (string) config('hikvision.username');
            $secret = $target['password'] !== '' ? $target['password'] : $fallbackPassword;
            if ($username === '' || $secret === '' || $host === '') {
                continue;
            }
            try {
                $this->events->alignClock($host, $username, $secret);
            } catch (\Throwable) {
                // A clock miss must not stop the punch import.
            }
        }
    }

    /**
     * One row per terminal. A second device that reused the IN register id must not hide the IN door.
     *
     * @return list<array{register: string, host: string, device: ?Device, username: string, password: string}>
     */
    private function targets(): array
    {
        $rows = [];
        $seen = [];
        Device::query()->orderBy('id')->get()
            ->filter(fn (Device $device) => $device->isHikvision())
            ->each(function (Device $device) use (&$rows, &$seen): void {
                $host = $device->terminalHost();
                if ($host === '') {
                    return;
                }
                $registerId = (string) $device->register_id;
                $rows[] = [
                    'register' => $registerId,
                    'host' => $host,
                    'device' => $device,
                    'username' => $device->terminalUsername(),
                    'password' => $device->terminalPassword(),
                ];
                $seen[strtoupper($registerId)] = true;
            });
        foreach (config('hikvision.terminals', []) as $terminal) {
            if (! is_array($terminal)) {
                continue;
            }
            $registerId = trim((string) ($terminal['register_id'] ?? ''));
            $host = trim((string) ($terminal['host'] ?? ''));
            if ($registerId === '' || $host === '' || isset($seen[strtoupper($registerId)])) {
                continue;
            }
            $port = is_numeric($terminal['port'] ?? null) ? (int) $terminal['port'] : 0;
            if ($port === 8000) {
                $port = 0;
            }
            $rows[] = [
                'register' => $registerId,
                'host' => $port > 80 ? $host.':'.$port : $host,
                'device' => null,
                'username' => trim((string) ($terminal['username'] ?? '')),
                'password' => trim((string) ($terminal['password'] ?? '')),
            ];
            $seen[strtoupper($registerId)] = true;
        }

        return $rows;
    }

    private function deviceFor(string $registerId, string $host): Device
    {
        $device = Device::query()->get()->first(fn (Device $row) => strcasecmp((string) $row->register_id, $registerId) === 0);
        if ($device) {
            $device->update(array_filter([
                'ip_address' => str_contains($host, ':') ? null : $host,
                'status' => 'online',
                'last_checked_at' => now(),
            ], fn ($value) => $value !== null));

            return $device->fresh() ?? $device;
        }

        $companyId = Device::query()->value('company_id') ?: Company::query()->value('id');
        if (! $companyId) {
            return new Device([
                'name' => 'Hikvision',
                'register_id' => $registerId,
                'ip_address' => $host,
            ]);
        }

        return Device::query()->create([
            'company_id' => $companyId,
            'name' => 'Hikvision',
            'model' => 'Hikvision',
            'register_id' => $registerId,
            'ip_address' => $host,
            'status' => 'online',
            'last_checked_at' => now(),
        ]);
    }

    private function mark(?Device $device, string $registerId, string $status): void
    {
        if ($device?->exists) {
            $device->update(['status' => $status, 'last_checked_at' => now()]);

            return;
        }

        Device::query()->get()
            ->first(fn (Device $row) => strcasecmp((string) $row->register_id, $registerId) === 0)
            ?->update(['status' => $status, 'last_checked_at' => now()]);
    }

    private function cursor(string $registerId): Carbon
    {
        $stored = Cache::get($this->cursorKey($registerId));
        if (is_string($stored) && $stored !== '') {
            return Carbon::parse($stored);
        }

        return now()->subDays(7)->startOfDay();
    }

    private function cursorKey(string $registerId): string
    {
        return 'hikvision.cursor.'.$registerId;
    }
}
