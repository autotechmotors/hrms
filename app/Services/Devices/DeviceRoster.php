<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Support\Clock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DeviceRoster
{
    public function __construct(
        private readonly HikvisionCredentials $credentials,
    ) {}

    /**
     * One short step of a sync. The browser calls this again until done,
     * so a shared host does not kill the page.
     *
     * @return array{offset: int, total: int, done: bool, added: int, faces: int, fingers: int, copied: int, failed: int}
     */
    public function syncBatch(Device $source, int $offset, int $limit = 3): array
    {
        $key = 'hikvision.roster.'.$source->id;
        $cached = Cache::get($key);
        if (! is_array($cached)) {
            $cached = $this->credentials->listing($source);
            Cache::put($key, $cached, now()->addMinutes(30));

            return $this->batchResult(0, count($cached), count($cached) === 0, 0, 0, 0, 0, 0, 'listed');
        }

        $people = array_values($cached);
        $total = count($people);
        $slice = array_slice($people, max(0, $offset), max(1, $limit));
        if ($slice === []) {
            Cache::forget($key);

            return $this->batchResult($total, $total, true, 0, 0, 0, 0, 0, 'copy');
        }
        $added = 0;
        $faces = 0;
        $fingers = 0;
        $copied = 0;
        $failed = 0;
        $targets = Device::query()
            ->where('company_id', $source->company_id)
            ->where('id', '!=', $source->id)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision())
            ->values();

        foreach ($slice as $person) {
            if (! is_array($person) || trim((string) ($person['code'] ?? '')) === '') {
                continue;
            }
            $row = $this->credentials->take($source, $person, true);
            $added += $row['added'];
            $faces += $row['faces'];
            $fingers += $row['fingers'];
            $employee = Employee::query()
                ->where('company_id', $source->company_id)
                ->where('employee_code', $person['code'])
                ->first();
            if (! $employee) {
                continue;
            }
            foreach ($targets as $target) {
                DeviceTerminalUser::query()->updateOrCreate(
                    ['device_id' => $target->id, 'user_id' => (string) $person['code']],
                    ['name' => (string) $employee->full_name, 'employee_id' => $employee->id, 'dismissed_at' => null],
                );
            }
            try {
                $copied += $this->credentials->shareMatchingFace(
                    collect([$source])->merge($targets),
                    (string) $person['code'],
                    (string) $employee->full_name,
                );
            } catch (Throwable) {
                $failed++;
            }
        }

        $next = $offset + count($slice);
        $done = $next >= $total;
        if ($done) {
            Cache::forget($key);
        }

        return $this->batchResult($next, $total, $done, $added, $faces, $fingers, $copied, $failed, 'copy');
    }

    /**
     * @return array{offset: int, total: int, done: bool, added: int, faces: int, fingers: int, copied: int, failed: int, phase: string}
     */
    private function batchResult(int $offset, int $total, bool $done, int $added, int $faces, int $fingers, int $copied, int $failed, string $phase): array
    {
        return [
            'offset' => $offset,
            'total' => $total,
            'done' => $done,
            'added' => $added,
            'faces' => $faces,
            'fingers' => $fingers,
            'copied' => $copied,
            'failed' => $failed,
            'phase' => $phase,
        ];
    }

    public function sync(Device $source): array
    {
        $imported = $this->credentials->import($source, true);
        $targets = Device::query()
            ->where('company_id', $source->company_id)
            ->where('id', '!=', $source->id)
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision())
            ->values();
        $copied = 0;
        $failed = 0;
        $people = DeviceTerminalUser::query()
            ->where('device_id', $source->id)
            ->whereNull('dismissed_at')
            ->whereNotNull('employee_id')
            ->with('employee')
            ->get();

        foreach ($people as $person) {
            $employee = $person->employee;
            if (! $employee instanceof Employee) {
                continue;
            }
            foreach ($targets as $target) {
                DeviceTerminalUser::query()->updateOrCreate(
                    ['device_id' => $target->id, 'user_id' => (string) $person->user_id],
                    ['name' => (string) $employee->full_name, 'employee_id' => $employee->id, 'dismissed_at' => null],
                );
            }
            try {
                $copied += $this->credentials->shareMatchingFace(
                    collect([$source])->merge($targets),
                    (string) $person->user_id,
                    (string) $employee->full_name,
                );
            } catch (Throwable) {
                $failed++;
            }
        }

        return [
            'added' => $imported['added'],
            'faces' => $imported['faces'],
            'fingers' => $imported['fingers'],
            'copied' => $copied,
            'failed' => $failed,
        ];
    }

    /**
     * Live user, face, and fingerprint counts from one Hikvision terminal.
     *
     * @return array{device_id: int, online: bool, users: ?int, faces: ?int, fingers: ?int, cards: ?int, checked_at: string, error: ?string}
     */
    public function liveStats(Device $device): array
    {
        if (! $device->isHikvision()) {
            return [
                'device_id' => $device->id,
                'online' => false,
                'users' => null,
                'faces' => null,
                'fingers' => null,
                'cards' => null,
                'checked_at' => Clock::dateTime($device->last_checked_at),
                'error' => 'Not a Hikvision terminal.',
            ];
        }

        $password = $device->terminalPassword();
        if ($password === '') {
            return [
                'device_id' => $device->id,
                'online' => false,
                'users' => null,
                'faces' => null,
                'fingers' => null,
                'cards' => null,
                'checked_at' => Clock::dateTime($device->last_checked_at),
                'error' => 'Set the terminal password first.',
            ];
        }

        $enroll = app(HikvisionEnroll::class);
        if (! $enroll->reachable($device)) {
            $device->update(['status' => 'offline', 'last_checked_at' => now()]);

            return [
                'device_id' => $device->id,
                'online' => false,
                'users' => null,
                'faces' => null,
                'fingers' => null,
                'cards' => null,
                'checked_at' => Clock::dateTime($device->last_checked_at),
                'error' => 'Terminal is offline.',
            ];
        }

        $events = app(HikvisionEvents::class);
        try {
            $stats = $events->userStats($device->terminalHost(), $device->terminalUsername(), $password);
        } catch (HikvisionAuthException $exception) {
            return [
                'device_id' => $device->id,
                'online' => false,
                'users' => null,
                'faces' => null,
                'fingers' => null,
                'cards' => null,
                'checked_at' => Clock::dateTime($device->last_checked_at),
                'error' => $exception->getMessage(),
            ];
        }

        if ($stats === null) {
            $device->update(['status' => 'offline', 'last_checked_at' => now()]);

            return [
                'device_id' => $device->id,
                'online' => false,
                'users' => null,
                'faces' => null,
                'fingers' => null,
                'cards' => null,
                'checked_at' => Clock::dateTime($device->last_checked_at),
                'error' => 'Could not read counts from terminal.',
            ];
        }

        $device->update(['status' => 'online', 'last_checked_at' => now()]);

        return [
            'device_id' => $device->id,
            'online' => true,
            'users' => $stats['users'],
            'faces' => $stats['faces'],
            'fingers' => $stats['fingers'],
            'cards' => $stats['cards'],
            'checked_at' => Clock::dateTime($device->last_checked_at),
            'error' => null,
        ];
    }

    /**
     * Build a chunked transfer queue from one Hikvision terminal to another.
     *
     * @return array{sync_id: string, source_total: int, target_total: int, already_matched: int, queued: int, batch_size: int}
     */
    public function prepareTransfer(Device $source, Device $target, string $mode = 'missing', string $scope = 'both'): array
    {
        if ($source->id === $target->id) {
            throw new RuntimeException('Choose two different devices to sync.');
        }
        if (! $source->isHikvision() || ! $target->isHikvision()) {
            throw new RuntimeException('Both devices must be Hikvision terminals.');
        }
        if ($source->terminalPassword() === '' || $target->terminalPassword() === '') {
            throw new RuntimeException('Set the terminal password on both devices before syncing.');
        }

        $enroll = app(HikvisionEnroll::class);
        if (! $enroll->reachable($source)) {
            throw new RuntimeException($source->name.' is offline or unreachable.');
        }
        if (! $enroll->reachable($target)) {
            throw new RuntimeException($target->name.' is offline or unreachable.');
        }

        $mode = $mode === 'all' ? 'all' : 'missing';
        $scope = in_array($scope, ['both', 'face', 'finger'], true) ? $scope : 'both';

        $sourcePeople = $this->credentials->listing($source);
        $targetPeople = $this->credentials->listing($target);
        $targetByCode = [];
        foreach ($targetPeople as $person) {
            $code = trim((string) ($person['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $targetByCode[$code] = [
                'faces' => (int) ($person['faces'] ?? 0),
                'fingers' => (int) ($person['fingers'] ?? 0),
            ];
        }

        $dismissed = DeviceTerminalUser::query()
            ->whereNotNull('dismissed_at')
            ->whereHas('device', fn ($query) => $query->where('company_id', $source->company_id))
            ->pluck('user_id')
            ->map(fn ($id) => trim((string) $id))
            ->filter()
            ->unique()
            ->flip();

        $queue = [];
        $alreadyMatched = 0;
        foreach ($sourcePeople as $person) {
            $code = trim((string) ($person['code'] ?? ''));
            if ($code === '' || $dismissed->has($code)) {
                continue;
            }
            $name = trim((string) ($person['name'] ?? '')) ?: $code;
            $srcFaces = (int) ($person['faces'] ?? 0);
            $srcFingers = (int) ($person['fingers'] ?? 0);

            if ($scope === 'face' && $srcFaces < 1) {
                continue;
            }
            if ($scope === 'finger' && $srcFingers < 1) {
                continue;
            }

            $tgt = $targetByCode[$code] ?? null;
            if ($mode === 'missing') {
                $needsUser = $tgt === null;
                $needsFace = $scope !== 'finger' && $srcFaces > 0 && ($tgt === null || $tgt['faces'] < 1);
                $needsFinger = $scope !== 'face' && $srcFingers > 0 && ($tgt === null || $tgt['fingers'] < $srcFingers);
                if (! $needsUser && ! $needsFace && ! $needsFinger) {
                    $alreadyMatched++;

                    continue;
                }
            }

            $queue[] = [
                'code' => $code,
                'name' => $name,
                'faces' => $srcFaces,
                'fingers' => $srcFingers,
            ];
        }

        $syncId = (string) Str::uuid();
        Cache::put('hikvision.transfer.'.$syncId, [
            'source_id' => $source->id,
            'target_id' => $target->id,
            'scope' => $scope,
            'mode' => $mode,
            'queue' => $queue,
        ], now()->addMinutes(45));

        return [
            'sync_id' => $syncId,
            'source_total' => count($sourcePeople),
            'target_total' => count($targetByCode),
            'already_matched' => $alreadyMatched,
            'queued' => count($queue),
            'batch_size' => 3,
        ];
    }

    /**
     * Copy one small batch from the prepared source-to-target queue.
     *
     * @return array{offset: int, total: int, done: bool, processed: int, synced: int, failed: int, errors: list<array{code: string, name: string, error: string}>, current: list<string>}
     */
    public function stepTransfer(Device $source, Device $target, string $syncId, int $offset = 0, int $limit = 3): array
    {
        $session = Cache::get('hikvision.transfer.'.$syncId);
        if (! is_array($session) || (int) ($session['source_id'] ?? 0) !== (int) $source->id || (int) ($session['target_id'] ?? 0) !== (int) $target->id) {
            throw new RuntimeException('Sync session expired. Click Start Sync again.');
        }

        $queue = array_values((array) ($session['queue'] ?? []));
        $total = count($queue);
        $offset = max(0, $offset);
        $limit = max(1, min(10, $limit));
        $slice = array_slice($queue, $offset, $limit);
        if ($slice === []) {
            Cache::forget('hikvision.transfer.'.$syncId);

            return [
                'offset' => $total,
                'total' => $total,
                'done' => true,
                'processed' => 0,
                'synced' => 0,
                'failed' => 0,
                'errors' => [],
                'current' => [],
            ];
        }

        $scope = (string) ($session['scope'] ?? 'both');
        $events = app(HikvisionEvents::class);
        $enroll = app(HikvisionEnroll::class);
        $people = app(DevicePeople::class);
        $sourcePass = $source->terminalPassword();
        $sourceHost = $source->terminalHost();
        $sourceUser = $source->terminalUsername();

        $synced = 0;
        $failed = 0;
        $errors = [];

        foreach ($slice as $item) {
            $code = (string) $item['code'];
            $name = (string) $item['name'];
            $srcFaces = (int) ($item['faces'] ?? 0);
            $srcFingers = (int) ($item['fingers'] ?? 0);

            try {
                $employee = Employee::query()
                    ->where('company_id', $source->company_id)
                    ->where('employee_code', $code)
                    ->first() ?? $people->ensure($source, $code, $name);

                $enroll->ensureUser($target, $code, $name, null, false);

                if ($scope !== 'finger' && $srcFaces > 0) {
                    $template = $events->faceTemplate($sourceHost, $sourceUser, $sourcePass, $code);
                    $jpeg = is_string($template['jpeg']) && $template['jpeg'] !== ''
                        ? ($enroll->toJpeg($template['jpeg']) ?? (str_starts_with($template['jpeg'], "\xFF\xD8\xFF") ? $template['jpeg'] : null))
                        : null;
                    if ($jpeg === null && $employee instanceof Employee) {
                        $jpeg = $this->employeeFaceFallback($employee, $enroll);
                    }
                    if ($jpeg === null) {
                        throw new RuntimeException('Face was not on the source device.');
                    }
                    if ($employee instanceof Employee) {
                        $people->storeItem($employee, ['PhotoData' => [base64_encode($jpeg)]]);
                    }
                    $enroll->syncFace($target, $code, $jpeg);
                }

                if ($scope !== 'face' && $srcFingers > 0) {
                    $copiedFingers = 0;
                    foreach ($events->fingerprints($sourceHost, $sourceUser, $sourcePass, $code, $srcFingers) as $print) {
                        $id = (int) $print['id'];
                        $data = trim((string) $print['data']);
                        if ($id < 1 || $id > 10 || $data === '') {
                            continue;
                        }
                        if ($employee instanceof Employee) {
                            $exists = EmployeeCredential::query()
                                ->where('employee_id', $employee->id)
                                ->where('kind', 'finger')
                                ->where('slot', (string) $id)
                                ->exists();
                            if (! $exists) {
                                $people->storeItem($employee, ['FingerPrints' => [[
                                    'FingerprintID' => $id,
                                    'FingerprintData' => $data,
                                ]]]);
                            }
                        }
                        $enroll->putFinger($target, $code, $id, $data);
                        $copiedFingers++;
                    }
                    if ($copiedFingers < $srcFingers) {
                        throw new RuntimeException($copiedFingers < 1
                            ? 'Fingerprint was not on the source device.'
                            : 'Only '.$copiedFingers.' of '.$srcFingers.' fingerprints were on the source device.');
                    }
                }

                if ($employee instanceof Employee) {
                    foreach ([$source, $target] as $terminal) {
                        DeviceTerminalUser::query()->updateOrCreate(
                            ['device_id' => $terminal->id, 'user_id' => $code],
                            ['name' => $name, 'employee_id' => $employee->id, 'dismissed_at' => null, 'synced_at' => now()],
                        );
                    }
                    $this->restoreDoorType($target, $employee, $enroll, $code, $name);
                    $this->credentials->forgetParityCache($employee);
                }

                $synced++;
            } catch (HikvisionAuthException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $failed++;
                $errors[] = [
                    'code' => $code,
                    'name' => $name,
                    'error' => $exception->getMessage() ?: 'Sync failed.',
                ];
            }
        }

        $nextOffset = $offset + count($slice);
        $done = $nextOffset >= $total;
        if ($done) {
            Cache::forget('hikvision.transfer.'.$syncId);
        }

        return [
            'offset' => $nextOffset,
            'total' => $total,
            'done' => $done,
            'processed' => count($slice),
            'synced' => $synced,
            'failed' => $failed,
            'errors' => $errors,
            'current' => array_column($slice, 'code'),
        ];
    }

    /**
     * A new terminal user is created as normal. Put the door type back with SetUp
     * so a copy does not open IN or OUT for someone the door rule already closed.
     */
    private function restoreDoorType(Device $target, Employee $employee, HikvisionEnroll $enroll, string $code, string $name): void
    {
        $name = trim($name) !== '' ? trim($name) : $code;
        $access = app(FaceAccess::class);
        if ($employee->is_blocked) {
            $enroll->setUserType($target, $code, $name, 'blackList');
            $access->forgetDoorState($employee);

            return;
        }

        if ($target->punch_role === Device::ROLE_IN) {
            $allow = ! $employee->in_suspended;
        } elseif ($target->isGate() || $target->punch_role === Device::ROLE_OUT) {
            $allow = $access->allowsFace($employee, now()->timezone('Asia/Kolkata'));
        } else {
            return;
        }

        $enroll->setUserType($target, $code, $name, $allow ? 'normal' : 'blackList');
        $access->forgetDoorState($employee);
    }

    private function employeeFaceFallback(Employee $employee, HikvisionEnroll $enroll): ?string
    {
        $stored = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->where('kind', 'face')
            ->orderBy('slot')
            ->value('content');
        if (is_string($stored) && $stored !== '') {
            $bytes = \App\Support\StoredImage::bytes($stored);
            if (is_string($bytes) && $bytes !== '') {
                return $enroll->toJpeg($bytes) ?? (str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null);
            }
        }

        $path = trim((string) $employee->photograph_path);
        if ($path !== '' && Storage::disk('local')->exists($path)) {
            $bytes = Storage::disk('local')->get($path);
            if (is_string($bytes) && $bytes !== '') {
                return $enroll->toJpeg($bytes) ?? (str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null);
            }
        }

        return null;
    }
}
