<?php

namespace Tests\Feature;

use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class DeviceEnrollTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_device_pages_expose_add_edit_and_delete(): void
    {
        $org = $this->makeCompany('DUI');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $device = Device::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Gate',
            'register_id' => 'HIK1921681156',
            'place' => 'Lobby',
            'status' => 'unknown',
        ]);

        $this->actingAsScoped($hr)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertSee('Add device')
            ->assertSee('View')
            ->assertSee('Edit')
            ->assertSee('Delete')
            ->assertSee('Office IP')
            ->assertSee('Hikvision')
            ->assertDontSee('name="model"', false)
            ->assertDontSee('name="serial"', false)
            ->assertSee('editDevice'.$device->id, false)
            ->assertSee(route('devices.destroy', $device), false);

        $this->get(route('devices.show', $device))
            ->assertOk()
            ->assertSee('Enroll employee')
            ->assertDontSee('Get users from device')
            ->assertSee('People on this device')
            ->assertSee('Edit device')
            ->assertSee('Delete device')
            ->assertSee('Connection')
            ->assertSee('Office IP');

        $this->put(route('devices.update', $device), [
            'name' => 'Main gate',
            'register_id' => 'HIK1921681156',
            'place' => 'Lobby',
            'status' => 'offline',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('Main gate', $device->fresh()->name);
        $this->assertSame('offline', $device->fresh()->status);

        $this->delete(route('devices.destroy', $device))
            ->assertRedirect(route('devices.index'));
        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
    }

    public function test_add_device_keeps_only_the_connection_fields(): void
    {
        $org = $this->makeCompany('DVA');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->post(route('devices.store'), [
                'name' => 'IN door',
                'place' => 'Gate',
                'gate_kind' => 'in',
                'register_id' => 'HIK1921681156',
                'lan_ip' => '192.168.1.156',
                'port' => 80,
                'username' => 'admin',
                'password' => 'secret',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $device = Device::query()->where('name', 'IN door')->first();
        $this->assertNotNull($device);
        $this->assertSame('in', $device->punch_role);
        $this->assertSame('192.168.1.156', $device->lan_ip);
        $this->assertNull($device->model);
        $this->assertNull($device->serial);
    }
}
