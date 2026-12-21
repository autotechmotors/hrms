<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendancePunchSkip;
use App\Models\AttendanceRule;
use App\Models\AttendanceSession;
use App\Models\CompanySetting;
use App\Models\Device;
use App\Services\Devices\DeviceSync;
use App\Services\Devices\HikvisionClient;
use App\Services\Devices\HikvisionEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class MissingPunchSyncTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_settings_sync_saves_an_out_scan_that_the_machine_has_and_hrms_does_not(): void
    {
        $org = $this->makeCompany('MPS');
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'ATS018');
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
        ]);

        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'lan_ip' => '192.168.1.156',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'OUT',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'lan_ip' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'device_id' => $in->id,
            'punched_at' => '2026-12-15 08:22:54',
            'direction' => 'in',
            'external_key' => 'in|ats018|dec15',
        ]);

        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            function (string $method, string $url) {
                $out = str_contains($url, '192.168.1.160');

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'AcsEvent' => [
                            'numOfMatches' => $out ? 1 : 0,
                            'responseStatusStrg' => 'OK',
                            'InfoList' => $out ? [[
                                'major' => 5,
                                'minor' => 75,
                                'time' => '2026-12-15T19:23:41+05:30',
                                'name' => 'GANESHKUMAR',
                                'employeeNoString' => 'ATS018',
                                'serialNo' => 991,
                                'currentVerifyMode' => 'face',
                                'attendanceStatus' => 'checkOut',
                            ]] : [],
                        ],
                    ]),
                ];
            }
        )));

        $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertOk()
            ->assertJsonPath('date', '2026-12-15')
            ->assertJsonPath('stored', 1);

        $this->assertTrue(
            AttendancePunch::query()
                ->where('employee_id', $employee->id)
                ->where('direction', 'out')
                ->where('punched_at', '2026-12-15 19:23:41')
                ->exists()
        );

        $day = AttendanceDay::query()
            ->where('employee_id', $employee->id)
            ->whereDate('work_date', '2026-12-15')
            ->first();
        $this->assertNotNull($day);
        $this->assertSame('19:23:41', $day->punch_out);

        $again = $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertOk();
        $this->assertSame(0, (int) $again->json('stored'));
        $this->assertSame(1, AttendancePunch::query()->where('employee_id', $employee->id)->where('direction', 'out')->count());

        $this->actingAsScoped($this->makeUser('manager', $org['company']))
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertForbidden();
    }

    public function test_sync_reads_the_in_door_when_another_device_shares_its_register(): void
    {
        $org = $this->makeCompany('MPI');
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'ATS018');
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
        ]);

        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'lan_ip' => '192.168.1.156',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => '1st Floor',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.154',
            'lan_ip' => '192.168.1.154',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'both',
            'status' => 'online',
        ]);

        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            function (string $method, string $url) {
                $inDoor = str_contains($url, '192.168.1.156');
                $rows = [];
                if ($inDoor) {
                    $rows = [
                        [
                            'major' => 5,
                            'minor' => 6,
                            'time' => '2026-12-04T08:42:08+05:30',
                            'name' => 'GANESHKUMAR',
                            'employeeNoString' => 'ATS018',
                            'serialNo' => 11,
                            'currentVerifyMode' => 'faceOrFpOrCardOrPw',
                        ],
                        [
                            'major' => 5,
                            'minor' => 75,
                            'time' => '2026-12-04T08:50:00+05:30',
                            'name' => 'GANESHKUMAR',
                            'employeeNoString' => 'ATS018',
                            'serialNo' => 12,
                            'currentVerifyMode' => 'face',
                            'attendanceStatus' => 'checkIn',
                        ],
                    ];
                }

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'AcsEvent' => [
                            'numOfMatches' => count($rows),
                            'responseStatusStrg' => 'OK',
                            'InfoList' => $rows,
                        ],
                    ]),
                ];
            }
        )));

        $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-04'])
            ->assertOk()
            ->assertJsonPath('stored', 2);

        $denied = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->where('punched_at', '2026-12-04 08:42:08')
            ->first();
        $this->assertNotNull($denied);
        $this->assertSame($in->id, (int) $denied->device_id);
        $this->assertSame('in', $denied->direction);
        $punch = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->where('punched_at', '2026-12-04 08:50:00')
            ->first();
        $this->assertNotNull($punch);
        $this->assertSame($in->id, (int) $punch->device_id);
        $this->assertSame('in', $punch->direction);
    }

    public function test_sdk_port_8000_is_skipped_and_errors_show_real_cause(): void
    {
        config([
            'hikvision.public_host' => '103.214.226.146',
            'hikvision.port' => 18080,
            'hikvision.terminals.in.port' => 8000,
            'hikvision.terminals.out.port' => 18081,
            'hikvision.terminals.in.password' => 'in-secret',
            'hikvision.terminals.out.password' => 'out-secret',
        ]);
        $in = new Device(['ip_address' => '192.168.1.156', 'port' => 8000, 'punch_role' => 'in']);
        $out = new Device(['ip_address' => '192.168.1.160', 'port' => 8000, 'punch_role' => 'out']);
        $this->assertSame('103.214.226.146:18080', $in->terminalHost());
        $this->assertSame('103.214.226.146:18081', $out->terminalHost());

        config(['hikvision.public_host' => '', 'hikvision.host' => '192.168.1.156']);
        $this->assertSame('192.168.1.156', $in->terminalHost());

        $org = $this->makeCompany('MPE');
        $admin = $this->makeUser('super-admin', $org['company']);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'OUT',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 8000,
            'username' => 'admin',
            'password' => 'out-secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 8000,
            'username' => 'admin',
            'password' => null,
            'punch_role' => 'in',
            'status' => 'online',
        ]);

        // Connection failure reports the real connection error instead of blaming login.
        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            function (): array {
                throw new \RuntimeException('Hikvision connection failed: Connection timed out');
            }
        )));
        $connFail = $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertStatus(422);
        $this->assertStringContainsString('HIK1921681160 (192.168.1.160)', (string) $connFail->json('message'));
        $this->assertStringContainsString('Connection timed out', (string) $connFail->json('message'));
        $this->assertStringNotContainsString('Check the device login', (string) $connFail->json('message'));

        // HTTP 401 reports an authentication error cleanly.
        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            fn (): array => ['status' => 401, 'body' => '']
        )));
        $authFail = $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertStatus(422);
        $this->assertStringContainsString('Check the device username and password', (string) $authFail->json('message'));
    }

    public function test_settings_public_ips_fail_over_and_unforwarded_device_does_not_hijack_in_port(): void
    {
        $org = $this->makeCompany('MPW');
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'ATS018');
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
        ]);

        config([
            'hikvision.public_host' => '',
            'hikvision.host' => '192.168.1.156',
            'hikvision.port' => 18080,
            'hikvision.terminals.in.port' => 18080,
            'hikvision.terminals.out.port' => 18081,
        ]);

        // Reject private / invalid IPs cleanly in Settings.
        $this->actingAsScoped($admin)
            ->put(route('settings.update'), [
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 10,
                'hikvision_public_ips_present' => '1',
                'hikvision_public_ips' => ['192.168.1.50'],
            ])
            ->assertSessionHasErrors('hikvision_public_ips.0');

        // Save multiple public WAN IPs in Settings.
        $this->actingAsScoped($admin)
            ->put(route('settings.update'), [
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 10,
                'hikvision_public_ips_present' => '1',
                'hikvision_public_ips' => ['103.84.105.236', '103.214.226.146', '103.84.105.236'],
            ])
            ->assertRedirect(route('settings.edit'));

        $this->assertSame(
            ['103.84.105.236', '103.214.226.146'],
            CompanySetting::forCompany($org['company']->id)->publicIps()
        );

        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'username' => 'admin',
            'password' => 'in-secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'OUT',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'out-secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        // 3rd device without explicit forwarded port stays LAN-only instead of hijacking 18080 (IN).
        $floor1 = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => '1st Floor 1',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681154',
            'ip_address' => '192.168.1.154',
            'username' => 'admin',
            'password' => 'floor-secret',
            'punch_role' => 'both',
            'status' => 'online',
        ]);

        $this->assertSame('103.84.105.236:18080', $in->terminalHost());
        $this->assertSame('103.84.105.236:18081', $out->terminalHost());
        $this->assertSame('192.168.1.154', $floor1->terminalHost());

        // First WAN IP times out -> client automatically fails over to second saved WAN IP;
        // 192.168.1.154 times out without blocking the successful IN/OUT sync.
        $attempted = [];
        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            function (string $method, string $url) use (&$attempted) {
                $attempted[] = $url;
                if (str_contains($url, '103.84.105.236') || str_contains($url, '192.168.1.154')) {
                    throw new \RuntimeException('Hikvision connection failed: Connection timed out');
                }
                $rows = str_contains($url, '103.214.226.146:18081') ? [[
                    'major' => 5,
                    'minor' => 75,
                    'time' => '2026-12-15T19:23:41+05:30',
                    'name' => 'GANESHKUMAR',
                    'employeeNoString' => 'ATS018',
                    'serialNo' => 991,
                    'currentVerifyMode' => 'face',
                    'attendanceStatus' => 'checkOut',
                ]] : [];

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'AcsEvent' => [
                            'numOfMatches' => count($rows),
                            'responseStatusStrg' => 'OK',
                            'InfoList' => $rows,
                        ],
                    ]),
                ];
            }
        )));

        $response = $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-15'])
            ->assertOk()
            ->assertJsonPath('stored', 1)
            ->assertJsonPath('failed.0', 'HIK1921681154');

        $this->assertStringContainsString('Connection timed out', (string) $response->json('errors.HIK1921681154.message'));
        $this->assertContains('http://103.84.105.236:18080/ISAPI/AccessControl/AcsEvent?format=json', $attempted);
        $this->assertContains('http://103.214.226.146:18080/ISAPI/AccessControl/AcsEvent?format=json', $attempted);
        $this->assertContains('http://103.214.226.146:18081/ISAPI/AccessControl/AcsEvent?format=json', $attempted);
        // Cached working IP stays active on next dial.
        $this->assertSame('103.214.226.146:18080', $in->fresh()->terminalHost());
    }

    public function test_settings_sync_restores_punches_and_sessions_after_a_day_is_deleted_in_hrms(): void
    {
        $org = $this->makeCompany('MPR');
        $admin = $this->makeUser('super-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'ATS018');
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
        ]);

        // Give OUT lower DB ID than IN (matching live order) to ensure IN still processes before OUT.
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'OUT',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'IN',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);

        $this->app->instance(HikvisionEvents::class, new HikvisionEvents(new HikvisionClient(
            function (string $method, string $url) {
                $isOut = str_contains($url, '192.168.1.160');
                $rows = $isOut ? [[
                    'major' => 5,
                    'minor' => 75,
                    'time' => '2026-12-04T19:23:41+05:30',
                    'name' => 'GANESHKUMAR',
                    'employeeNoString' => 'ATS018',
                    'serialNo' => 991,
                    'currentVerifyMode' => 'face',
                    'attendanceStatus' => 'checkOut',
                ]] : [[
                    'major' => 5,
                    'minor' => 75,
                    'time' => '2026-12-04T08:22:54+05:30',
                    'name' => 'GANESHKUMAR',
                    'employeeNoString' => 'ATS018',
                    'serialNo' => 11,
                    'currentVerifyMode' => 'face',
                    'attendanceStatus' => 'checkIn',
                ]];

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'AcsEvent' => [
                            'numOfMatches' => 1,
                            'responseStatusStrg' => 'OK',
                            'InfoList' => $rows,
                        ],
                    ]),
                ];
            }
        )));

        // Initial sync saves both punches.
        $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-04'])
            ->assertOk()
            ->assertJsonPath('stored', 2);

        // User deletes 4 Dec from HRMS (creates AttendancePunchSkip rows and deletes day/session/punches).
        $this->actingAsScoped($admin)
            ->delete(route('attendance.day.destroy', $employee), ['work_date' => '2026-12-04'])
            ->assertRedirect();

        $this->assertSame(0, AttendancePunch::query()->where('employee_id', $employee->id)->count());
        $this->assertSame(2, AttendancePunchSkip::query()->count());
        $this->assertNull(AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-12-04')->first());

        // Normal background receive() still respects skips.
        $bgSaved = app(DeviceSync::class)->receive($in, [
            'RegisterID' => $in->register_id,
            'NotifyInfo' => ['Events' => [[
                'Code' => 'AccessControl',
                'Data' => [
                    'ErrorCode' => 0,
                    'Type' => 'Entry',
                    'RealUTC' => \Carbon\Carbon::parse('2026-12-04 08:22:54', 'Asia/Kolkata')->utc()->timestamp,
                    'UserID' => 'ATS018',
                    'UserName' => 'GANESHKUMAR',
                    'SN' => $in->register_id,
                ],
            ]]],
        ], '11', null);
        $this->assertSame(0, $bgSaved['saved']);

        // Settings -> Sync missing punches ignores/clears skips and restores BOTH IN & OUT on 4 Dec!
        $this->actingAsScoped($admin)
            ->postJson(route('settings.sync-missing-punches'), ['date' => '2026-12-04'])
            ->assertOk()
            ->assertJsonPath('stored', 2);

        $this->assertSame(0, AttendancePunchSkip::query()->count());
        $this->assertSame(2, AttendancePunch::query()->where('employee_id', $employee->id)->count());
        $day = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-12-04')->firstOrFail();
        $this->assertSame('08:22:54', $day->punch_in);
        $this->assertSame('19:23:41', $day->punch_out);
        $this->assertSame('device', $day->source);
        $this->assertSame(1, AttendanceSession::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-12-04')->count());
    }
}
