<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceTerminalUser;
use App\Services\Devices\HikvisionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class DeviceTransferTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['hikvision.port' => null]);
    }

    public function test_devices_page_shows_the_sync_card_and_a_finished_copy_reports_success(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        [$in, $out] = $this->pair($org['company']->id);

        $writtenFaces = [];
        $this->fakeTerminals($writtenFaces, faceOnSource: true);

        $this->actingAsScoped($hr)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertSee('Sync between devices')
            ->assertSee('From device (Source)')
            ->assertSee('To device (Target)')
            ->assertSee('dvTransferResult', false)
            ->assertSee('Sync complete. :count copied to the target device.');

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

        $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.step'), [
                'source_id' => $in->id,
                'target_id' => $out->id,
                'sync_id' => (string) $prep->json('sync_id'),
                'offset' => 0,
                'batch_size' => 3,
            ])
            ->assertOk()
            ->assertJson([
                'done' => true,
                'synced' => 1,
                'failed' => 0,
            ]);

        $this->assertCount(1, $writtenFaces);
        $this->assertStringContainsString('MISS02', $writtenFaces[0]);
    }

    public function test_a_missing_source_face_is_a_failed_copy_and_a_dismissed_user_is_not_queued(): void
    {
        config([
            'hikvision.host' => '',
            'hikvision.public_host' => '',
            'hikvision.password' => 'secret',
        ]);
        $org = $this->makeCompany('HIK');
        $hr = $this->makeUser('hr-admin', $org['company']);
        [$in, $out] = $this->pair($org['company']->id);

        DeviceTerminalUser::query()->create([
            'device_id' => $in->id,
            'user_id' => 'GONE01',
            'name' => 'Removed',
            'dismissed_at' => now(),
        ]);

        $writtenFaces = [];
        $this->fakeTerminals($writtenFaces, faceOnSource: false, extraSource: [
            'employeeNo' => 'GONE01',
            'name' => 'Removed',
            'numOfFace' => 1,
            'numOfFP' => 0,
        ]);

        $prep = $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.prepare'), [
                'source_id' => $in->id,
                'target_id' => $out->id,
                'mode' => 'missing',
                'scope' => 'face',
            ])
            ->assertOk()
            ->assertJson([
                'queued' => 1,
            ]);

        $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.step'), [
                'source_id' => $in->id,
                'target_id' => $out->id,
                'sync_id' => (string) $prep->json('sync_id'),
                'offset' => 0,
            ])
            ->assertOk()
            ->assertJson([
                'done' => true,
                'synced' => 0,
                'failed' => 1,
            ])
            ->assertJsonPath('errors.0.code', 'MISS02')
            ->assertJsonPath('errors.0.error', 'Face was not on the source device.');

        $this->assertSame([], $writtenFaces);

        $this->actingAsScoped($hr)
            ->postJson(route('devices.transfer.prepare'), [
                'source_id' => $in->id,
                'target_id' => $in->id,
            ])
            ->assertStatus(422);
    }

    /**
     * @return array{0: Device, 1: Device}
     */
    private function pair(int $companyId): array
    {
        $in = Device::query()->create([
            'company_id' => $companyId,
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
            'company_id' => $companyId,
            'name' => 'Hikvision-(OUT)',
            'register_id' => 'HIK1921681160',
            'ip_address' => '192.168.1.160',
            'port' => 80,
            'username' => 'admin',
            'password' => 'secret',
            'punch_role' => 'out',
            'status' => 'unknown',
        ]);

        return [$in, $out];
    }

    /**
     * @param  list<string>  $writtenFaces
     * @param  array<string, mixed>|null  $extraSource
     */
    private function fakeTerminals(array &$writtenFaces, bool $faceOnSource, ?array $extraSource = null): void
    {
        $this->app->instance(HikvisionClient::class, new HikvisionClient(function (string $method, string $url, array|string|null $body = null) use (&$writtenFaces, $faceOnSource, $extraSource) {
            if (str_contains($url, 'UserInfo/Search')) {
                $source = [
                    ['employeeNo' => 'SAME01', 'name' => 'Already There', 'numOfFace' => 1, 'numOfFP' => 1],
                    ['employeeNo' => 'MISS02', 'name' => 'Missing Out', 'numOfFace' => 1, 'numOfFP' => 1],
                ];
                if ($extraSource) {
                    $source[] = $extraSource;
                }
                if (str_contains($url, '192.168.1.156')) {
                    return ['status' => 200, 'body' => json_encode(['UserInfoSearch' => [
                        'responseStatusStrg' => 'OK',
                        'numOfMatches' => count($source),
                        'UserInfo' => $source,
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
                if (! $faceOnSource) {
                    return ['status' => 200, 'body' => json_encode(['MatchList' => []])];
                }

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

            return ['status' => 200, 'body' => json_encode(['statusCode' => 1])];
        }));
    }
}
