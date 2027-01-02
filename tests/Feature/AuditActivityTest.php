<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Permission;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AuditActivityTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    public function test_page_visits_changes_dates_roles_and_hidden_secrets(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('AUD');
        $user = $this->makeUser('super-admin', $org['company']);
        $actor = $this->makeEmployee($org, 'ACT123');
        $actor->update(['user_id' => $user->id]);
        $subject = $this->makeEmployee($org, 'EMP456');
        $this->actingAsScoped($user->fresh());
        $this->get(route('employees.edit', $subject))->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id, 'employee_id' => $subject->id,
            'route_name' => 'employees.edit', 'event' => 'viewed',
        ]);
        $this->getJson(route('notifications.unread'))->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['route_name' => 'notifications.unread']);
        AuditLogger::record('updated', $subject, ['name' => 'Before value'], [
            'name' => 'After value', 'generated_password' => 'hide-new', 'nested' => ['password' => 'hide-nested'],
        ]);
        $this->assertStringNotContainsString('hide-', AuditLog::latest('id')->first()->getRawOriginal('new_values'));
        $old = AuditLog::create([
            'company_id' => $org['company']->id, 'event' => 'updated', 'auditable_type' => Employee::class,
            'auditable_id' => $subject->id, 'new_values' => ['name' => 'Prior value', 'generated_password' => 'hide-old'],
        ]);
        $old->forceFill(['created_at' => today()->subDay()->endOfDay()])->save();
        $url = route('audit-logs.index');
        $this->get($url)->assertOk()->assertSee('After value')->assertSee('Before value')
            ->assertDontSee('Prior value')->assertSee('ACT123')->assertSee('EMP456');
        $this->get($url.'?from='.today()->subDay()->toDateString().'&to='.today()->subDay()->toDateString().'&employee='.$subject->id)
            ->assertOk()->assertSee('Prior value')->assertDontSee('hide-old')->assertDontSee('After value');
        $this->get($url.'?partial=1&employee='.$actor->id.'&role=actor&area=employees&event=viewed')
            ->assertOk()->assertSee('EMP456')->assertDontSee('After value')->assertDontSee('id="auFilters"', false);
        $this->get($url.'?employee='.$subject->id.'&role=actor')->assertOk()->assertSee('No activity found');
        $this->get($url.'?employee='.$subject->id.'&role=subject&q=ACT123')->assertOk()->assertSee('After value');
        $this->getJson($url.'?from=2027-01-02&to=2027-01-01')->assertUnprocessable();
        $this->assertDatabaseMissing('audit_logs', ['route_name' => 'audit-logs.index']);
        $this->postJson(route('attendance.day.update', $subject), [
            'work_date' => '2026-12-14', 'punch_in' => '08:18', 'punch_out' => '19:37',
        ])->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'route_name' => 'attendance.day.update', 'employee_id' => $subject->id, 'event' => 'created',
        ]);
        $this->postJson(route('attendance.day.update', $subject), [
            'work_date' => '2026-12-14', 'punch_in' => '08:28', 'punch_out' => '19:37',
        ])->assertOk();
        $this->get($url.'?area=attendance&event=updated&partial=1')
            ->assertOk()->assertSee('08:18:00')->assertSee('08:28:00');
        $this->post(route('logout'))->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['event' => 'logout', 'user_id' => $user->id]);
    }

    public function test_lookup_and_list_are_restricted_to_the_auditors_companies(): void
    {
        $this->seedAccess();
        $org = $this->makeCompany('AL1');
        $other = $this->makeCompany('AL2');
        $this->makeEmployee($org, 'INCLUDED')->update(['is_blocked' => true]);
        $hidden = $this->makeEmployee($other, 'EXCLUDED');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $hr->roles->first()->permissions()->syncWithoutDetaching([Permission::where('slug', 'audit_logs.view')->firstOrFail()->id]);
        $url = route('audit-logs.index');
        $this->actingAsScoped($hr->fresh())->getJson($url.'?lookup=1')->assertOk()
            ->assertJsonCount(1, 'results')->assertSee('INCLUDED')->assertDontSee('EXCLUDED');
        $this->get($url)->assertOk()->assertSee('INCLUDED')->assertDontSee('EXCLUDED');
        $this->get($url.'?employee='.$hidden->id)->assertNotFound();
        $this->actingAsScoped($this->makeUser('employee', $org['company']))->getJson($url.'?lookup=1')->assertForbidden();
    }
}
