<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\Device;
use App\Services\Devices\HikvisionClient;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class TerminalTestPunchTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Carbon::setTestNow(Carbon::parse('2026-12-03 11:40:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_a_super_admin_can_punch_from_the_attendance_page(): void
    {
        $org = $this->makeCompany('TP1');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'TP01');
        $this->terminals($employee->company_id);

        $this->actingAsScoped($hr)
            ->get(route('attendance.show', $employee))
            ->assertOk()
            ->assertDontSee('Punch IN');

        $this->actingAsScoped($hr)
            ->postJson(route('attendance.test-punch', $employee), [
                'direction' => 'in',
                'open_door' => 0,
            ])
            ->assertForbidden();

        $this->actingAsScoped($admin)
            ->get(route('attendance.show', $employee))
            ->assertOk()
            ->assertSee('Punch IN')
            ->assertSee('Punch OUT')
            ->assertSee('Entry only')
            ->assertSee('Open door');
    }

    public function test_a_desk_punch_records_like_the_face_terminal_and_opens_the_door_only_when_asked(): void
    {
        $org = $this->makeCompany('TP2');
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'TP02');
        [$in, $out] = $this->terminals($employee->company_id);
        $calls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$calls) {
            $calls[] = $method.' '.$url;

            return ['status' => 200, 'body' => '<statusCode>1</statusCode>'];
        }));

        $this->actingAsScoped($admin)
            ->postJson(route('attendance.test-punch', $employee), [
                'direction' => 'in',
                'open_door' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('door', false)
            ->assertJsonPath('door_requested', false);

        $this->assertSame([], $calls);
        $punch = AttendancePunch::query()->where('employee_id', $employee->id)->first();
        $this->assertSame($in->id, $punch->device_id);
        $this->assertSame('in', $punch->direction);
        $day = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-12-03')->first();
        $this->assertSame('11:40:00', $day->punch_in);
        $this->assertNull($day->punch_out);
        $this->assertSame('device', $day->source);

        $this->actingAsScoped($admin)
            ->postJson(route('attendance.test-punch', $employee), [
                'direction' => 'out',
                'open_door' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('door', true)
            ->assertJsonPath('message', 'Punch OUT saved at 11:40:00 AM. The OUT door opened.');

        $this->assertCount(1, $calls);
        $this->assertStringStartsWith('PUT ', $calls[0]);
        $this->assertStringContainsString('/ISAPI/AccessControl/RemoteControl/door/1', $calls[0]);
        $outPunch = AttendancePunch::query()->where('employee_id', $employee->id)->where('direction', 'out')->first();
        $this->assertSame($out->id, $outPunch->device_id);
        $this->assertSame('11:40:00', $day->fresh()->punch_out);
        $this->assertSame('device', $day->fresh()->source);
    }

    /**
     * @return array{0: Device, 1: Device}
     */
    private function terminals(int $companyId): array
    {
        Device::query()->create([
            'company_id' => $companyId,
            'name' => 'Gate',
            'register_id' => 'HIKGATE',
            'ip_address' => '192.168.1.161',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'gate_kind' => 'gate',
        ]);
        $in = Device::query()->create([
            'company_id' => $companyId,
            'name' => 'IN',
            'register_id' => 'HIKIN',
            'ip_address' => '192.168.1.156',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'gate_kind' => 'attendance',
        ]);
        $out = Device::query()->create([
            'company_id' => $companyId,
            'name' => 'OUT',
            'register_id' => 'HIKOUT',
            'ip_address' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'gate_kind' => 'attendance',
        ]);

        return [$in, $out];
    }
}
