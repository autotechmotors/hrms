<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Support\StoredImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class HikvisionCredentials
{
    public function __construct(
        private readonly HikvisionEvents $events,
        private readonly DevicePeople $people,
    ) {}

    /**
     * @return array{added: int, faces: int, fingers: int}
     */
    public function copyMissing(): array
    {
        return $this->import($this->device());
    }

    /**
     * @return array{added: int, faces: int, fingers: int}
     */
    public function import(Device $device, bool $preferTerminal = false): array
    {
        $added = 0;
        $savedFaces = 0;
        $savedFingers = 0;
        foreach ($this->listing($device) as $person) {
            $row = $this->take($device, $person, $preferTerminal);
            $added += $row['added'];
            $savedFaces += $row['faces'];
            $savedFingers += $row['fingers'];
        }

        return ['added' => $added, 'faces' => $savedFaces, 'fingers' => $savedFingers];
    }

    /**
     * @return list<array{code: string, name: string, faces: int, fingers: int}>
     */
    public function listing(Device $device): array
    {
        $password = $device->terminalPassword();
        if ($password === '') {
            throw new RuntimeException('Set the face terminal password in Devices before copying credentials.');
        }

        return $this->events->biometrics($device->terminalHost(), $device->terminalUsername(), $password);
    }

    /**
     * @param  array{code: string, name: string, faces: int, fingers: int}  $person
     * @return array{added: int, faces: int, fingers: int}
     */
    public function take(Device $device, array $person, bool $preferTerminal = false): array
    {
        $password = $device->terminalPassword();
        if ($password === '') {
            throw new RuntimeException('Set the face terminal password in Devices before copying credentials.');
        }
        if ($this->dismissed($device, $person['code'])) {
            return ['added' => 0, 'faces' => 0, 'fingers' => 0];
        }

        $host = $device->terminalHost();
        $added = 0;
        $savedFaces = 0;
        $savedFingers = 0;
        $employee = Employee::query()
            ->where('company_id', $device->company_id)
            ->where('employee_code', $person['code'])
            ->first();
        if (! $employee) {
            $employee = $this->people->ensure($device, $person['code'], $person['name']);
            if (! $employee) {
                return ['added' => 0, 'faces' => 0, 'fingers' => 0];
            }
            $added++;
        }
        DeviceTerminalUser::query()->updateOrCreate(
            ['device_id' => $device->id, 'user_id' => $person['code']],
            ['name' => $person['name'], 'employee_id' => $employee->id, 'dismissed_at' => null],
        );
        if ($person['faces'] > 0 && ($preferTerminal || ! $this->stored($employee, 'face'))) {
            $photo = $this->events->facePhoto($host, $device->terminalUsername(), $password, $person['code']);
            if (is_string($photo) && $photo !== '') {
                $this->people->storeItem($employee, ['PhotoData' => [$photo]]);
                $savedFaces++;
            }
        }
        if ($person['fingers'] > 0 && $this->stored($employee, 'finger') < $person['fingers']) {
            foreach ($this->events->fingerprints($host, $device->terminalUsername(), $password, $person['code'], $person['fingers']) as $print) {
                $slot = (string) $print['id'];
                $exists = EmployeeCredential::query()
                    ->where('employee_id', $employee->id)
                    ->where('kind', 'finger')
                    ->where('slot', $slot)
                    ->exists();
                if ($exists) {
                    continue;
                }
                $this->people->storeItem($employee, ['FingerPrints' => [[
                    'FingerprintID' => $print['id'],
                    'FingerprintData' => $print['data'],
                ]]]);
                $savedFingers++;
            }
        }

        return ['added' => $added, 'faces' => $savedFaces, 'fingers' => $savedFingers];
    }

    /**
     * Copy this person's face and fingerprints onto both the IN and OUT terminals
     * (and this record). Whatever image/finger exists is written to both devices —
     * already-present slots are overwritten. No “missing only” skip.
     *
     * @return array{message: string}
     */
    public function syncEmployee(Employee $employee): array
    {
        if ($employee->is_blocked) {
            throw new RuntimeException('This person is blocked. Unblock them first.');
        }
        $code = trim((string) $employee->employee_code);
        $name = trim((string) $employee->full_name);
        if ($code === '') {
            throw new RuntimeException('This employee has no code to sync.');
        }
        if ($name === '') {
            $name = $code;
        }

        $devices = Device::query()
            ->where('company_id', $employee->company_id)
            ->orderBy('id')
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision()
                && in_array($device->punch_role, [Device::ROLE_IN, Device::ROLE_OUT], true))
            ->sortBy(fn (Device $device) => $device->punch_role === Device::ROLE_IN ? 0 : 1)
            ->values();
        if ($devices->isEmpty()) {
            throw new RuntimeException('Add the IN and OUT terminals before syncing a face or fingerprint.');
        }

        $enroll = app(HikvisionEnroll::class);
        $candidates = [];
        $seenFaces = [];
        $addCandidate = function (?string $bytes) use (&$candidates, &$seenFaces): void {
            if (! is_string($bytes) || $bytes === '') {
                return;
            }
            $hash = sha1($bytes);
            if (isset($seenFaces[$hash])) {
                return;
            }
            $seenFaces[$hash] = true;
            $candidates[] = $bytes;
        };

        $states = [];
        $priorTemplates = [];
        $terminalPrints = [];
        foreach ($devices as $device) {
            $password = $device->terminalPassword();
            if ($password === '') {
                throw new RuntimeException('Set the face terminal password in Devices before syncing.');
            }
            try {
                $person = $this->events->person($device->terminalHost(), $device->terminalUsername(), $password, $code);
            } catch (HikvisionAuthException $exception) {
                throw $exception;
            } catch (\Throwable) {
                $person = null;
            }
            $states[$device->id] = $person;
            if ($person === null) {
                continue;
            }
            if ($person['faces'] > 0) {
                try {
                    $template = $this->events->faceTemplate($device->terminalHost(), $device->terminalUsername(), $password, $code);
                } catch (HikvisionAuthException $exception) {
                    throw $exception;
                } catch (\Throwable) {
                    $template = ['jpeg' => null, 'model' => ''];
                }
                if (is_string($template['jpeg']) && $template['jpeg'] !== '') {
                    $normalized = $enroll->toJpeg($template['jpeg'])
                        ?? (str_starts_with($template['jpeg'], "\xFF\xD8\xFF") ? $template['jpeg'] : null);
                    if ($normalized !== null) {
                        $addCandidate($normalized);
                        $priorTemplates[$device->id] = [
                            'jpeg' => $template['jpeg'],
                            'model' => (string) ($template['model'] ?? ''),
                        ];
                    }
                }
            }
            if ($person['fingers'] > 0) {
                try {
                    foreach ($this->events->fingerprints($device->terminalHost(), $device->terminalUsername(), $password, $code, $person['fingers']) as $print) {
                        $id = (int) $print['id'];
                        $data = trim((string) $print['data']);
                        if ($id >= 1 && $id <= 10 && $data !== '' && ! array_key_exists($id, $terminalPrints)) {
                            $terminalPrints[$id] = $data;
                        }
                    }
                } catch (HikvisionAuthException $exception) {
                    throw $exception;
                } catch (\Throwable) {
                }
            }
        }

        $addCandidate($this->storedFaceBytes($employee, $enroll));
        $addCandidate($this->profilePhotoBytes($employee, $enroll));
        $jpeg = $candidates[0] ?? null;

        $prints = $terminalPrints + $this->storedFingers($employee);
        ksort($prints);

        if ($jpeg === null && $prints === []) {
            throw new RuntimeException('This person has no face or fingerprint on the terminals or on this record.');
        }

        $savedFace = false;
        $savedFingers = 0;
        if ($jpeg !== null) {
            $this->people->storeItem($employee, ['PhotoData' => [base64_encode($jpeg)]]);
            $savedFace = $this->stored($employee, 'face') > 0;
        }
        foreach ($prints as $id => $data) {
            $had = EmployeeCredential::query()
                ->where('employee_id', $employee->id)
                ->where('kind', 'finger')
                ->where('slot', (string) $id)
                ->exists();
            $this->people->storeItem($employee, ['FingerPrints' => [[
                'FingerprintID' => $id,
                'FingerprintData' => $data,
            ]]]);
            if (! $had) {
                $savedFingers++;
            }
        }

        $notes = [];
        $failures = [];
        foreach ($devices as $device) {
            $label = $device->punch_role === Device::ROLE_IN ? 'IN' : 'OUT';
            $gave = [];
            try {
                $enroll->ensureUser($device, $code, $name, null, false);
            } catch (\Throwable $exception) {
                if (($states[$device->id] ?? null) === null) {
                    $failures[] = $label.' user: '.$exception->getMessage();

                    continue;
                }
            }
            if ($candidates !== []) {
                $faceSynced = false;
                $lastError = null;
                foreach ($candidates as $candidate) {
                    try {
                        $enroll->syncFace($device, $code, $candidate);
                        $gave[] = 'the face';
                        $faceSynced = true;
                        break;
                    } catch (\Throwable $exception) {
                        $lastError = $exception->getMessage();
                    }
                }
                if (! $faceSynced) {
                    $prior = $priorTemplates[$device->id] ?? null;
                    if (is_array($prior) && $prior['model'] !== '') {
                        try {
                            $enroll->putSameFace($device, $code, $name, $prior['jpeg'], $prior['model']);
                        } catch (\Throwable) {
                        }
                    }
                    $failures[] = $label.' face: '.($lastError ?: 'Could not sync the face.');
                }
            }
            $added = 0;
            foreach ($prints as $id => $data) {
                try {
                    $enroll->putFinger($device, $code, (int) $id, $data);
                    $added++;
                } catch (\Throwable $exception) {
                    $failures[] = $label.' finger '.$id.': '.$exception->getMessage();
                }
            }
            if ($added > 0) {
                $gave[] = $added.' fingerprint'.($added === 1 ? '' : 's');
            }
            DeviceTerminalUser::query()->updateOrCreate(
                ['device_id' => $device->id, 'user_id' => $code],
                ['name' => $name, 'employee_id' => $employee->id, 'dismissed_at' => null, 'synced_at' => now()],
            );
            $notes[] = $gave === []
                ? $label.' had nothing to write'
                : $label.' got '.implode(' and ', $gave);
        }

        if ($failures !== []) {
            throw new RuntimeException(implode(' ', $failures));
        }

        $this->forgetParityCache($employee);

        $record = [];
        if ($savedFace) {
            $record[] = 'the face';
        }
        if ($savedFingers > 0) {
            $record[] = $savedFingers.' fingerprint'.($savedFingers === 1 ? '' : 's');
        }
        $text = implode('. ', $notes);
        if ($record !== []) {
            $text .= '. This record saved '.implode(' and ', $record);
        }

        return ['message' => $text.'.'];
    }

    /**
     * Compare IN and OUT terminal face & finger counts for each employee.
     *
     * @param  iterable<Employee>  $employees
     * @param  array<int, array<string, int>>  $storedCounts
     * @return array<int, array{status: string, in: array{exists: bool, face: int, finger: int}, out: array{exists: bool, face: int, finger: int}, face_match: bool, finger_match: bool}>
     */
    public function deviceParity(iterable $employees, array $storedCounts = [], bool $fresh = false): array
    {
        $list = collect($employees)->filter(fn ($row) => $row instanceof Employee)->values();
        if ($list->isEmpty()) {
            return [];
        }

        $companyIds = $list->pluck('company_id')->filter()->unique()->values()->all();
        $devices = Device::query()
            ->whereIn('company_id', $companyIds)
            ->orderBy('id')
            ->get()
            ->filter(fn (Device $device) => $device->isHikvision()
                && in_array($device->punch_role, [Device::ROLE_IN, Device::ROLE_OUT], true)
                && $device->terminalPassword() !== '');

        if ($devices->isEmpty()) {
            return [];
        }

        $byCompany = [];
        foreach ($list as $employee) {
            $byCompany[(int) $employee->company_id][] = $employee;
        }

        $enroll = app(HikvisionEnroll::class);
        $result = [];
        foreach ($byCompany as $companyId => $rows) {
            $inDevice = $devices->first(fn (Device $device) => (int) $device->company_id === $companyId && $device->punch_role === Device::ROLE_IN);
            $outDevice = $devices->first(fn (Device $device) => (int) $device->company_id === $companyId && $device->punch_role === Device::ROLE_OUT);
            if (! $inDevice instanceof Device || ! $outDevice instanceof Device) {
                continue;
            }

            $codes = array_values(array_unique(array_filter(array_map(
                fn (Employee $employee) => trim((string) $employee->employee_code),
                $rows,
            ), fn (string $code) => $code !== '')));
            if ($codes === []) {
                continue;
            }

            $inMap = $this->terminalPeopleMap($inDevice, $codes, $enroll, $fresh);
            $outMap = $this->terminalPeopleMap($outDevice, $codes, $enroll, $fresh);

            foreach ($rows as $employee) {
                $code = trim((string) $employee->employee_code);
                if ($code === '' || $inMap === null || $outMap === null) {
                    $result[$employee->id] = [
                        'status' => 'unavailable',
                        'in' => ['exists' => false, 'face' => 0, 'finger' => 0],
                        'out' => ['exists' => false, 'face' => 0, 'finger' => 0],
                        'face_match' => false,
                        'finger_match' => false,
                    ];

                    continue;
                }

                $inRow = $inMap[$code] ?? ['exists' => false, 'face' => 0, 'finger' => 0];
                $outRow = $outMap[$code] ?? ['exists' => false, 'face' => 0, 'finger' => 0];
                $recFace = (int) ($storedCounts[$employee->id]['face'] ?? 0);
                $recFinger = (int) ($storedCounts[$employee->id]['finger'] ?? 0);

                $any = $inRow['face'] > 0
                    || $outRow['face'] > 0
                    || $inRow['finger'] > 0
                    || $outRow['finger'] > 0
                    || $recFace > 0
                    || $recFinger > 0;
                $faceMatch = $inRow['face'] === $outRow['face'] && ($recFace === 0 || $inRow['face'] >= 1);
                $fingerMatch = $inRow['finger'] === $outRow['finger'] && ($recFinger === 0 || $inRow['finger'] >= $recFinger);

                $status = ! $any
                    ? 'missing'
                    : ($faceMatch && $fingerMatch ? 'synced' : 'mismatch');

                $result[$employee->id] = [
                    'status' => $status,
                    'in' => $inRow,
                    'out' => $outRow,
                    'face_match' => $inRow['face'] > 0 && $faceMatch,
                    'finger_match' => $inRow['finger'] > 0 && $fingerMatch,
                ];
            }
        }

        return $result;
    }

    public function forgetParityCache(Employee $employee): void
    {
        $code = trim((string) $employee->employee_code);
        if ($code === '') {
            return;
        }
        $devices = Device::query()
            ->where('company_id', $employee->company_id)
            ->get(['id', 'model', 'register_id', 'punch_role'])
            ->filter(fn (Device $device) => $device->isHikvision()
                && in_array($device->punch_role, [Device::ROLE_IN, Device::ROLE_OUT], true));
        foreach ($devices as $device) {
            Cache::forget($this->parityCacheKey($device->id, $code));
        }
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, array{exists: bool, face: int, finger: int}>|null
     */
    private function terminalPeopleMap(Device $device, array $codes, HikvisionEnroll $enroll, bool $fresh): ?array
    {
        $offlineKey = 'hikvision.parity.offline.'.$device->id;
        if (! $fresh && ! app()->runningUnitTests() && Cache::get($offlineKey)) {
            return null;
        }

        $map = [];
        $missing = [];
        foreach ($codes as $code) {
            $cached = $fresh ? null : Cache::get($this->parityCacheKey($device->id, $code));
            if (is_array($cached)) {
                $map[$code] = $cached;
            } else {
                $missing[] = $code;
            }
        }

        if ($missing === []) {
            return $map;
        }

        if (! $enroll->reachable($device)) {
            if (! app()->runningUnitTests()) {
                Cache::put($offlineKey, true, now()->addSeconds(20));
            }

            return null;
        }

        try {
            $batch = $this->events->peopleBatch(
                $device->terminalHost(),
                $device->terminalUsername(),
                $device->terminalPassword(),
                $missing,
            );
        } catch (HikvisionAuthException) {
            return null;
        }

        if ($batch === null) {
            if (! app()->runningUnitTests()) {
                Cache::put($offlineKey, true, now()->addSeconds(20));
            }

            return null;
        }

        Cache::forget($offlineKey);
        foreach ($missing as $code) {
            $row = $batch[$code] ?? null;
            $entry = $row === null
                ? ['exists' => false, 'face' => 0, 'finger' => 0]
                : ['exists' => true, 'face' => (int) $row['faces'], 'finger' => (int) $row['fingers']];
            $map[$code] = $entry;
            Cache::put($this->parityCacheKey($device->id, $code), $entry, now()->addSeconds(90));
        }

        return $map;
    }

    private function parityCacheKey(int $deviceId, string $code): string
    {
        return 'hikvision.parity.user.'.$deviceId.'.'.sha1($code);
    }

    /**
     * Put the face model that already matches onto the other terminals.
     * The IN terminal is the source when it has a model. Fingerprints are not sent.
     *
     * @param  iterable<Device>  $devices
     */
    public function shareMatchingFace(iterable $devices, string $code, string $name): int
    {
        $code = trim($code);
        $name = trim($name) !== '' ? trim($name) : $code;
        if ($code === '') {
            return 0;
        }

        /** @var Collection<int, Device> $pool */
        $pool = collect($devices)
            ->filter(fn ($device) => $device instanceof Device && $device->isHikvision())
            ->unique('id')
            ->values();
        $origin = null;
        $jpeg = null;
        $model = '';
        foreach ($pool->sortBy(fn (Device $device) => $device->punch_role === Device::ROLE_IN ? 0 : 1)->values() as $device) {
            $found = $this->events->faceTemplate(
                $device->terminalHost(),
                $device->terminalUsername(),
                $device->terminalPassword(),
                $code,
            );
            if ($found['jpeg'] !== null && $found['model'] !== '') {
                $origin = $device;
                $jpeg = $found['jpeg'];
                $model = $found['model'];
                break;
            }
        }
        if (! $origin instanceof Device || ! is_string($jpeg) || $model === '') {
            return 0;
        }

        $enroll = app(HikvisionEnroll::class);
        $written = 0;
        foreach ($pool as $device) {
            if ($device->id === $origin->id) {
                continue;
            }
            $current = $this->events->faceTemplate(
                $device->terminalHost(),
                $device->terminalUsername(),
                $device->terminalPassword(),
                $code,
            );
            if (! $this->sameFaceEngine($model, $current['model'])) {
                continue;
            }
            $enroll->putSameFace($device, $code, $name, $jpeg, $model);
            $written++;
        }

        return $written;
    }

    /**
     * Copy the face model that already matches on one terminal onto another.
     * The picture and the model are written together, and the target is not rebuilt.
     *
     * @return array{restored: int, missing: int, failed: int, total: int}
     */
    public function mirrorFaces(Device $from, Device $to): array
    {
        $enroll = app(HikvisionEnroll::class);
        $people = array_values(array_filter(
            $this->listing($from),
            fn (array $person): bool => trim((string) $person['code']) !== '' && (int) $person['faces'] >= 1,
        ));
        $restored = 0;
        $missing = 0;
        $failed = 0;
        foreach ($people as $person) {
            $code = trim((string) $person['code']);
            if ($code === '' || (int) $person['faces'] < 1) {
                continue;
            }
            $template = $this->events->faceTemplate(
                $from->terminalHost(),
                $from->terminalUsername(),
                $from->terminalPassword(),
                $code,
            );
            $jpeg = $template['jpeg'];
            $model = $template['model'];
            if ($jpeg === null || $model === '') {
                $missing++;

                continue;
            }
            $current = $this->events->faceTemplate(
                $to->terminalHost(),
                $to->terminalUsername(),
                $to->terminalPassword(),
                $code,
            );
            if (! $this->sameFaceEngine($model, $current['model'])) {
                $missing++;

                continue;
            }
            try {
                $enroll->putSameFace($to, $code, trim((string) ($person['name'] ?: $code)), $jpeg, $model);
                $restored++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        return [
            'restored' => $restored,
            'missing' => $missing,
            'failed' => $failed,
            'total' => count($people),
        ];
    }

    private function sameFaceEngine(string $left, string $right): bool
    {
        $from = $this->faceEngine($left);
        $to = $this->faceEngine($right);
        if ($from === '' || $to === '') {
            return true;
        }

        return $from === $to;
    }

    private function faceEngine(string $model): string
    {
        $raw = base64_decode($model, true);
        if (! is_string($raw) || preg_match('/^FR(\d)/', $raw, $match) !== 1) {
            return '';
        }

        return $match[1];
    }

    private function dismissed(Device $device, string $code): bool
    {
        return DeviceTerminalUser::query()
            ->where('device_id', $device->id)
            ->where('user_id', $code)
            ->whereNotNull('dismissed_at')
            ->exists();
    }

    private function profilePhotoBytes(Employee $employee, HikvisionEnroll $enroll): ?string
    {
        $path = trim((string) $employee->photograph_path);
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        return $enroll->toJpeg($bytes) ?? (str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null);
    }

    private function storedFaceBytes(Employee $employee, HikvisionEnroll $enroll): ?string
    {
        $stored = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->where('kind', 'face')
            ->orderBy('slot')
            ->value('content');
        $bytes = is_string($stored) ? StoredImage::bytes($stored) : null;
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        return $enroll->toJpeg($bytes) ?? (str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null);
    }

    /**
     * @return array<int, string>
     */
    private function storedFingers(Employee $employee): array
    {
        $prints = [];
        $rows = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->where('kind', 'finger')
            ->orderBy('slot')
            ->get(['slot', 'content']);
        foreach ($rows as $row) {
            $id = (int) $row->slot;
            $data = trim((string) $row->content);
            if ($id < 1 || $id > 10 || $data === '') {
                continue;
            }
            $prints[$id] = $data;
        }

        return $prints;
    }

    private function stored(Employee $employee, string $kind): int
    {
        return EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->where('kind', $kind)
            ->count();
    }

    private function device(): Device
    {
        $registerId = trim((string) config('hikvision.register_id'));
        $device = Device::query()->get()->first(function (Device $row) use ($registerId): bool {
            return $row->isHikvision() && ($registerId === '' || strcasecmp((string) $row->register_id, $registerId) === 0);
        });
        if ($device) {
            return $device;
        }

        throw new RuntimeException('Add the Hikvision face terminal before copying faces and fingers.');
    }

}
