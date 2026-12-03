<?php

namespace App\Services\Devices;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\Device;
use App\Models\Employee;
use App\Services\Operations\GatePassAccess;
use Illuminate\Support\Str;
use RuntimeException;

class TerminalPunch
{
    public function __construct(private readonly HikvisionClient $client) {}

    /**
     * Record the same punch a successful face scan on the IN or OUT terminal would record.
     * The door relay opens only when asked.
     *
     * @return array{direction: string, at: string, date: string, door: bool, door_requested: bool, device: string, manual: bool}
     */
    public function record(Employee $employee, string $direction, bool $openDoor): array
    {
        $device = $this->terminal($employee, $direction);
        if (! $device) {
            throw new RuntimeException($direction === 'out'
                ? 'No OUT face terminal is saved for this company.'
                : 'No IN face terminal is saved for this company.');
        }

        $at = now('Asia/Kolkata');
        $punch = AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $device->id,
            'punched_at' => $at,
            'direction' => $direction,
            'external_key' => 'desk|'.$device->id.'|'.$employee->id.'|'.Str::uuid(),
        ]);

        $allowed = app(GatePassAccess::class)->attachPunch($employee, $punch->fresh(), $device);
        if (! $allowed) {
            $punch->delete();
            throw new RuntimeException('That face terminal would not accept this scan.');
        }

        app(DeviceSync::class)->rebuild($employee, $at->copy()->startOfDay());

        $opened = false;
        if ($openDoor) {
            $opened = $this->openDoor($device);
        }

        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', $at->toDateString())
            ->first();

        DeviceLog::moment('desk '.$direction.' '.$employee->employee_code, [
            'device' => $device->register_id,
            'employee_id' => $employee->id,
            'door' => $openDoor ? ($opened ? 'open' : 'failed') : 'skipped',
        ]);

        return [
            'direction' => $direction,
            'at' => $at->format('h:i:s A'),
            'date' => $at->toDateString(),
            'door' => $opened,
            'door_requested' => $openDoor,
            'device' => (string) $device->name,
            'manual' => $day?->source === 'manual',
        ];
    }

    private function terminal(Employee $employee, string $direction): ?Device
    {
        $role = $direction === 'out' ? Device::ROLE_OUT : Device::ROLE_IN;

        return Device::query()
            ->where('company_id', $employee->company_id)
            ->where('punch_role', $role)
            ->orderBy('id')
            ->get()
            ->first(fn (Device $device) => $device->isHikvision() && $device->recordsAttendance() && ! $device->isGate());
    }

    private function openDoor(Device $device): bool
    {
        $host = $device->terminalHost();
        $username = $device->terminalUsername();
        $password = $device->terminalPassword();
        if ($host === '' || $username === '' || $password === '') {
            return false;
        }

        $url = $this->baseUrl($host).'/ISAPI/AccessControl/RemoteControl/door/1';
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<RemoteControlDoor version="2.0" xmlns="http://www.isapi.org/ver20/XMLSchema">'
            .'<cmd>open</cmd></RemoteControlDoor>';

        try {
            $response = $this->client->call('PUT', $url, $username, $password, $xml, 8);
        } catch (\Throwable) {
            return false;
        }

        if ($response['status'] !== 200) {
            return false;
        }

        $body = $response['body'];
        if (preg_match('/"statusCode"\s*:\s*(\d+)/', $body, $match) || preg_match('/<statusCode>(\d+)<\/statusCode>/', $body, $match)) {
            return (int) $match[1] === 1;
        }

        return true;
    }

    private function baseUrl(string $host): string
    {
        $host = trim($host);
        if (! str_starts_with($host, 'http://') && ! str_starts_with($host, 'https://')) {
            $host = 'http://'.$host;
        }

        return rtrim($host, '/');
    }
}
