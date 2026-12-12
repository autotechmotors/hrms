<?php

namespace App\Services\Devices;

use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Support\StoredImage;
use Illuminate\Support\Collection;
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

        $jpeg = null;
        $prints = $this->storedFingers($employee);
        foreach ($devices as $device) {
            $password = $device->terminalPassword();
            if ($password === '') {
                throw new RuntimeException('Set the face terminal password in Devices before syncing.');
            }
            $person = $this->events->person($device->terminalHost(), $device->terminalUsername(), $password, $code);
            if ($person === null) {
                continue;
            }
            if ($person['faces'] > 0) {
                $template = $this->events->faceTemplate($device->terminalHost(), $device->terminalUsername(), $password, $code);
                if ($jpeg === null && is_string($template['jpeg']) && str_starts_with($template['jpeg'], "\xFF\xD8\xFF")) {
                    $jpeg = $template['jpeg'];
                }
            }
            if ($person['fingers'] > 0) {
                foreach ($this->events->fingerprints($device->terminalHost(), $device->terminalUsername(), $password, $code, $person['fingers']) as $print) {
                    $id = (int) $print['id'];
                    $data = trim((string) $print['data']);
                    if ($id >= 1 && $id <= 10 && $data !== '' && ! array_key_exists($id, $prints)) {
                        $prints[$id] = $data;
                    }
                }
            }
        }
        if ($jpeg === null) {
            $jpeg = $this->faceBytes($employee);
        }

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

        $enroll = app(HikvisionEnroll::class);
        $notes = [];
        $failures = [];
        foreach ($devices as $device) {
            $label = $device->punch_role === Device::ROLE_IN ? 'IN' : 'OUT';
            $gave = [];
            try {
                $enroll->ensureUser($device, $code, $name, null, false);
            } catch (\Throwable $exception) {
                $failures[] = $label.' user: '.$exception->getMessage();

                continue;
            }
            if ($jpeg !== null) {
                try {
                    $enroll->syncFace($device, $code, $jpeg);
                    $gave[] = 'the face';
                } catch (\Throwable $exception) {
                    $retried = false;
                    if ($label === 'OUT') {
                        $fromIn = $this->faceFromRole($devices, $code, Device::ROLE_IN);
                        if (is_string($fromIn) && $fromIn !== '' && $fromIn !== $jpeg) {
                            try {
                                $enroll->syncFace($device, $code, $fromIn);
                                $jpeg = $fromIn;
                                $gave[] = 'the face';
                                $retried = true;
                            } catch (\Throwable) {
                            }
                        }
                    }
                    if (! $retried) {
                        $failures[] = $label.' face: '.$exception->getMessage();
                    }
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
            $notes[] = $gave === []
                ? $label.' had nothing to write'
                : $label.' got '.implode(' and ', $gave);
        }

        if ($failures !== []) {
            throw new RuntimeException(implode(' ', $failures));
        }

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

    private function faceBytes(Employee $employee): ?string
    {
        $stored = $this->storedFaceBytes($employee);
        if ($stored !== null) {
            return $stored;
        }

        $path = trim((string) $employee->photograph_path);
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);

        return is_string($bytes) && str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null;
    }

    /**
     * @param  Collection<int, Device>  $devices
     */
    private function faceFromRole(Collection $devices, string $code, string $role): ?string
    {
        $device = $devices->first(fn (Device $row) => $row->punch_role === $role);
        if (! $device instanceof Device) {
            return null;
        }
        $password = $device->terminalPassword();
        if ($password === '') {
            return null;
        }
        try {
            $template = $this->events->faceTemplate(
                $device->terminalHost(),
                $device->terminalUsername(),
                $password,
                $code,
            );
        } catch (\Throwable) {
            return null;
        }

        return is_string($template['jpeg']) && str_starts_with($template['jpeg'], "\xFF\xD8\xFF")
            ? $template['jpeg']
            : null;
    }

    private function storedFaceBytes(Employee $employee): ?string
    {
        $stored = EmployeeCredential::query()
            ->where('employee_id', $employee->id)
            ->where('kind', 'face')
            ->orderBy('slot')
            ->value('content');
        $bytes = is_string($stored) ? base64_decode($stored, true) : false;

        return is_string($bytes) && str_starts_with($bytes, "\xFF\xD8\xFF") ? $bytes : null;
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
