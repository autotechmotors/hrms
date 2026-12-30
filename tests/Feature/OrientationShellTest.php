<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OrientationShellTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_signed_in_layout_includes_the_orientation_shell_script(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('ORI');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('window.hrmsPhoneUi', false)
            ->assertSee('data-shell', false)
            ->assertSee('class="sb"', false)
            ->assertSee('class="tabbar"', false)
            ->assertSee('assets/css/app.css?v=241', false)
            ->assertSee('assets/js/app.js?v=184', false);
    }

    public function test_guest_layout_includes_the_orientation_shell_script(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('window.hrmsPhoneUi', false)
            ->assertSee('assets/css/app.css?v=241', false);
    }
}
