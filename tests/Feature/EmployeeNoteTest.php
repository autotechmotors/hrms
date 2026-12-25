<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\EmployeeNote;
use App\Models\EmployeeNoteRecipient;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EmployeeNoteNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class EmployeeNoteTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    /**
     * Build Owner (Super Admin + Director), Head, two Managers in different departments, and Workers below each.
     *
     * @return array<string, mixed>
     */
    private function buildHierarchy(): array
    {
        $org = $this->makeCompany('NOT');
        $deptA = $org['department']; // HR / OPS default dept
        $deptB = Department::query()->create([
            'company_id' => $org['company']->id,
            'name' => 'Seat Cover',
            'code' => 'SEAT',
            'is_active' => true,
        ]);

        $owner = $this->makeUser('super-admin', $org['company']);

        $directorRole = Role::query()->where('slug', 'director')->firstOrFail();
        $headRole = Role::query()->where('slug', 'head')->firstOrFail();
        $mgrRole = Role::query()->where('slug', 'manager')->firstOrFail();
        $empRole = Role::query()->where('slug', 'employee')->firstOrFail();

        $directorUser = $this->makeUser('director', $org['company']);
        $directorEmp = $this->makeEmployee($org, 'DIR1');
        $directorEmp->update(['user_id' => $directorUser->id, 'role_id' => $directorRole->id, 'first_name' => 'Owner', 'last_name' => 'Director']);

        $headUser = $this->makeUser('head', $org['company']);
        $headEmp = $this->makeEmployee($org, 'HED1', $directorEmp->id);
        $headEmp->update(['user_id' => $headUser->id, 'role_id' => $headRole->id, 'first_name' => 'Plant', 'last_name' => 'Head']);

        // Manager A in Dept A
        $mgrAUser = $this->makeUser('manager', $org['company']);
        $mgrAEmp = $this->makeEmployee($org, 'MGRA', $headEmp->id);
        $mgrAEmp->update(['user_id' => $mgrAUser->id, 'role_id' => $mgrRole->id, 'department_id' => $deptA->id, 'first_name' => 'Manager', 'last_name' => 'Alpha']);

        // Worker A1 under Manager A in Dept A
        $wrkA1User = $this->makeUser('employee', $org['company']);
        $wrkA1Emp = $this->makeEmployee($org, 'WRKA1', $mgrAEmp->id);
        $wrkA1Emp->update(['user_id' => $wrkA1User->id, 'role_id' => $empRole->id, 'department_id' => $deptA->id, 'first_name' => 'Worker', 'last_name' => 'A1']);

        // Manager B in Dept B (sibling to Manager A, under same Head)
        $mgrBUser = $this->makeUser('manager', $org['company']);
        $mgrBEmp = $this->makeEmployee($org, 'MGRB', $headEmp->id);
        $mgrBEmp->update(['user_id' => $mgrBUser->id, 'role_id' => $mgrRole->id, 'department_id' => $deptB->id, 'first_name' => 'Manager', 'last_name' => 'Beta']);

        // Worker B1 under Manager B in Dept B
        $wrkB1User = $this->makeUser('employee', $org['company']);
        $wrkB1Emp = $this->makeEmployee($org, 'WRKB1', $mgrBEmp->id);
        $wrkB1Emp->update(['user_id' => $wrkB1User->id, 'role_id' => $empRole->id, 'department_id' => $deptB->id, 'first_name' => 'Worker', 'last_name' => 'B1']);

        return compact(
            'org', 'deptA', 'deptB', 'owner',
            'directorUser', 'directorEmp',
            'headUser', 'headEmp',
            'mgrAUser', 'mgrAEmp',
            'wrkA1User', 'wrkA1Emp',
            'mgrBUser', 'mgrBEmp',
            'wrkB1User', 'wrkB1Emp',
            'empRole', 'mgrRole'
        );
    }

    public function test_owner_note_notifies_all_subordinate_employees_and_shows_in_notes_module(): void
    {
        $h = $this->buildHierarchy();

        $this->actingAsScoped($h['owner'])
            ->get(route('notes.index'))
            ->assertOk()
            ->assertSee('Send Important Note')
            ->assertSee('All My Team');

        $res = $this->actingAsScoped($h['owner'])
            ->postJson(route('notes.store'), [
                'title' => 'Holiday Tomorrow',
                'body' => 'Plant remains closed on Friday for maintenance.',
                'priority' => 'urgent',
                'target_type' => 'all_team',
                'is_pinned' => true,
            ])
            ->assertCreated();

        $noteId = (int) $res->json('note_id');
        $note = EmployeeNote::query()->findOrFail($noteId);
        $this->assertTrue($note->is_pinned);

        // Every active subordinate user receives the note and DB notification
        foreach ([$h['directorUser'], $h['headUser'], $h['mgrAUser'], $h['wrkA1User'], $h['mgrBUser'], $h['wrkB1User']] as $recipient) {
            $this->assertDatabaseHas('employee_note_recipients', [
                'employee_note_id' => $noteId,
                'user_id' => $recipient->id,
                'recipient_kind' => EmployeeNoteRecipient::KIND_TARGET,
            ]);
            $this->assertSame(1, $recipient->unreadNotifications()->where('type', EmployeeNoteNotice::class)->count());
        }

        // Leaf worker sees Inbox card and notification, and CANNOT compose notes
        $this->actingAsScoped($h['wrkA1User'])
            ->get(route('notes.index'))
            ->assertOk()
            ->assertSee('Holiday Tomorrow')
            ->assertDontSee('Send Important Note');

        $this->actingAsScoped($h['wrkA1User'])
            ->postJson(route('notes.acknowledge', $note))
            ->assertOk()
            ->assertJsonPath('unread_notes', 0)
            ->assertJsonPath('unread_notifications', 0);

        $this->actingAsScoped($h['wrkA1User'])
            ->postJson(route('notes.store'), [
                'title' => 'Unauthorized',
                'body' => 'Worker cannot send',
                'priority' => 'normal',
                'target_type' => 'all_team',
            ])
            ->assertForbidden();
    }

    public function test_manager_note_reaches_own_team_plus_head_and_owner_and_blocks_outside_departments(): void
    {
        $h = $this->buildHierarchy();

        // Manager A tries to send to Dept B (Seat Cover, which belongs to Manager B) -> must be rejected!
        $this->actingAsScoped($h['mgrAUser'])
            ->postJson(route('notes.store'), [
                'title' => 'Cross Branch Test',
                'body' => 'Should fail validation.',
                'priority' => 'important',
                'target_type' => 'department',
                'department_ids' => [$h['deptB']->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['department_ids']);

        // Manager A tries to send directly to Worker B1 (outside branch) -> must be rejected!
        $this->actingAsScoped($h['mgrAUser'])
            ->postJson(route('notes.store'), [
                'title' => 'Outside Worker',
                'body' => 'Should fail validation.',
                'priority' => 'important',
                'target_type' => 'employee',
                'employee_ids' => [$h['wrkB1Emp']->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['employee_ids']);

        // Manager A sends to Dept A (only dept under Manager A) -> succeeds!
        $res = $this->actingAsScoped($h['mgrAUser'])
            ->postJson(route('notes.store'), [
                'title' => 'Line Alpha Briefing',
                'body' => 'Report 15 minutes early at Line Alpha.',
                'priority' => 'important',
                'target_type' => 'department',
                'department_ids' => [$h['deptA']->id],
            ])
            ->assertCreated();

        $noteId = (int) $res->json('note_id');

        // Worker A1 gets direct target
        $this->assertDatabaseHas('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['wrkA1User']->id,
            'recipient_kind' => EmployeeNoteRecipient::KIND_TARGET,
        ]);

        // Head, Director, and Owner (Super Admin) above Manager A get Oversight + notification!
        foreach ([$h['headUser'], $h['directorUser'], $h['owner']] as $upper) {
            $this->assertDatabaseHas('employee_note_recipients', [
                'employee_note_id' => $noteId,
                'user_id' => $upper->id,
                'recipient_kind' => EmployeeNoteRecipient::KIND_OVERSIGHT,
            ]);
            $this->assertSame(1, $upper->unreadNotifications()->where('type', EmployeeNoteNotice::class)->count());
        }

        // Sibling Manager B and Worker B1 MUST NOT receive it or view it
        $this->assertDatabaseMissing('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['mgrBUser']->id,
        ]);
        $this->assertDatabaseMissing('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['wrkB1User']->id,
        ]);

        $this->actingAsScoped($h['mgrBUser'])
            ->get(route('notes.index'))
            ->assertOk()
            ->assertDontSee('Line Alpha Briefing');

        $this->actingAsScoped($h['owner'])
            ->get(route('notes.index'))
            ->assertOk()
            ->assertSee('Line Alpha Briefing')
            ->assertSee('Upper Lead Oversight');
    }

    public function test_head_note_by_role_notifies_managers_and_escalates_to_owner(): void
    {
        $h = $this->buildHierarchy();

        // Head sends only to Manager role under them (Manager A & Manager B, NOT Workers)
        $res = $this->actingAsScoped($h['headUser'])
            ->postJson(route('notes.store'), [
                'title' => 'Managers Review Meeting',
                'body' => 'Monthly production target meeting at 4 PM.',
                'priority' => 'normal',
                'target_type' => 'role',
                'role_ids' => [$h['mgrRole']->id],
            ])
            ->assertCreated();

        $noteId = (int) $res->json('note_id');
        $note = EmployeeNote::query()->findOrFail($noteId);

        // Both Managers under Head get direct target
        $this->assertDatabaseHas('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['mgrAUser']->id,
            'recipient_kind' => EmployeeNoteRecipient::KIND_TARGET,
        ]);
        $this->assertDatabaseHas('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['mgrBUser']->id,
            'recipient_kind' => EmployeeNoteRecipient::KIND_TARGET,
        ]);

        // Workers did not match role=Manager
        $this->assertDatabaseMissing('employee_note_recipients', [
            'employee_note_id' => $noteId,
            'user_id' => $h['wrkA1User']->id,
        ]);

        // Owner / Director above Head receive oversight + notification!
        foreach ([$h['directorUser'], $h['owner']] as $ownerUser) {
            $this->assertDatabaseHas('employee_note_recipients', [
                'employee_note_id' => $noteId,
                'user_id' => $ownerUser->id,
                'recipient_kind' => EmployeeNoteRecipient::KIND_OVERSIGHT,
            ]);
            $this->assertSame(1, $ownerUser->unreadNotifications()->where('type', EmployeeNoteNotice::class)->count());
        }

        // AJAX partial tab filtering, readers list, pin toggle, and delete cleanup work cleanly
        $this->actingAsScoped($h['headUser'])
            ->get(route('notes.index', ['partial' => 1, 'tab' => 'sent']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Managers Review Meeting');

        $this->actingAsScoped($h['headUser'])
            ->getJson(route('notes.readers', $note))
            ->assertOk()
            ->assertJsonPath('total', 4);

        $this->actingAsScoped($h['headUser'])
            ->patchJson(route('notes.pin', $note))
            ->assertOk()
            ->assertJsonPath('is_pinned', true);

        $this->actingAsScoped($h['headUser'])
            ->deleteJson(route('notes.destroy', $note))
            ->assertOk();

        $this->assertDatabaseMissing('employee_notes', ['id' => $noteId]);
        $this->assertSame(0, User::query()->findOrFail($h['owner']->id)->notifications()->where('type', EmployeeNoteNotice::class)->count());
    }
}
