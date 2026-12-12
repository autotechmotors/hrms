<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceRule;
use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Models\Employee;
use App\Models\EmployeeCredential;
use App\Services\Devices\DevicePeople;
use App\Services\Devices\DeviceRoster;
use App\Services\Devices\DeviceSync;
use App\Services\Devices\EmployeePush;
use App\Services\Devices\FaceAccess;
use App\Services\Devices\HikvisionAttendance;
use App\Services\Devices\HikvisionAuthException;
use App\Services\Devices\HikvisionClient;
use App\Services\Devices\HikvisionCredentials;
use App\Services\Devices\HikvisionEnroll;
use App\Services\Devices\HikvisionEvents;
use App\Services\Devices\HikvisionJobs;
use App\Services\Devices\KeepOutRoster;
use App\Services\Devices\PunchForward;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class HikvisionAttendanceTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['hikvision.port' => null]);
    }

    public function test_a_hikvision_face_scan_is_stored_and_forwarded_like_a_device_event(): void
    {
        Http::fake(['https://hrms.example/device-events' => Http::response(['saved' => 1, 'pending' => false])]);
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
            'devices.forward_url' => 'https://hrms.example/device-events',
            'devices.forward_token' => 'secret-token',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'model' => 'Hikvision',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'unknown',
        ]);
        $jpeg = base64_encode(base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q=='));

        $attendance = $this->attendance(function () use ($jpeg) {
            return [
                'status' => 200,
                'body' => json_encode([
                    'AcsEvent' => [
                        'numOfMatches' => 3,
                        'responseStatusStrg' => 'OK',
                        'InfoList' => [
                            [
                                'major' => 5,
                                'minor' => 75,
                                'time' => '2026-11-03T09:15:00+05:30',
                                'name' => 'New Person',
                                'employeeNoString' => '900001',
                                'serialNo' => 21,
                                'currentVerifyMode' => 'face',
                                'attendanceStatus' => 'checkIn',
                                'pictureData' => $jpeg,
                            ],
                            [
                                'major' => 5,
                                'minor' => 76,
                                'time' => '2026-11-03T09:16:00+05:30',
                                'name' => 'New Person',
                                'employeeNoString' => '900001',
                                'serialNo' => 22,
                                'currentVerifyMode' => 'face',
                            ],
                            [
                                'major' => 5,
                                'minor' => 1,
                                'time' => '2026-11-03T09:17:00+05:30',
                                'name' => 'New Person',
                                'employeeNoString' => '900001',
                                'serialNo' => 23,
                                'currentVerifyMode' => 'card',
                            ],
                        ],
                    ],
                ]),
            ];
        });

        $this->assertSame(['stored' => 1, 'held' => 0, 'added' => 0, 'paused' => false], $attendance->pull());
        $punch = AttendancePunch::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame('2026-11-03 09:15:00', $punch->punched_at->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'));
        $this->assertNotNull($punch->image);
        $this->assertSame(1, AttendancePunch::query()->count());

        Http::assertSent(function ($request) {
            return $request->url() === 'https://hrms.example/device-events'
                && $request->hasHeader('X-Device-Token', 'secret-token')
                && $request['register_id'] === 'HIK1921681156'
                && $request['seq'] === '21'
                && $request['event']['Code'] === 'AccessControl'
                && $request['event']['Data']['UserID'] === '900001'
                && $request['event']['Data']['Type'] === 'Entry'
                && (int) $request['event']['Data']['ErrorCode'] === 0;
        });

        $this->assertSame(['stored' => 0, 'held' => 0, 'added' => 0, 'paused' => false], $attendance->pull());
        $this->assertSame(1, AttendancePunch::query()->count());
        Http::assertSentCount(1);
    }

    public function test_a_new_face_adds_the_employee_and_then_stores_the_punch(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
            'devices.forward_url' => '',
            'devices.forward_token' => '',
        ]);
        Cache::flush();
        $org = $this->makeCompany('HIK');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);

        $attendance = $this->attendance(function () {
            return [
                'status' => 200,
                'body' => json_encode([
                    'AcsEvent' => [
                        'numOfMatches' => 1,
                        'responseStatusStrg' => 'OK',
                        'InfoList' => [[
                            'major' => 5,
                            'minor' => 75,
                            'time' => '2026-11-03T09:15:00+05:30',
                            'name' => 'Ramesh Patel',
                            'employeeNoString' => 'AT7D149',
                            'serialNo' => 21,
                            'currentVerifyMode' => 'face',
                        ]],
                    ],
                ]),
            ];
        });

        $this->assertSame(['stored' => 1, 'held' => 0, 'added' => 1, 'paused' => false], $attendance->pull());
        $employee = Employee::query()->where('employee_code', 'AT7D149')->firstOrFail();
        $this->assertSame('Ramesh', $employee->first_name);
        $this->assertSame('Patel', $employee->last_name);
        $this->assertSame(1, AttendancePunch::query()->where('employee_id', $employee->id)->count());
    }

    public function test_a_person_enrolled_on_the_terminal_today_is_added_in_hrms(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
            'devices.forward_url' => '',
            'devices.forward_token' => '',
        ]);
        Cache::flush();
        $org = $this->makeCompany('HIK');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');

        $attendance = $this->attendance(function (string $method, string $url) use ($jpeg) {
            if (str_contains($url, 'UserInfo/Search')) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'UserInfoSearch' => [
                            'responseStatusStrg' => 'OK',
                            'numOfMatches' => 1,
                            'UserInfo' => [[
                                'employeeNo' => 'Aut00741',
                                'name' => 'Darshit Goti',
                                'numOfFace' => 1,
                                'Valid' => ['beginTime' => now()->timezone('Asia/Kolkata')->toDateString().'T00:00:00'],
                                'faceURL' => 'http://192.168.1.156/enrolled.jpg',
                            ]],
                        ],
                    ]),
                ];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return [
                'status' => 200,
                'body' => json_encode(['AcsEvent' => ['numOfMatches' => 0, 'responseStatusStrg' => 'OK', 'InfoList' => []]]),
            ];
        });

        $this->assertSame(1, $attendance->pull()['added']);
        $employee = Employee::query()->where('employee_code', 'Aut00741')->firstOrFail();
        $this->assertSame('Darshit', $employee->first_name);
        $this->assertSame('Goti', $employee->last_name);
        $this->assertNotNull($employee->photograph_path);
        $this->assertDatabaseHas('device_terminal_users', [
            'user_id' => 'Aut00741',
            'employee_id' => $employee->id,
        ]);
    }

    public function test_an_unchanged_terminal_user_count_skips_the_full_user_list(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
            'devices.forward_url' => '',
            'devices.forward_token' => '',
        ]);
        Cache::flush();
        $org = $this->makeCompany('HIK');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $searches = 0;
        $attendance = $this->attendance(function (string $method, string $url) use (&$searches) {
            if (str_contains($url, 'UserInfo/Count')) {
                return ['status' => 200, 'body' => json_encode(['UserInfoCount' => ['userNumber' => 1]])];
            }
            if (str_contains($url, 'UserInfo/Search')) {
                $searches++;

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'UserInfoSearch' => [
                            'responseStatusStrg' => 'OK',
                            'numOfMatches' => 1,
                            'UserInfo' => [[
                                'employeeNo' => 'Aut00741',
                                'name' => 'Darshit Goti',
                                'Valid' => ['beginTime' => now()->timezone('Asia/Kolkata')->toDateString().'T00:00:00'],
                            ]],
                        ],
                    ]),
                ];
            }

            return [
                'status' => 200,
                'body' => json_encode(['AcsEvent' => ['numOfMatches' => 0, 'responseStatusStrg' => 'OK', 'InfoList' => []]]),
            ];
        });

        $this->assertSame(1, $attendance->pull()['added']);
        $this->assertSame(0, $attendance->pull()['added']);
        $this->assertSame(1, $searches);
    }

    public function test_a_face_button_captures_on_the_hikvision_terminal_and_stores_it(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0007');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $urls = [];
        $capture = null;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$urls, &$capture, $jpeg) {
            $urls[] = $method.' '.$url;
            if (str_contains($url, 'CaptureFaceData')) {
                $capture = $body;

                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://192.168.1.156/face.jpg', 'captureProgress' => 100]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        $result = app(EmployeePush::class)->collect($employee, 'face');

        $this->assertSame(1, $result['devices']);
        $this->assertSame('Face saved on Gate.', $result['message']);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'face']);
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, 'UserInfo/Record')));
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'format=json')));
        $this->assertIsString($capture);
        $this->assertStringContainsString('<CaptureFaceDataCond', $capture);
        $this->assertStringContainsString('<dataType>binary</dataType>', $capture);
        $this->assertStringContainsString('<employeeNo>AT0007</employeeNo>', $capture);
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, 'FaceDataRecord')));
    }

    public function test_a_face_added_on_one_terminal_is_copied_to_the_other(): void
    {
        config([
            'hikvision.public_host' => '',
            'hikvision.host' => '192.168.1.156',
            'hikvision.port' => null,
            'hikvision.terminals.in.port' => null,
            'hikvision.terminals.out.port' => null,
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0008');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'HIK1921681156',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'punch_role' => 'out',
            'gate_kind' => 'attendance',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls, $jpeg) {
            $urls[] = $url;
            if (str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'capabilities')) {
                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://192.168.1.156/face.jpg', 'captureProgress' => 100]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        $result = app(EmployeePush::class)->collect($employee, 'face', null, $in);

        $this->assertStringContainsString('Copied to Hikvision-(OUT).', $result['message']);
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, '192.168.1.160') && str_contains($url, 'FaceDataRecord')));
        $blocked = app(FaceAccess::class)->gateTerminals($org['company']->id);
        $this->assertCount(1, $blocked);
        $this->assertSame('out', $blocked->first()->punch_role);
        $this->assertSame(1, EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->count());
        $this->assertSame('0', EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->value('slot'));
    }

    public function test_a_terminal_that_refuses_the_picture_still_receives_the_face(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $posts = 0;
        $finger = null;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$posts, &$finger) {
            if (str_contains($url, 'FingerPrint/SetUp')) {
                $finger = $body;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FaceDataRecord') && $method === 'POST') {
                $posts++;
                if ($posts === 1) {
                    return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'saveFacePic'])];
                }
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        app(HikvisionEnroll::class)->storeProfile($device, 'PL05', 'Nilesh Rana', null, base64_encode("\xFF\xD8\xFF\xD9"), [
            ['id' => 3, 'data' => base64_encode('finger-3')],
        ]);

        $this->assertGreaterThanOrEqual(1, $posts);
        $this->assertIsArray($finger);
        $this->assertSame(3, data_get($finger, 'FingerPrintCfg.fingerPrintID'));
    }

    public function test_a_sync_copies_the_working_face_model_and_leaves_fingers_alone(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $this->makeEmployee($org, '900001');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        Cache::put('hikvision.roster.'.$out->id, [[
            'code' => '900001',
            'name' => 'Nilesh Rana',
            'faces' => 1,
            'fingers' => 1,
        ]], now()->addMinutes(30));
        $jpeg = "\xFF\xD8\xFF\xD9";
        $faces = [];
        $fingers = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$faces, &$fingers, $jpeg) {
            if (str_contains($url, 'FingerPrint/SetUp') || str_contains($url, 'FingerPrint/Record')) {
                $fingers[] = $url;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FDSearch')) {
                $faceUrl = str_contains($url, '192.168.1.156')
                    ? 'http://192.168.1.156/face.jpg'
                    : 'http://192.168.1.160/face.jpg';

                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => $faceUrl,
                    'modelData' => str_contains($url, '192.168.1.156') ? 'MODELDATA' : '',
                ]]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                $faces[] = ['url' => $url, 'body' => $body];

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $result = app(DeviceRoster::class)->syncBatch($out, 0, 3);

        $this->assertSame(1, $result['copied']);
        $this->assertSame(0, $result['failed']);
        $this->assertCount(1, $faces);
        $this->assertStringContainsString('192.168.1.160', $faces[0]['url']);
        $this->assertStringContainsString('MODELDATA', (string) $faces[0]['body']);
        $this->assertSame([], $fingers);
        $this->assertNotNull($in->id);
    }

    public function test_a_newer_face_model_is_not_written_onto_the_older_terminal(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $writes = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$writes) {
            if (str_contains($url, 'FDSearch')) {
                $model = str_contains($url, '192.168.1.156')
                    ? base64_encode('FR800006'.str_repeat('A', 16))
                    : base64_encode('FR700006'.str_repeat('B', 16));

                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => $model,
                ]]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => "\xFF\xD8\xFF\xD9"];
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                $writes[] = $url;
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $written = app(HikvisionCredentials::class)->shareMatchingFace(
            [$in, $out],
            'ATX057',
            'Nilesh',
        );

        $this->assertSame(0, $written);
        $this->assertSame([], $writes);
    }

    public function test_blocking_an_out_user_changes_only_the_person_type(): void
    {
        config(['hikvision.password' => 'secret']);
        $org = $this->makeCompany('HIK');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $method.' '.$url;

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        app(HikvisionEnroll::class)->setUserType($device, 'ATX057', 'Nilesh', 'blackList');

        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, 'UserInfo/SetUp')));
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, 'UserInfo/Modify')));
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, 'FaceDataRecord') || str_contains($url, 'FingerPrint')));
    }

    public function test_an_existing_face_keeps_the_same_model_on_the_other_terminal(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $written = null;
        $modeled = false;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$written, &$modeled) {
            if (str_contains($url, 'manualModeling')) {
                $modeled = true;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FaceDataRecord') && $method === 'POST') {
                return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'saveFacePic'])];
            }
            if (str_contains($url, 'FDSetUp') && $method === 'PUT') {
                $written = $body;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        app(HikvisionEnroll::class)->putSameFace($device, 'PL05', 'Nilesh Rana', "\xFF\xD8\xFF\xD9", 'MODELDATA');

        $this->assertIsString($written);
        $this->assertStringContainsString('MODELDATA', $written);
        $this->assertFalse($modeled);
    }

    public function test_an_out_terminal_keeps_a_raw_photo_when_the_url_capture_is_empty(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0011');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $captures = 0;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$captures, $jpeg) {
            if (str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'capabilities')) {
                $captures++;

                return $captures === 1
                    ? ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'CaptureFaceData' => ['captureProgress' => 0]])]
                    : ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        $result = app(EmployeePush::class)->collect($employee, 'face', null, $device);

        $this->assertSame(1, $result['devices']);
        $this->assertSame(2, $captures);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'face']);
    }

    public function test_an_out_terminal_downloads_its_photo_through_the_open_port(): void
    {
        config([
            'hikvision.public_host' => '103.214.226.146',
            'hikvision.host' => '192.168.1.156',
            'hikvision.port' => 18080,
            'hikvision.terminals.out.port' => 18081,
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0012');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls, $jpeg) {
            $urls[] = $url;
            if (str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'capabilities')) {
                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://192.168.1.160/face.jpg', 'captureProgress' => 100]])];
            }
            if ($method === 'GET' && str_contains($url, 'face.jpg')) {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        app(EmployeePush::class)->collect($employee, 'face', null, $device);

        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_starts_with($url, 'http://103.214.226.146:18081/face.jpg')));
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, '192.168.1.160')));
    }

    public function test_an_out_terminal_keeps_the_face_when_the_camera_answers_without_a_photo(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0013');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use ($jpeg) {
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [['faceURL' => 'http://192.168.1.160/saved.jpg']]])];
            }
            if ($method === 'GET' && str_contains($url, 'saved.jpg')) {
                return ['status' => 200, 'body' => $jpeg];
            }
            if (str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'capabilities')) {
                return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        $result = app(EmployeePush::class)->collect($employee, 'face', null, $device);

        $this->assertSame(1, $result['devices']);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'face']);
    }

    public function test_a_face_button_opens_the_camera_without_rewriting_an_existing_person(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0010');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        DeviceTerminalUser::query()->create([
            'device_id' => $device->id,
            'user_id' => 'AT0010',
            'name' => 'Neha Bonsal',
            'employee_id' => $employee->id,
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls, $jpeg) {
            $urls[] = $method.' '.$url;
            if (str_contains($url, 'CaptureFaceData')) {
                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://192.168.1.156/face.jpg', 'captureProgress' => 100]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        app(EmployeePush::class)->collect($employee, 'face');

        $this->assertStringContainsString('CaptureFaceData', $urls[0]);
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, 'UserInfo')));
    }

    public function test_saving_an_employee_adds_that_person_on_the_hikvision_terminal(): void
    {
        config([
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0099');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $records = 0;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$records) {
            if (str_contains($url, 'UserInfo/Record')) {
                $records++;
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        $push = app(EmployeePush::class);
        $this->assertSame(0, $push->sync($employee));
        $this->assertSame(0, $records);
        $this->assertSame(1, $push->saveToTerminals($employee));
        $this->assertSame(1, $records);
        $this->assertDatabaseHas('device_terminal_users', [
            'user_id' => 'AT0099',
            'employee_id' => $employee->id,
        ]);
    }

    public function test_devices_sync_keeps_hikvision_on_isapi(): void
    {
        $org = $this->makeCompany('HIK');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Face',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);

        $this->assertSame(
            'Face: Hikvision people 0',
            app(DeviceSync::class)->run($device),
        );
    }

    public function test_a_refused_hikvision_login_is_not_retried_immediately(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'wrong',
            'devices.forward_url' => '',
            'devices.forward_token' => '',
        ]);
        Cache::flush();
        $calls = 0;
        $attendance = $this->attendance(function () use (&$calls) {
            $calls++;

            return ['status' => 401, 'body' => ''];
        });

        try {
            $attendance->pull();
            $this->fail('A refused login should stop the pull.');
        } catch (HikvisionAuthException) {
            $this->assertSame(2, $calls);
        }

        $this->assertSame(['stored' => 0, 'held' => 0, 'added' => 0, 'paused' => true], $attendance->pull());
        $this->assertSame(2, $calls);
    }

    public function test_a_face_scan_posted_by_the_terminal_is_stored_on_this_server(): void
    {
        config(['devices.forward_token' => 'secrettoken', 'hikvision.register_id' => 'HIK1921681156']);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $json = json_encode([
            'ipAddress' => '192.168.1.156',
            'dateTime' => '2026-11-03T13:24:05+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'majorEventType' => 5,
                'subEventType' => 75,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 88,
                'currentVerifyMode' => 'face',
                'attendanceStatus' => 'checkIn',
            ],
        ]);
        $boundary = '----HikBound';
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"event_log\"\r\nContent-Type: application/json\r\n\r\n{$json}\r\n--{$boundary}\r\nContent-Disposition: form-data; name=\"Picture\"; filename=\"Picture.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n{$jpeg}\r\n--{$boundary}--\r\n";

        $this->call('POST', '/hikvision-events/secrettoken', [], [], [], [
            'CONTENT_TYPE' => 'multipart/form-data; boundary='.$boundary,
        ], $body)
            ->assertOk()
            ->assertJson(['saved' => 1, 'pending' => false]);

        $punch = AttendancePunch::query()->first();
        $this->assertNotNull($punch);
        $this->assertSame($employee->id, $punch->employee_id);
        $this->assertSame('in', $punch->direction);
        $this->assertSame('2026-11-03 13:24:05', $punch->punched_at->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'));
        $this->assertNotNull($punch->image);

        $this->call('POST', '/hikvision-events/secrettoken', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['eventType' => 'heartBeat', 'dateTime' => '2026-11-03T13:25:00+05:30']))
            ->assertOk()
            ->assertJson(['saved' => 0, 'ignored' => true]);

        $this->call('POST', '/hikvision-events/secrettoken', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'dateTime' => '2026-11-03T13:26:00+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 75,
                'employeeNoString' => 'missing-person',
                'name' => 'Nobody',
                'serialNo' => 89,
                'currentVerifyMode' => 'face',
            ],
        ]))
            ->assertOk()
            ->assertJson(['saved' => 0, 'pending' => true]);

        $this->assertSame(1, AttendancePunch::query()->count());
        $this->postJson('/hikvision-events/wrongtoken', [])->assertUnauthorized();
        $this->get('/hikvision-events/secrettoken')->assertOk()->assertSee('Hikvision event receiver is running.');
    }

    public function test_a_face_scan_keeps_the_punch_and_drops_the_selfie_when_storage_is_off(): void
    {
        config(['devices.forward_token' => 'secrettoken', 'hikvision.register_id' => 'HIK1921681156']);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
            'store_selfie' => false,
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $json = json_encode([
            'ipAddress' => '192.168.1.156',
            'dateTime' => '2026-11-03T13:24:05+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'majorEventType' => 5,
                'subEventType' => 75,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 88,
                'currentVerifyMode' => 'face',
                'attendanceStatus' => 'checkIn',
            ],
        ]);
        $boundary = '----HikBound';
        $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"event_log\"\r\nContent-Type: application/json\r\n\r\n{$json}\r\n--{$boundary}\r\nContent-Disposition: form-data; name=\"Picture\"; filename=\"Picture.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n{$jpeg}\r\n--{$boundary}--\r\n";

        $this->call('POST', '/hikvision-events/secrettoken', [], [], [], [
            'CONTENT_TYPE' => 'multipart/form-data; boundary='.$boundary,
        ], $body)
            ->assertOk()
            ->assertJson(['saved' => 1, 'pending' => false]);

        $punch = AttendancePunch::query()->where('employee_id', $employee->id)->first();
        $this->assertNotNull($punch);
        $this->assertNull($punch->image);
    }

    public function test_a_terminal_directory_is_added_on_this_server_without_passwords(): void
    {
        config(['devices.forward_token' => 'secrettoken', 'hikvision.register_id' => 'HIK1921681156']);
        $org = $this->makeCompany('HIK');
        $this->makeEmployee($org, '900001');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);

        $this->postJson('/hikvision-events/secrettoken/people', [
            'people' => [
                ['code' => '900001', 'name' => 'New Person'],
                ['code' => '900002', 'name' => 'Second Person'],
            ],
        ])->assertOk()->assertJson(['added' => 1, 'existing' => 1]);

        $this->assertDatabaseHas('employees', [
            'employee_code' => '900002',
            'first_name' => 'Second',
            'last_name' => 'Person',
        ]);
        $this->postJson('/hikvision-events/wrongtoken/people', ['people' => [['code' => '1', 'name' => 'A']]])
            ->assertUnauthorized();
    }

    public function test_a_published_port_reaches_the_terminal_without_the_office_pc(): void
    {
        config([
            'hikvision.host' => '103.214.226.146',
            'hikvision.port' => 18080,
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
            'hikvision.direct' => false,
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0099');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $url;

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));
        $jobs = \Mockery::mock(HikvisionJobs::class);
        $jobs->shouldReceive('dispatchAndWait')->never();
        $this->app->instance(HikvisionJobs::class, $jobs);

        $this->assertSame(1, app(EmployeePush::class)->saveToTerminals($employee));
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_starts_with($url, 'http://103.214.226.146:18080/')));
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, '192.168.1.156')));
    }

    public function test_a_private_office_address_is_dialed_through_the_open_firewall_port(): void
    {
        config([
            'hikvision.public_host' => '103.214.226.146',
            'hikvision.host' => '192.168.1.156',
            'hikvision.port' => 18080,
            'hikvision.terminals.out.port' => 18081,
        ]);
        $in = new Device(['ip_address' => '192.168.1.156', 'port' => 80, 'punch_role' => 'in']);
        $out = new Device(['ip_address' => '192.168.1.160', 'port' => 80, 'punch_role' => 'out']);
        $outOnInPort = new Device(['ip_address' => '192.168.1.160', 'port' => 18080, 'punch_role' => 'out']);

        $this->assertSame('103.214.226.146:18080', $in->terminalHost());
        $this->assertSame('103.214.226.146:18081', $out->terminalHost());
        $this->assertSame('103.214.226.146:18081', $outOnInPort->terminalHost());
    }

    public function test_saving_an_employee_asks_the_office_link_when_the_server_cannot_see_the_terminal(): void
    {
        config([
            'hikvision.password' => '',
            'hikvision.direct' => false,
            'hikvision.register_id' => 'HIK1921681156',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0099');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jobs = \Mockery::mock(HikvisionJobs::class);
        $jobs->shouldReceive('dispatchAndWait')->once()->withArgs(function (array $job): bool {
            return $job['kind'] === 'profile' && $job['code'] === 'AT0099';
        })->andReturn(['status' => 'done', 'message' => '']);
        $this->app->instance(HikvisionJobs::class, $jobs);

        $this->assertSame(1, app(EmployeePush::class)->saveToTerminals($employee));
    }

    public function test_missing_faces_and_fingers_are_copied_from_the_terminal_without_passwords(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AUTO002');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use ($jpeg) {
            if (str_contains($url, 'UserInfo/Search')) {
                return ['status' => 200, 'body' => json_encode([
                    'UserInfoSearch' => [
                        'responseStatusStrg' => 'OK',
                        'numOfMatches' => 1,
                        'UserInfo' => [[
                            'employeeNo' => 'AUTO002',
                            'name' => 'Auto User',
                            'password' => 'do-not-store',
                            'numOfFace' => 1,
                            'numOfFP' => 1,
                        ]],
                    ],
                ])];
            }
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode([
                    'statusCode' => 1,
                    'numOfMatches' => 1,
                    'MatchList' => [[
                        'FPID' => 'AUTO002',
                        'faceURL' => 'http://192.168.1.156/enrolled.jpg',
                    ]],
                ])];
            }
            if (str_contains($url, 'FingerPrintUpload')) {
                return ['status' => 200, 'body' => json_encode([
                    'FingerPrintInfo' => [
                        'status' => 'OK',
                        'FingerPrintList' => [[
                            'fingerPrintID' => 1,
                            'fingerData' => base64_encode('finger-template'),
                        ]],
                    ],
                ])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => ''];
        }));

        $this->artisan('hikvision:credentials')->assertSuccessful();

        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'face', 'slot' => '0']);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'finger', 'slot' => '1']);
        $this->assertDatabaseMissing('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'password']);
    }

    public function test_people_who_exist_only_on_the_terminal_are_added_before_their_credentials_are_copied(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.register_id' => 'HIK1921681156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use ($jpeg) {
            if (str_contains($url, 'UserInfo/Search')) {
                return ['status' => 200, 'body' => json_encode([
                    'UserInfoSearch' => [
                        'responseStatusStrg' => 'OK',
                        'numOfMatches' => 1,
                        'UserInfo' => [[
                            'employeeNo' => 'AUTO009',
                            'name' => 'Ravi Patel',
                            'password' => 'do-not-store',
                            'numOfFace' => 1,
                            'numOfFP' => 0,
                        ]],
                    ],
                ])];
            }
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode([
                    'statusCode' => 1,
                    'numOfMatches' => 1,
                    'MatchList' => [[
                        'FPID' => 'AUTO009',
                        'faceURL' => 'http://192.168.1.156/enrolled.jpg',
                    ]],
                ])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => ''];
        }));

        $this->artisan('hikvision:credentials')
            ->expectsOutputToContain('Employees added: 1.')
            ->assertSuccessful();

        $employee = Employee::query()->where('employee_code', 'AUTO009')->first();
        $this->assertNotNull($employee);
        $this->assertSame('Ravi', $employee->first_name);
        $this->assertSame('Patel', $employee->last_name);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'face']);
        $this->assertDatabaseMissing('employee_credentials', ['employee_id' => $employee->id, 'kind' => 'password']);
        $this->assertDatabaseHas('device_terminal_users', ['user_id' => 'AUTO009', 'employee_id' => $employee->id]);
    }

    public function test_a_saved_device_address_is_used_instead_of_the_env_host(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.port' => null,
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0010');
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '10.1.1.5',
            'port' => 90,
            'username' => 'admin',
            'password' => 'from-settings',
            'status' => 'online',
        ]);
        DeviceTerminalUser::query()->create([
            'device_id' => $device->id,
            'user_id' => 'AT0010',
            'name' => 'Neha Bonsal',
            'employee_id' => $employee->id,
        ]);
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAA//2Q==');
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls, $jpeg) {
            $urls[] = $url;
            if (str_contains($url, 'CaptureFaceData')) {
                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://10.1.1.5/face.jpg']])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        app(EmployeePush::class)->collect($employee, 'face');

        $this->assertStringStartsWith('http://10.1.1.5:90/', $urls[0]);
    }

    public function test_removing_a_finger_deletes_it_on_the_terminal_and_in_laravel(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.username' => 'admin',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'AT0010');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'status' => 'online',
        ]);
        $credential = EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'finger',
            'slot' => '2',
            'content' => base64_encode('finger-template'),
        ]);
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$urls) {
            $urls[] = $method.' '.$url;

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1, 'statusString' => 'OK'])];
        }));

        app(EmployeePush::class)->removeCredential($employee, $credential);

        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, 'FingerPrint/Delete')));
        $this->assertDatabaseMissing('employee_credentials', ['id' => $credential->id]);
    }

    public function test_the_pull_command_asks_for_the_terminal_password(): void
    {
        config(['hikvision.password' => '']);

        $this->artisan('hikvision:pull')->assertFailed();
    }

    public function test_in_and_out_terminals_keep_their_own_scans_and_an_enrollment_terminal_does_not(): void
    {
        config(['devices.forward_token' => 'secrettoken']);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Door IN',
            'register_id' => 'HIKIN',
            'ip_address' => '103.214.226.146',
            'lan_ip' => '192.168.1.156',
            'port' => 18080,
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Door OUT',
            'register_id' => 'HIKOUT',
            'ip_address' => '103.214.226.146',
            'lan_ip' => '192.168.1.200',
            'port' => 18081,
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Enrollment',
            'register_id' => 'HIKENROLL',
            'ip_address' => '192.168.1.210',
            'punch_role' => 'enroll',
            'status' => 'online',
        ]);

        $this->postScan('192.168.1.156', '2026-11-25T09:05:00+05:30', 1);
        $this->postScan('192.168.1.200', '2026-11-25T18:10:00+05:30', 2);
        $this->postScan('192.168.1.210', '2026-11-25T18:11:00+05:30', 3)
            ->assertJson(['saved' => 0, 'pending' => false]);

        $punches = AttendancePunch::query()->where('employee_id', $employee->id)->orderBy('punched_at')->get();
        $this->assertCount(2, $punches);
        $this->assertSame('in', $punches[0]->direction);
        $this->assertSame('out', $punches[1]->direction);
        $this->assertSame($out->id, $punches[1]->device_id);

        app(DeviceSync::class)->rebuild($employee, Carbon::parse('2026-11-25', 'Asia/Kolkata'));
        $day = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-11-25')->first();
        $this->assertSame('09:05:00', substr((string) $day->punch_in, 0, 8));
        $this->assertSame('18:10:00', substr((string) $day->punch_out, 0, 8));
    }

    public function test_a_fingerprint_on_the_out_terminal_is_stored(): void
    {
        config(['devices.forward_token' => 'secrettoken']);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Door IN',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Door OUT',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $this->postScan('192.168.1.156', '2026-11-25T09:05:00+05:30', 11)->assertJson(['saved' => 1]);
        $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => '192.168.1.160',
            'dateTime' => '2026-11-25T16:53:08+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 6,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 13,
                'currentVerifyMode' => 'cardOrFaceOrFp',
            ],
        ])->assertJson(['saved' => 0, 'ignored' => true]);
        $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => '192.168.1.160',
            'dateTime' => '2026-11-25T18:20:00+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 1,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 12,
                'currentVerifyMode' => 'fingerPrint',
                'attendanceStatus' => 'checkOut',
            ],
        ])->assertOk()->assertJson(['saved' => 1]);
        $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => '192.168.1.160',
            'dateTime' => '2026-11-25T18:21:00+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 1,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 13,
                'currentVerifyMode' => 'card',
            ],
        ])->assertOk()->assertJson(['saved' => 0, 'ignored' => true]);

        $punch = AttendancePunch::query()->where('device_id', $out->id)->first();
        $this->assertNotNull($punch);
        $this->assertSame($employee->id, $punch->employee_id);
        $this->assertSame('out', $punch->direction);
        $day = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('work_date', '2026-11-25')->first();
        $this->assertSame('18:20:00', substr((string) $day->punch_out, 0, 8));
    }

    public function test_only_out_terminal_people_remain_and_their_face_stays(): void
    {
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function () {
            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));
        $org = $this->makeCompany('KEEP');
        $kept = $this->makeEmployee($org, 'OUT1');
        $extra = $this->makeEmployee($org, 'OLD9');
        EmployeeCredential::query()->create([
            'employee_id' => $kept->id,
            'kind' => 'face',
            'slot' => '0',
            'content' => base64_encode('face'),
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIKOUT',
            'ip_address' => '192.168.1.160',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'HIK1921681156',
            'register_id' => 'HIKIN',
            'ip_address' => '192.168.1.156',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        DeviceTerminalUser::query()->create([
            'device_id' => $out->id,
            'user_id' => 'OUT1',
            'name' => 'Kept',
            'employee_id' => $kept->id,
        ]);
        DeviceTerminalUser::query()->create([
            'device_id' => $in->id,
            'user_id' => 'OLD9',
            'name' => 'Extra',
            'employee_id' => $extra->id,
        ]);

        $result = app(KeepOutRoster::class)->run(true);

        $this->assertSame(1, $result['kept']);
        $this->assertSame(1, $result['removed']);
        $this->assertSame([], $result['duplicates']);
        $this->assertDatabaseHas('employees', ['id' => $kept->id]);
        $this->assertDatabaseMissing('employees', ['id' => $extra->id]);
        $this->assertDatabaseHas('employee_credentials', ['employee_id' => $kept->id, 'kind' => 'face']);
        $this->assertDatabaseMissing('device_terminal_users', ['user_id' => 'OLD9']);
    }

    public function test_a_scan_from_the_office_address_is_saved_when_the_row_stores_the_public_ip(): void
    {
        config([
            'devices.forward_token' => 'secrettoken',
            'hikvision.public_host' => '103.214.226.146',
            'hikvision.host' => '103.214.226.146',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '103.214.226.146',
            'port' => 18080,
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '103.214.226.146',
            'port' => 18081,
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => '192.168.1.156',
            'dateTime' => '2026-11-25T10:54:00+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 75,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 501,
                'currentVerifyMode' => 'face',
                'attendanceStatus' => 'checkIn',
            ],
        ])->assertOk()->assertJson(['saved' => 1]);

        $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => '103.214.226.146',
            'dateTime' => '2026-11-25T18:10:00+05:30',
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 75,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => 502,
                'currentVerifyMode' => 'face',
                'attendanceStatus' => 'checkOut',
            ],
        ])->assertOk()->assertJson(['saved' => 1]);

        $punches = AttendancePunch::query()->orderBy('id')->get();
        $this->assertCount(2, $punches);
        $this->assertSame($in->id, $punches[0]->device_id);
        $this->assertSame('in', $punches[0]->direction);
        $this->assertSame($employee->id, $punches[0]->employee_id);
        $this->assertSame($out->id, $punches[1]->device_id);
        $this->assertSame('out', $punches[1]->direction);
        $this->assertSame('192.168.1.156', $in->fresh()->lan_ip);
    }

    public function test_the_out_terminal_receives_the_face_that_matches_on_the_in_terminal(): void
    {
        config([
            'hikvision.host' => '192.168.1.156',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, '900001');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        DeviceTerminalUser::query()->create([
            'device_id' => $out->id,
            'user_id' => '900001',
            'name' => 'New Person',
            'employee_id' => $employee->id,
        ]);
        $jpeg = "\xFF\xD8\xFF\xD9";
        $bodies = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, $body) use (&$bodies, $jpeg) {
            $bodies[] = ['method' => $method, 'url' => $url, 'body' => $body];
            if (str_contains($url, 'UserInfo/Search')) {
                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => [
                    'responseStatusStrg' => 'OK',
                    'numOfMatches' => 1,
                    'UserInfo' => [[
                        'employeeNo' => '900001',
                        'name' => 'New Person',
                        'numOfFace' => 1,
                        'numOfFP' => 0,
                    ]],
                ]])];
            }
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => 'MODELDATA',
                ]]])];
            }
            if ($method === 'GET') {
                return ['status' => 200, 'body' => $jpeg];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $result = app(HikvisionCredentials::class)->mirrorFaces($in, $out);

        $this->assertSame(1, $result['restored']);
        $this->assertSame(0, $result['failed']);
        $face = collect($bodies)->first(fn (array $call) => str_contains($call['url'], 'FaceDataRecord'));
        $this->assertNotNull($face);
        $this->assertStringContainsString('MODELDATA', (string) $face['body']);
        $this->assertStringContainsString($jpeg, (string) $face['body']);
        $this->assertFalse(collect($bodies)->contains(fn (array $call) => str_contains($call['url'], 'UserInfo/Modify')));
        $photo = collect($bodies)->first(fn (array $call) => $call['method'] === 'GET');
        $this->assertSame('http://192.168.1.156/face.jpg', $photo['url']);
    }

    public function test_a_drifted_door_clock_is_set_to_the_application_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:30:00', 'Asia/Kolkata'));
        config(['app.timezone' => 'Asia/Kolkata']);
        $puts = [];
        $events = new HikvisionEvents(new HikvisionClient(function (string $method, string $url, array|string|null $body) use (&$puts) {
            if ($method === 'PUT') {
                $puts[] = (string) $body;

                return ['status' => 200, 'body' => '<statusCode>1</statusCode>'];
            }

            return [
                'status' => 200,
                'body' => '<Time><timeMode>manual</timeMode><localTime>2020-01-01T00:00:00+05:30</localTime><timeZone>CST-0:00:00</timeZone></Time>',
            ];
        }));

        $events->alignClock('192.168.1.160', 'admin', 'secret');

        $this->assertCount(1, $puts);
        $this->assertStringContainsString('<timeZone>CST-5:30:00</timeZone>', $puts[0]);
        $this->assertStringContainsString('2026-11-27T10:30', $puts[0]);
        Carbon::setTestNow();
    }

    public function test_sync_fills_a_missing_out_face_and_finger_without_the_in_model(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AT7D007');
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $jpeg = "\xFF\xD8\xFF\xD9";
        $model = base64_encode('FR800006'.str_repeat('A', 16));
        $faces = [];
        $fingers = [];
        $urls = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$faces, &$fingers, &$urls, $jpeg, $model) {
            $urls[] = $method.' '.$url;
            if (str_contains($url, 'UserInfo/Search')) {
                if (! str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => []]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                    'employeeNo' => 'AT7D007',
                    'name' => 'Test AT7D007',
                    'numOfFace' => 1,
                    'numOfFP' => 1,
                    'userType' => 'normal',
                ]]]])];
            }
            if (str_contains($url, 'UserInfo/SetUp')) {
                return ['status' => 200, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'employeeNoNotExist'])];
            }
            if (str_contains($url, 'UserInfo/Record')) {
                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => $model,
                ]]])];
            }
            if (str_contains($url, 'FingerPrintUpload')) {
                return ['status' => 200, 'body' => json_encode(['FingerPrintInfo' => ['FingerPrintList' => [[
                    'fingerPrintID' => 1,
                    'fingerData' => 'QUJD',
                ]]]])];
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => $jpeg];
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                $faces[] = ['url' => $url, 'body' => is_string($body) ? $body : json_encode($body)];

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FingerPrint/SetUp')) {
                $fingers[] = ['url' => $url, 'body' => $body];

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee('Sync face & finger');

        $this->actingAsScoped($hr)
            ->get(route('employees.edit', $employee))
            ->assertOk()
            ->assertDontSee('Sync face & finger');

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('Sync face & finger');

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.bulk'), [
                'preview' => 1,
                'q' => 'AT7D007',
            ])
            ->assertOk()
            ->assertJsonPath('ids', [$employee->id]);

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk()
            ->assertJsonPath('message', 'IN got the face and 1 fingerprint. OUT got the face and 1 fingerprint. This record saved the face and 1 fingerprint.');

        $this->assertCount(2, $faces);
        $this->assertTrue(collect($faces)->contains(fn (array $row) => str_contains($row['url'], '192.168.1.156')));
        $this->assertTrue(collect($faces)->contains(fn (array $row) => str_contains($row['url'], '192.168.1.160')));
        $this->assertStringNotContainsString('modelData', $faces[0]['body']);
        $this->assertStringNotContainsString('FR800006', $faces[0]['body']);
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, '192.168.1.156') && str_contains($url, 'manualModeling')));
        $this->assertTrue(collect($urls)->contains(fn (string $url) => str_contains($url, '192.168.1.160') && str_contains($url, 'manualModeling')));
        $this->assertCount(2, $fingers);
        $this->assertSame('QUJD', data_get($fingers[0]['body'], 'FingerPrintCfg.fingerData'));
        $this->assertFalse(collect($urls)->contains(fn (string $url) => str_contains($url, 'UserInfo/Modify')));
        $this->assertSame(1, EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'face')->count());
        $this->assertSame(1, EmployeeCredential::query()->where('employee_id', $employee->id)->where('kind', 'finger')->where('slot', '1')->count());
    }

    public function test_sync_clears_a_rejected_face_picture_and_retries(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AT7D008');
        EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'face',
            'slot' => '0',
            'content' => base64_encode("\xFF\xD8\xFF".str_repeat('A', 250000)."\xFF\xD9"),
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);
        $posts = 0;
        $deleted = false;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$posts, &$deleted) {
            if (str_contains($url, 'UserInfo/Search')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                        'employeeNo' => 'AT7D008',
                        'name' => 'Test AT7D008',
                        'numOfFace' => 1,
                        'numOfFP' => 0,
                        'userType' => 'normal',
                    ]]]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                    'employeeNo' => 'AT7D008',
                    'name' => 'Test AT7D008',
                    'numOfFace' => 0,
                    'numOfFP' => 0,
                    'userType' => 'normal',
                ]]]])];
            }
            if (str_contains($url, 'FDSearch/Delete')) {
                $deleted = true;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FDSearch')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => '',
                ]]])];
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => "\xFF\xD8\xFF\xD9"];
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                $posts++;
                if ($posts < 4) {
                    return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'saveFacePic'])];
                }

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk();

        $this->assertTrue($deleted);
        $this->assertGreaterThanOrEqual(4, $posts);
    }

    public function test_sync_converts_png_profile_photo_and_never_sends_json_face_data(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        Storage::fake('local');
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AT7D009');

        $gd = imagecreatetruecolor(120, 120);
        ob_start();
        imagepng($gd);
        $png = (string) ob_get_clean();
        imagedestroy($gd);
        $photoPath = 'employee-photos/'.$employee->id.'/profile.png';
        Storage::disk('local')->put($photoPath, $png);
        $employee->update(['photograph_path' => $photoPath]);

        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $faceUploads = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$faceUploads) {
            if (str_contains($url, 'UserInfo/Search')) {
                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => []]])];
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                if (is_array($body) && array_key_exists('faceData', $body)) {
                    return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'errorMsg' => 'faceURL'])];
                }
                $faceUploads[] = ['url' => $url, 'body' => $body];

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk()
            ->assertJsonPath('message', 'IN got the face. OUT got the face. This record saved the face.');

        $this->assertCount(2, $faceUploads);
        $this->assertTrue(is_string($faceUploads[0]['body']) && str_contains($faceUploads[0]['body'], 'FaceImage'));
        $this->assertTrue(is_string($faceUploads[1]['body']) && str_contains($faceUploads[1]['body'], 'FaceImage'));
    }

    public function test_sync_retries_finger_overwrite_and_ignores_manual_modeling_failure(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AT7D010');
        EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'face',
            'slot' => '0',
            'content' => base64_encode("\xFF\xD8\xFF\xD9"),
        ]);
        EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'finger',
            'slot' => '1',
            'content' => 'QUJD',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $fingerCalls = 0;
        $fingerDeleted = false;
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) use (&$fingerCalls, &$fingerDeleted) {
            if (str_contains($url, 'UserInfo/Search')) {
                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => []]])];
            }
            if (str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => json_encode(['ModelingStatus' => ['status' => 'failed']])];
            }
            if (str_contains($url, 'FingerPrint/Delete')) {
                $fingerDeleted = true;

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FingerPrint/SetUp')) {
                $fingerCalls++;
                if ($fingerCalls <= 2) {
                    return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'invalidOperation'])];
                }

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk()
            ->assertJsonPath('message', 'IN got the face and 1 fingerprint. OUT got the face and 1 fingerprint. This record saved the face.');

        $this->assertTrue($fingerDeleted);
        $this->assertGreaterThanOrEqual(4, $fingerCalls);
    }

    public function test_sync_falls_back_to_profile_photo_when_terminal_face_is_rejected_on_out(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        Storage::fake('local');
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'AT7D011');

        $gd = imagecreatetruecolor(120, 120);
        ob_start();
        imagejpeg($gd, null, 90);
        $profileJpeg = (string) ob_get_clean();
        imagedestroy($gd);
        $photoPath = 'employee-photos/'.$employee->id.'/profile.jpg';
        Storage::disk('local')->put($photoPath, $profileJpeg);
        $employee->update(['photograph_path' => $photoPath]);

        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $inFace = "\xFF\xD8\xFF\xE0IN_STUB\xFF\xD9";
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use ($inFace) {
            if (str_contains($url, 'UserInfo/Search')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                        'employeeNo' => 'AT7D011',
                        'name' => 'Test AT7D011',
                        'numOfFace' => 1,
                        'numOfFP' => 0,
                        'userType' => 'normal',
                    ]]]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => []]])];
            }
            if (str_contains($url, 'FDSearch') && ! str_contains($url, 'Delete')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => '',
                ]]])];
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => $inFace];
            }
            if ((str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) && str_contains($url, '192.168.1.160')) {
                if (is_string($body) && str_contains($body, 'IN_STUB')) {
                    return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'saveFacePic'])];
                }

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk()
            ->assertJsonPath('message', 'IN got the face. OUT got the face. This record saved the face.');
    }

    public function test_sync_relaxes_strict_out_face_score_when_face_low_quality_occurs_and_restores_it(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $employee = $this->makeEmployee($org, 'ATS014');

        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $outFaceScore = 47;
        $faceScoreHistory = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$outFaceScore, &$faceScoreHistory) {
            if (str_contains($url, 'UserInfo/Search')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                        'employeeNo' => 'ATS014',
                        'name' => 'Jitendra Chaturvedi',
                        'numOfFace' => 1,
                        'numOfFP' => 0,
                        'userType' => 'normal',
                    ]]]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [[
                    'employeeNo' => 'ATS014',
                    'name' => 'Jitendra Chaturvedi',
                    'numOfFace' => 0,
                    'numOfFP' => 0,
                    'userType' => 'normal',
                ]]]])];
            }
            if (str_contains($url, 'FDSearch') && ! str_contains($url, 'Delete')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => '',
                ]]])];
            }
            if (str_contains($url, 'FaceCompareCond')) {
                if ($method === 'GET') {
                    return ['status' => 200, 'body' => '<FaceCompareCond><faceScore>'.$outFaceScore.'</faceScore></FaceCompareCond>'];
                }
                if ($method === 'PUT' && is_string($body) && preg_match('/<faceScore>(\d+)<\/faceScore>/', $body, $m) === 1) {
                    $outFaceScore = (int) $m[1];
                    $faceScoreHistory[] = $outFaceScore;

                    return ['status' => 200, 'body' => '<ResponseStatus><statusCode>1</statusCode></ResponseStatus>'];
                }
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => "\xFF\xD8\xFF\xD9"];
            }
            if ((str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) && str_contains($url, '192.168.1.160')) {
                if ($outFaceScore > 0) {
                    return ['status' => 400, 'body' => json_encode([
                        'statusCode' => 4,
                        'statusString' => 'faceLowQulity',
                        'subStatusCode' => 'faceLowQulity',
                        'errorMsg' => 'saveFacePic',
                    ])];
                }

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->postJson(route('employees.biometrics.sync', $employee))
            ->assertOk()
            ->assertJsonPath('message', 'IN got the face. OUT got the face. This record saved the face.');

        $this->assertSame([0, 47], $faceScoreHistory);
        $this->assertSame(47, $outFaceScore);
    }

    public function test_employee_list_shows_in_out_biometric_parity_and_filters_mismatches(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $synced = $this->makeEmployee($org, 'SYNC01');
        $mismatched = $this->makeEmployee($org, 'MISS01');

        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url) {
            if (str_contains($url, 'UserInfo/Search')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [
                        ['employeeNo' => 'SYNC01', 'name' => 'Synced Worker', 'numOfFace' => 1, 'numOfFP' => 1, 'userType' => 'normal'],
                        ['employeeNo' => 'MISS01', 'name' => 'Mismatch Worker', 'numOfFace' => 1, 'numOfFP' => 1, 'userType' => 'normal'],
                    ]]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => ['UserInfo' => [
                    ['employeeNo' => 'SYNC01', 'name' => 'Synced Worker', 'numOfFace' => 1, 'numOfFP' => 1, 'userType' => 'normal'],
                    ['employeeNo' => 'MISS01', 'name' => 'Mismatch Worker', 'numOfFace' => 0, 'numOfFP' => 1, 'userType' => 'normal'],
                ]]])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('IN = OUT · 1F 1P')
            ->assertSee('IN 1F 1P ≠ OUT 0F 1P');

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['biometric_sync' => 'mismatch']))
            ->assertOk()
            ->assertSee($mismatched->employee_code)
            ->assertDontSee($synced->employee_code);

        $this->actingAsScoped($hr)
            ->get(route('employees.index', ['biometric_sync' => 'synced']))
            ->assertOk()
            ->assertSee($synced->employee_code)
            ->assertDontSee($mismatched->employee_code);
    }

    public function test_devices_page_loads_live_stats_and_transfers_missing_people_between_devices(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'unknown',
        ]);
        $out = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'unknown',
        ]);

        $writtenFaces = [];
        $writtenFingers = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$writtenFaces, &$writtenFingers) {
            if (str_contains($url, 'UserInfo/Count')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoCount' => [
                        'userNumber' => 990,
                        'bindFaceUserNumber' => 897,
                        'bindFingerprintUserNumber' => 879,
                        'bindCardUserNumber' => 899,
                    ]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoCount' => [
                    'userNumber' => 459,
                    'bindFaceUserNumber' => 437,
                    'bindFingerprintUserNumber' => 426,
                    'bindCardUserNumber' => 428,
                ]])];
            }
            if (str_contains($url, 'UserInfo/Search')) {
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => [
                        'responseStatusStrg' => 'OK',
                        'numOfMatches' => 2,
                        'UserInfo' => [
                            ['employeeNo' => 'SAME01', 'name' => 'Already There', 'numOfFace' => 1, 'numOfFP' => 1],
                            ['employeeNo' => 'MISS02', 'name' => 'Missing Out', 'numOfFace' => 1, 'numOfFP' => 1],
                        ],
                    ]])];
                }

                return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => [
                    'responseStatusStrg' => 'OK',
                    'numOfMatches' => 1,
                    'UserInfo' => [
                        ['employeeNo' => 'SAME01', 'name' => 'Already There', 'numOfFace' => 1, 'numOfFP' => 1],
                    ],
                ]])];
            }
            if (str_contains($url, 'FDSearch') && ! str_contains($url, 'Delete')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => '',
                ]]])];
            }
            if (str_contains($url, 'FingerPrintUpload')) {
                return ['status' => 200, 'body' => json_encode(['FingerPrintInfo' => ['FingerPrintList' => [[
                    'fingerPrintID' => 1,
                    'fingerData' => 'QUJD',
                ]]]])];
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => "\xFF\xD8\xFF\xD9"];
            }
            if ((str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) && str_contains($url, '192.168.1.160')) {
                $writtenFaces[] = is_string($body) ? $body : json_encode($body);

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }
            if (str_contains($url, 'FingerPrint/SetUp') && str_contains($url, '192.168.1.160')) {
                $writtenFingers[] = data_get($body, 'FingerPrintCfg.employeeNo');

                return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $this->actingAsScoped($hr)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertSee('Sync between devices')
            ->assertSee('From device (Source)')
            ->assertSee('To device (Target)');

        $this->actingAsScoped($hr)
            ->getJson(route('devices.stats', $in))
            ->assertOk()
            ->assertJson([
                'device_id' => $in->id,
                'online' => true,
                'users' => 990,
                'faces' => 897,
                'fingers' => 879,
            ]);

        $this->actingAsScoped($hr)
            ->getJson(route('devices.stats', $out))
            ->assertOk()
            ->assertJson([
                'device_id' => $out->id,
                'online' => true,
                'users' => 459,
                'faces' => 437,
                'fingers' => 426,
            ]);

        $prep = $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.prepare'), [
                'source_id' => $in->id,
                'target_id' => $out->id,
                'mode' => 'missing',
                'scope' => 'both',
            ])
            ->assertOk()
            ->assertJson([
                'source_total' => 2,
                'target_total' => 1,
                'already_matched' => 1,
                'queued' => 1,
            ]);

        $syncId = (string) $prep->json('sync_id');
        $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.step'), [
                'source_id' => $in->id,
                'target_id' => $out->id,
                'sync_id' => $syncId,
                'offset' => 0,
                'batch_size' => 3,
            ])
            ->assertOk()
            ->assertJson([
                'offset' => 1,
                'total' => 1,
                'done' => true,
                'synced' => 1,
                'failed' => 0,
                'current' => ['MISS02'],
            ]);

        $this->assertCount(1, $writtenFaces);
        $this->assertStringContainsString('MISS02', $writtenFaces[0]);
        $this->assertSame(['MISS02'], $writtenFingers);
    }

    public function test_saving_employee_pushes_profile_face_and_fingers_to_all_hikvision_machines_including_gate(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'ALL01');

        $gd = imagecreatetruecolor(100, 100);
        ob_start();
        imagejpeg($gd, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($gd);
        $photoPath = 'employee-photos/'.$employee->id.'/profile.jpg';
        \Illuminate\Support\Facades\Storage::disk('local')->put($photoPath, $jpeg);
        $employee->update(['photograph_path' => $photoPath]);

        EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'finger',
            'slot' => '1',
            'content' => 'QUJD',
        ]);
        EmployeeCredential::query()->create([
            'employee_id' => $employee->id,
            'kind' => 'password',
            'slot' => '0',
            'content' => base64_encode('123456'),
        ]);

        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'gate_kind' => 'attendance',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'gate_kind' => 'attendance',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(GATE)',
            'register_id' => 'HIK1921681165',
            'ip_address' => '192.168.1.165',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'gate_kind' => 'gate',
            'status' => 'online',
        ]);

        // Even when linked to only IN previously, saveToTerminals pushes to IN, OUT, and GATE.
        \App\Models\DeviceUser::query()->create([
            'device_id' => $in->id,
            'employee_id' => $employee->id,
            'is_blocked' => false,
        ]);

        $users = [];
        $faces = [];
        $fingers = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$users, &$faces, &$fingers) {
            if (str_contains($url, 'UserInfo/Record')) {
                $users[] = $url.'|'.data_get($body, 'UserInfo.password');
            }
            if (str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) {
                $faces[] = $url;
            }
            if (str_contains($url, 'FingerPrint/SetUp')) {
                $fingers[] = $url;
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        $pushed = app(EmployeePush::class)->saveToTerminals($employee);

        $this->assertSame(3, $pushed);
        $this->assertSame([], app(EmployeePush::class)->lastErrors());
        foreach (['192.168.1.156', '192.168.1.160', '192.168.1.165'] as $ip) {
            $this->assertTrue(collect($users)->contains(fn (string $row) => str_contains($row, $ip) && str_contains($row, '|123456')));
            $this->assertTrue(collect($faces)->contains(fn (string $row) => str_contains($row, $ip)));
            $this->assertTrue(collect($fingers)->contains(fn (string $row) => str_contains($row, $ip)));
        }
    }

    public function test_collecting_face_or_password_on_in_copies_cleanly_to_out_without_fr8_model(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $employee = $this->makeEmployee($org, 'COL01');
        $in = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(IN)',
            'register_id' => 'HIK1921681156',
            'ip_address' => '192.168.1.156',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'in',
            'status' => 'online',
        ]);
        Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'online',
        ]);

        $outFaces = [];
        $outModify = [];
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$outFaces, &$outModify) {
            if (str_contains($url, 'CaptureFaceData') && ! str_contains($url, 'capabilities')) {
                return ['status' => 200, 'body' => json_encode(['CaptureFaceData' => ['faceDataUrl' => 'http://192.168.1.156/face.jpg', 'captureProgress' => 100]])];
            }
            if (str_contains($url, 'FDSearch') && ! str_contains($url, 'Delete')) {
                return ['status' => 200, 'body' => json_encode(['MatchList' => [[
                    'faceURL' => 'http://192.168.1.156/face.jpg',
                    'modelData' => base64_encode('FR800006'.str_repeat('A', 16)),
                ]]])];
            }
            if ($method === 'GET' && ! str_contains($url, 'manualModeling')) {
                return ['status' => 200, 'body' => "\xFF\xD8\xFF\xD9"];
            }
            if ((str_contains($url, 'FaceDataRecord') || str_contains($url, 'FDSetUp')) && str_contains($url, '192.168.1.160')) {
                $outFaces[] = is_string($body) ? $body : json_encode($body);
            }
            if (str_contains($url, 'UserInfo/Record') && str_contains($url, '192.168.1.160')) {
                return ['status' => 400, 'body' => json_encode(['statusCode' => 6, 'subStatusCode' => 'employeeNoAlreadyExist'])];
            }
            if (str_contains($url, 'UserInfo/Modify') && str_contains($url, '192.168.1.160')) {
                $outModify[] = data_get($body, 'UserInfo.password');
            }

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));

        app(EmployeePush::class)->collect($employee, 'face', null, $in);
        $this->assertCount(1, $outFaces);
        $this->assertStringNotContainsString('FR800006', $outFaces[0]);
        $this->assertStringNotContainsString('modelData', $outFaces[0]);

        $pwResult = app(EmployeePush::class)->collect($employee, 'password', '654321', $in);
        $this->assertStringContainsString('Copied to Hikvision-(OUT).', $pwResult['message']);
        $this->assertSame(['654321'], $outModify);
    }

    private function postScan(string $ip, string $at, int $serial): TestResponse
    {
        return $this->postJson('/hikvision-events/secrettoken', [
            'ipAddress' => $ip,
            'dateTime' => $at,
            'eventType' => 'AccessControllerEvent',
            'AccessControllerEvent' => [
                'subEventType' => 75,
                'employeeNoString' => '900001',
                'name' => 'New Person',
                'serialNo' => $serial,
                'currentVerifyMode' => 'face',
                'attendanceStatus' => 'checkIn',
            ],
        ]);
    }

    private function attendance(callable $request): HikvisionAttendance
    {
        return new HikvisionAttendance(
            new HikvisionEvents(new HikvisionClient($request)),
            app(DeviceSync::class),
            app(PunchForward::class),
            app(DevicePeople::class),
        );
    }
}
