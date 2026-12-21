<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class OrgChartTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_org_chart_renders_reporting_tree_for_visible_people(): void
    {
        $org = $this->makeCompany('OC1');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $ceo = $this->makeEmployee($org, 'CEO1');
        $head = $this->makeEmployee($org, 'HEAD1', $ceo->id);
        $report = $this->makeEmployee($org, 'REP1', $head->id);

        $this->actingAsScoped($hr)
            ->get(route('employees.org-chart'))
            ->assertOk()
            ->assertSee('Organization Chart')
            ->assertSee($ceo->full_name)
            ->assertSee($head->full_name)
            ->assertSee($report->full_name)
            ->assertSee('oc-kids', false)
            ->assertSee('Find a person')
            ->assertSee('Org Chart', false);
    }

    public function test_org_chart_partial_stays_scoped_and_filters_department(): void
    {
        $org = $this->makeCompany('OC2');
        $other = $this->makeCompany('OCX');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $mine = $this->makeEmployee($org, 'MINE1');
        $hidden = $this->makeEmployee($other, 'HIDE1');

        $html = $this->actingAsScoped($hr)
            ->get(route('employees.org-chart', [
                'department_id' => $org['department']->id,
                'partial' => 1,
            ]), ['HTTP_X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee($mine->full_name)
            ->assertDontSee($hidden->full_name)
            ->getContent();

        $this->assertStringContainsString('oc-canvas', $html);
        $this->assertStringNotContainsString('<aside', $html);
    }

    public function test_user_without_org_chart_view_cannot_open_org_chart(): void
    {
        $user = \App\Models\User::factory()->create(['is_active' => true]);

        $this->actingAsScoped($user)
            ->get(route('employees.org-chart'))
            ->assertForbidden();
    }
}
