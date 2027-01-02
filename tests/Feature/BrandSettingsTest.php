<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class BrandSettingsTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_settings_sections_save_independently(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('PAN');
        $this->actingAsScoped($this->makeUser('super-admin', $org['company']));
        $setting = \App\Models\CompanySetting::forCompany($org['company']->id);
        $setting->update(['block_inactive_enabled' => true, 'block_inactive_days' => 8, 'out_inactive_minutes' => 12]);
        $this->get(route('settings.edit'))->assertOk()->assertSee('data-settings-panel="holidays"', false);
        $this->putJson(route('settings.update'), [
            'section' => 'company', 'company_name' => 'Panel Test', 'block_inactive_days' => 3,
        ])->assertOk()->assertJsonPath('door_ids', []);
        $this->assertSame('Panel Test', $org['company']->fresh()->name);
        $this->assertTrue((bool) $setting->fresh()->block_inactive_enabled);
        $this->assertSame(8, (int) $setting->fresh()->block_inactive_days);
        $this->putJson(route('settings.update'), [
            'section' => 'holidays', 'holiday_sandwich_present' => 1, 'holiday_sandwich_enabled' => 1,
            'holiday_day_start' => '08:30', 'holiday_day_end' => '19:00',
            'holiday_night_start' => '20:00', 'holiday_night_end' => '07:00',
        ])->assertOk();
        $this->putJson(route('settings.update'), [
            'section' => 'inactive', 'block_inactive_enabled' => false, 'block_inactive_days' => 5,
        ])->assertOk();
        $this->assertSame(5, (int) $setting->fresh()->block_inactive_days);
        $this->assertSame(12, (int) $setting->fresh()->out_inactive_minutes);
        $this->assertSame('08:30', $setting->fresh()->holidayShiftWindows()['day']['start']);
        $this->putJson(route('settings.update'), ['section' => 'out'])->assertUnprocessable();
        $this->putJson(route('settings.update'), ['section' => 'out', 'out_inactive_minutes' => 18])->assertOk();
        $this->putJson(route('settings.update'), ['section' => 'network', 'hikvision_public_ips_present' => 1])->assertOk();
        $this->assertSame(18, (int) $setting->fresh()->out_inactive_minutes);
    }

    public function test_settings_company_name_and_logo_drive_the_header_and_tab(): void
    {
        $this->seedAccess();
        Storage::fake('local');
        $org = $this->makeCompany('BRD');
        $org['company']->update(['name' => 'Laravel']);
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('HRMS')
            ->assertDontSee('Laravel');

        $this->actingAsScoped($hr)
            ->get(route('settings.edit'))
            ->assertOk()
            ->assertSee('Company name and logo')
            ->assertSee('name="company_name"', false);

        $this->actingAsScoped($hr)
            ->put(route('settings.update'), [
                'company_name' => 'Autotech Motors',
                'company_logo' => UploadedFile::fake()->image('logo.png', 192, 192),
                'block_inactive_days' => 7,
                'out_inactive_minutes' => 10,
            ])
            ->assertRedirect(route('settings.edit'));

        $org['company']->refresh();
        $this->assertSame('Autotech Motors', $org['company']->name);
        $this->assertNotEmpty($org['company']->logo_path);
        Storage::disk('local')->assertExists($org['company']->logo_path);

        $this->actingAsScoped($hr)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Autotech Motors')
            ->assertSee('<title>Dashboard — Autotech Motors</title>', false)
            ->assertDontSee('>Laravel<', false);

        $this->get(route('brand.manifest'))
            ->assertOk()
            ->assertJsonPath('name', 'Autotech Motors')
            ->assertJsonPath('short_name', 'Autotech Motors');

        $this->get(route('brand.logo'))->assertOk();

        $this->post(route('logout'));
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('Autotech Motors')
            ->assertDontSee('Laravel');
    }
}
