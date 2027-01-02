<?php

namespace Tests\Feature;

use App\Models\GatePass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class GatePassWorkflowTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        // The payload books 15:00 to 16:00, so the day is read before that window ends.
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-11-06 14:00:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_hr_creating_for_employee_auto_approves(): void
    {
        $org = $this->makeCompany('GP1');
        $employee = $this->makeEmployee($org, 'E1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->post(route('gate-passes.store'), $this->payload($employee->id))
            ->assertRedirect();

        $pass = GatePass::query()->first();
        $this->assertNotNull($pass);
        $this->assertSame(GatePass::STATUS_APPROVED, $pass->status);
        $this->assertFalse($pass->is_early_leave);
        $this->assertSame(GatePass::WORK_PERSONAL, $pass->work_type);
        $this->assertSame($hr->id, $pass->decided_by);
    }

    public function test_manager_creating_for_child_auto_approves_and_self_stays_pending(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $manager = $this->linkUser('manager', $manish);
        $head = $this->linkUser('director', $dharmesh);

        $this->actingAsScoped($manager)
            ->post(route('gate-passes.store'), $this->payload($arif->id))
            ->assertRedirect();

        $this->assertSame(GatePass::STATUS_APPROVED, GatePass::query()->value('status'));

        $this->actingAsScoped($manager)
            ->post(route('gate-passes.store'), $this->payload($manish->id))
            ->assertRedirect();

        $self = GatePass::query()->where('employee_id', $manish->id)->first();
        $this->assertSame(GatePass::STATUS_PENDING, $self->status);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $head->id,
            'notifiable_type' => User::class,
        ]);
    }

    public function test_full_ancestor_chain_can_approve_and_self_cannot(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $arifUser = $this->linkUser('manager', $arif);
        $manishUser = $this->linkUser('manager', $manish);
        $dharmeshUser = $this->linkUser('director', $dharmesh);
        $vipulUser = $this->linkUser('director', $vipul);

        $this->actingAsScoped($arifUser)
            ->post(route('gate-passes.store'), $this->payload($arif->id))
            ->assertRedirect();

        $pass = GatePass::query()->first();
        $this->assertSame(GatePass::STATUS_PENDING, $pass->status);

        $this->actingAsScoped($arifUser)
            ->post(route('gate-passes.approve', $pass))
            ->assertSessionHasErrors('status');

        $this->actingAsScoped($vipulUser)
            ->post(route('gate-passes.approve', $pass))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(GatePass::STATUS_APPROVED, $pass->fresh()->status);
        $this->assertTrue($manishUser->canDecideGatePassFor($arif));
        $this->assertTrue($dharmeshUser->canDecideGatePassFor($arif));
    }

    public function test_office_work_type_is_saved_and_shown(): void
    {
        $org = $this->makeCompany('GPW');
        $employee = $this->makeEmployee($org, 'EW1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->post(route('gate-passes.store'), $this->payload($employee->id, 'office'))
            ->assertRedirect();

        $pass = GatePass::query()->first();
        $this->assertSame(GatePass::WORK_OFFICE, $pass->work_type);
        $this->assertSame('Office Work', $pass->work_type_label);

        $this->actingAsScoped($hr)
            ->get(route('gate-passes.show', $pass))
            ->assertOk()
            ->assertSee('Office Work');
    }

    public function test_early_leave_hides_max_duration_and_sets_day_end(): void
    {
        $org = $this->makeCompany('GP2');
        $employee = $this->makeEmployee($org, 'E2');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->post(route('gate-passes.store'), [
                'employee_id' => $employee->id,
                'date' => now()->toDateString(),
                'out_time' => '18:00',
                'leave_type' => 'early_leave',
                'work_type' => 'personal',
                'reason' => 'Doctor visit, not returning',
            ])
            ->assertRedirect();

        $pass = GatePass::query()->first();
        $this->assertTrue($pass->is_early_leave);
        $this->assertSame('Early Leave', $pass->duration_label);
        $this->assertSame(now()->toDateString().' 23:59:00', $pass->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_expire_command_marks_stale_passes_every_run(): void
    {
        $org = $this->makeCompany('GPX');
        $employee = $this->makeEmployee($org, 'EX1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('gate-passes.store'), $this->payload($employee->id));
        $pass = GatePass::query()->first();
        $pass->update(['expires_at' => now()->subMinute(), 'status' => GatePass::STATUS_APPROVED]);

        $this->artisan('gatepass:expire')->assertSuccessful();
        $this->assertSame(GatePass::STATUS_EXPIRED, $pass->fresh()->status);
    }

    public function test_pending_duplicate_is_blocked(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $arifUser = $this->linkUser('manager', $arif);

        $this->actingAsScoped($arifUser)
            ->post(route('gate-passes.store'), $this->payload($arif->id))
            ->assertRedirect();

        $this->actingAsScoped($arifUser)
            ->post(route('gate-passes.store'), $this->payload($arif->id))
            ->assertSessionHasErrors('date');
    }

    public function test_manager_dashboard_today_pending_excludes_self(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $manishUser = $this->linkUser('manager', $manish);
        $arifUser = $this->linkUser('manager', $arif);

        $this->actingAsScoped($arifUser)->post(route('gate-passes.store'), $this->payload($arif->id));
        $this->actingAsScoped($manishUser)->post(route('gate-passes.store'), $this->payload($manish->id));

        $this->actingAsScoped($manishUser)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee($arif->employee_code)
            ->assertSee("Today's pending passes")
            ->assertDontSee('No pending Gate Pass from people under you today.');
    }

    public function test_owner_can_edit_and_delete_a_pending_pass_and_a_parent_cannot(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $arifUser = $this->linkUser('employee', $arif);
        $manishUser = $this->linkUser('manager', $manish);

        $this->actingAsScoped($arifUser)->post(route('gate-passes.store'), $this->payload($arif->id));
        $pass = GatePass::query()->firstOrFail();
        $this->assertSame(GatePass::STATUS_PENDING, $pass->status);

        $this->actingAsScoped($arifUser)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee('data-gp-edit', false)
            ->assertSee(route('gate-passes.edit', $pass), false)
            ->assertDontSee('id="gateEditModal"', false)
            ->assertSee('gp-row-delete', false);

        $this->actingAsScoped($arifUser)
            ->get(route('gate-passes.edit', $pass))
            ->assertOk()
            ->assertSee(__('Edit Gate Pass'))
            ->assertSee('Client visit downtown')
            ->assertSee('15:00')
            ->assertSee('id="gatePassForm"', false)
            ->assertDontSee('id="gateEditModal"', false);

        $this->actingAsScoped($manishUser)
            ->get(route('gate-passes.edit', $pass))
            ->assertForbidden();
        $this->actingAsScoped($manishUser)
            ->put(route('gate-passes.update', $pass), $this->editPayload())
            ->assertForbidden();
        $this->actingAsScoped($manishUser)
            ->delete(route('gate-passes.destroy', $pass))
            ->assertForbidden();

        $this->actingAsScoped($arifUser)
            ->put(route('gate-passes.update', $pass), $this->editPayload())
            ->assertRedirect(route('gate-passes.show', $pass));

        $pass->refresh();
        $this->assertSame('office', $pass->work_type);
        $this->assertSame('Updated client visit', $pass->reason);
        $this->assertSame('16:00', substr((string) $pass->out_time, 0, 5));
        $this->assertSame(30, (int) $pass->duration_minutes);

        $this->actingAsScoped($arifUser)
            ->delete(route('gate-passes.destroy', $pass))
            ->assertRedirect(route('gate-passes.index'));
        $this->assertDatabaseMissing('gate_passes', ['id' => $pass->id]);
    }

    public function test_hr_can_delete_an_approved_pass_and_the_owner_cannot(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $arifUser = $this->linkUser('employee', $arif);
        $hr = $this->makeUser('hr-admin', $org['company']);
        $admin = $this->makeUser('super-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('gate-passes.store'), $this->payload($arif->id));
        $pass = GatePass::query()->firstOrFail();
        $this->assertSame(GatePass::STATUS_APPROVED, $pass->status);

        $this->actingAsScoped($arifUser)
            ->delete(route('gate-passes.destroy', $pass))
            ->assertForbidden();
        $this->actingAsScoped($hr)
            ->delete(route('gate-passes.destroy', $pass))
            ->assertForbidden();
        $this->assertDatabaseHas('gate_passes', ['id' => $pass->id]);

        $this->actingAsScoped($admin)
            ->deleteJson(route('gate-passes.destroy', $pass))
            ->assertOk()
            ->assertJsonPath('message', 'Gate Pass deleted.');
        $this->assertDatabaseMissing('gate_passes', ['id' => $pass->id]);
    }

    public function test_super_admin_can_edit_and_cancel_an_approved_pass(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $hr = $this->makeUser('hr-admin', $org['company']);
        $admin = $this->makeUser('super-admin', $org['company']);

        $this->actingAsScoped($hr)->post(route('gate-passes.store'), $this->payload($arif->id));
        $pass = GatePass::query()->firstOrFail();

        $this->actingAsScoped($hr)
            ->put(route('gate-passes.update', $pass), $this->editPayload())
            ->assertForbidden();

        $this->actingAsScoped($admin)
            ->putJson(route('gate-passes.update', $pass), $this->editPayload())
            ->assertOk()
            ->assertJsonPath('message', 'Gate Pass updated.');
        $this->assertSame('Updated client visit', $pass->fresh()->reason);

        $this->actingAsScoped($admin)
            ->postJson(route('gate-passes.cancel', $pass), ['decision_note' => 'No longer needed'])
            ->assertOk();
        $this->assertSame(GatePass::STATUS_CANCELLED, $pass->fresh()->status);
    }

    public function test_create_form_and_list_partial_stay_on_the_page(): void
    {
        $org = $this->makeCompany('GPF');
        $employee = $this->makeEmployee($org, 'FRM1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->get(route('gate-passes.create'))
            ->assertOk()
            ->assertSee('id="gatePassForm"', false)
            ->assertSee('data-live="1"', false)
            ->assertSee('FRM1');

        $this->actingAsScoped($hr)
            ->get(route('gate-passes.index', ['partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('id="gpBoard"', false)
            ->assertDontSee('Staff sign in');
    }

    public function test_ajax_create_returns_the_new_pass_url(): void
    {
        $org = $this->makeCompany('GPJ');
        $employee = $this->makeEmployee($org, 'AJ1');
        $hr = $this->makeUser('hr-admin', $org['company']);

        $this->actingAsScoped($hr)
            ->postJson(route('gate-passes.store'), $this->payload($employee->id))
            ->assertOk()
            ->assertJsonPath('message', 'Gate Pass approved. OUT machine access is available until 04:00 PM.');
        $this->assertNotNull(GatePass::query()->value('id'));
    }

    public function test_list_and_digital_pass_show_requester_and_decider_names_codes_and_timestamps(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $arifUser = $this->linkUser('employee', $arif);
        $manishUser = $this->linkUser('manager', $manish);

        $this->actingAsScoped($arifUser)->post(route('gate-passes.store'), $this->payload($arif->id))->assertRedirect();
        $pass = GatePass::query()->firstOrFail();
        $createdAtLabel = $pass->created_at->copy()->timezone('Asia/Kolkata')->format('d M Y, h:i A');

        // Before approval: list shows requester name + ID chip + request timestamp, and waiting approval.
        $this->actingAsScoped($manishUser)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee('Requested by')
            ->assertSee('Approved / Decided by')
            ->assertSee($arifUser->name)
            ->assertSee($arif->employee_code)
            ->assertSee($createdAtLabel)
            ->assertSee('Waiting approval');

        // Approve the pass as manager ($manishUser) -> list & detail view display both requester and approver timestamps.
        $this->actingAsScoped($manishUser)
            ->postJson(route('gate-passes.approve', $pass))
            ->assertOk();

        $pass->refresh();
        $decidedAtLabel = $pass->decided_at->copy()->timezone('Asia/Kolkata')->format('d M Y, h:i A');

        $this->actingAsScoped($manishUser)
            ->get(route('gate-passes.index'))
            ->assertOk()
            ->assertSee($arifUser->name)
            ->assertSee($createdAtLabel)
            ->assertSee($manishUser->name)
            ->assertSee($manish->employee_code)
            ->assertSee('Approved · '.$decidedAtLabel);

        $this->actingAsScoped($manishUser)
            ->get(route('gate-passes.show', $pass))
            ->assertOk()
            ->assertSee('APPROVED BY')
            ->assertSee($manishUser->name)
            ->assertSee($decidedAtLabel)
            ->assertSee('Requested by')
            ->assertSee($arifUser->name)
            ->assertSee($createdAtLabel);
    }

    public function test_the_minute_door_job_opens_only_a_pass_that_covers_now(): void
    {
        $org = $this->makeCompany('GPD');
        $ready = $this->makeEmployee($org, 'NOW1');
        $later = $this->makeEmployee($org, 'LAT1');
        foreach ([$ready, $later] as $person) {
            \App\Models\AttendanceDay::query()->create([
                'employee_id' => $person->id,
                'work_date' => now()->toDateString(),
                'punch_in' => '10:00:00',
                'status' => 'present',
                'source' => 'device',
            ]);
            $person->update(['out_door_closed' => true]);
        }
        GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-NOW',
            'employee_id' => $ready->id,
            'date' => now()->toDateString(),
            'out_time' => '13:30:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => now()->copy()->setTime(14, 30),
        ]);
        GatePass::query()->create([
            'company_id' => $org['company']->id,
            'number' => 'GP-LATER',
            'employee_id' => $later->id,
            'date' => now()->toDateString(),
            'out_time' => '16:00:00',
            'duration_minutes' => 60,
            'work_type' => 'personal',
            'reason' => 'Bank',
            'status' => GatePass::STATUS_APPROVED,
            'expires_at' => now()->copy()->setTime(17, 0),
        ]);

        $ids = app(\App\Services\Devices\FaceAccess::class)->doorSyncIds(now());
        $this->assertTrue($ids->contains($ready->id));
        $this->assertFalse(app(\App\Services\Devices\FaceAccess::class)->allowsFace($later->fresh(), now()));
    }

    public function test_download_and_print_buttons_show_only_for_super_admin(): void
    {
        [$org, $vipul, $dharmesh, $manish, $arif] = $this->tree();
        $superAdmin = $this->makeUser('super-admin', $org['company']);
        $hrAdmin = $this->makeUser('hr-admin', $org['company']);
        $manager = $this->linkUser('manager', $manish);
        $employee = $this->linkUser('employee', $arif);

        $this->actingAsScoped($hrAdmin)
            ->post(route('gate-passes.store'), $this->payload($arif->id))
            ->assertRedirect();

        $pass = GatePass::query()->latest('id')->firstOrFail();

        $this->actingAsScoped($superAdmin)
            ->get(route('gate-passes.show', $pass))
            ->assertOk()
            ->assertSee('Download PDF')
            ->assertSee('window.print()', false);

        foreach ([$hrAdmin, $manager, $employee] as $actor) {
            $this->actingAsScoped($actor)
                ->get(route('gate-passes.show', $pass))
                ->assertOk()
                ->assertDontSee('Download PDF')
                ->assertDontSee('window.print()', false);
        }

        $this->actingAsScoped($employee)
            ->get(route('gate-passes.show', $pass))
            ->assertOk()
            ->assertDontSee('page-actions-bar');
    }

    /**
     * @return array{0: array<string, mixed>, 1: \App\Models\Employee, 2: \App\Models\Employee, 3: \App\Models\Employee, 4: \App\Models\Employee}
     */
    private function tree(): array
    {
        $org = $this->makeCompany('TREE');
        $vipul = $this->makeEmployee($org, 'VIP');
        $dharmesh = $this->makeEmployee($org, 'DHA', $vipul->id);
        $manish = $this->makeEmployee($org, 'MAN', $dharmesh->id);
        $arif = $this->makeEmployee($org, 'ARF', $manish->id);

        return [$org, $vipul, $dharmesh, $manish, $arif];
    }

    private function linkUser(string $role, $employee): User
    {
        $user = $this->makeUser($role);
        $employee->update(['user_id' => $user->id]);

        return $user->fresh(['employee', 'roles']);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $employeeId, string $workType = 'personal'): array
    {
        return [
            'employee_id' => $employeeId,
            'date' => now()->toDateString(),
            'out_time' => '15:00',
            'leave_type' => 'return',
            'duration_time' => '01:00',
            'work_type' => $workType,
            'reason' => 'Client visit downtown',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function editPayload(): array
    {
        return [
            'work_type' => 'office',
            'leave_type' => 'return',
            'out_time' => '16:00',
            'duration_time' => '00:30',
            'reason' => 'Updated client visit',
        ];
    }
}
