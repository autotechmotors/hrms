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
            ->assertSee('assets/css/app.css?v=263', false)
            ->assertSee('assets/js/app.js?v=187', false)
            ->assertSee('assets/js/mobile-shell.js', false)
            ->assertSee('id="mobileRefresh"', false)
            ->assertSee('id="mobileLoading"', false);
    }

    public function test_mobile_tabs_and_more_are_distinct_and_follow_permissions(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('NAV');
        $admin = $this->makeUser('super-admin', $org['company']);
        $page = $this->actingAsScoped($admin)->get(route('more'))->assertOk();
        $html = $page->getContent();
        preg_match('/<nav class="tabbar".*?<\/nav>/s', $html, $bar);
        preg_match_all('/href="([^"]+)"/', $bar[0], $links);
        $this->assertSame(array_map('route', ['dashboard', 'employees.index', 'gate-passes.index', 'attendance.index', 'more']), $links[1]);
        $this->assertStringContainsString('class="tab-plus"', $bar[0]);
        $menu = explode('</main>', explode('<div class="more-page">', $html)[1])[0];
        $this->assertStringContainsString('href="'.route('employees.org-chart').'"', $menu);
        foreach ($links[1] as $url) {
            $this->assertStringNotContainsString('href="'.$url.'"', $menu);
        }

        $viewer = $this->makeUser('employee', $org['company']);
        $viewer->roles->first()->permissions()->detach(\App\Models\Permission::where('slug', 'gate_passes.view')->value('id'));
        $this->actingAsScoped($viewer->fresh())->get(route('more'))->assertOk()->assertDontSee('class="tab-plus"', false);
    }

    public function test_guest_layout_includes_the_orientation_shell_script(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('window.hrmsPhoneUi', false)
            ->assertSee('assets/css/app.css?v=241', false);
    }
}
