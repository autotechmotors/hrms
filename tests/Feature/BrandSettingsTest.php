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
