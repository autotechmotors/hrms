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

    public function test_role_permissions_for_employee_notes_strictly_control_view_create_edit_pin_delete_readers_and_manage(): void
    {
        $h = $this->buildHierarchy();

        // Roles -> Edit displays all 6 granular Employee Notes actions.
        $this->actingAsScoped($h['owner'])
            ->get(route('roles.edit', $h['mgrRole']))
            ->assertOk()
            ->assertSee('Employee Notes')
            ->assertSee('Create / Add')
            ->assertSee('Edit &amp; Pin', false)
            ->assertSee('View Readers')
            ->assertSee('Manage All');

        // Custom role assigned ONLY View + Create + Edit (NO Delete, NO Readers, NO Manage All).
        $customRole = Role::query()->create([
            'name' => 'Note Editor Lead',
            'slug' => 'note-editor-lead',
            'is_system' => false,
            'requires_mfa' => false,
            'has_parent' => true,
            'has_child' => true,
            'is_active' => true,
        ]);
        $permIds = \App\Models\Permission::query()
            ->whereIn('slug', ['employee_notes.view', 'employee_notes.create', 'employee_notes.edit'])
            ->pluck('id');
        $customRole->permissions()->sync($permIds);

        $h['mgrAUser']->roles()->sync([$customRole->id]);
        $h['mgrAEmp']->update(['role_id' => $customRole->id]);
        $mgrActor = $h['mgrAUser']->fresh();

        // Creates note within reporting tree cleanly.
        $created = $this->actingAsScoped($mgrActor)
            ->postJson(route('notes.store'), [
                'title' => 'Initial Shift Note',
                'body' => 'Original instructions',
                'priority' => 'important',
                'target_type' => 'department',
                'department_ids' => [$h['deptA']->id],
            ])
            ->assertCreated();
        $note = EmployeeNote::query()->findOrFail((int) $created->json('note_id'));

        // UI shows Edit modal & buttons, but HIDES Delete button & Readers modal/buttons for this role.
        $this->actingAsScoped($mgrActor)
            ->get(route('notes.index', ['tab' => 'sent']))
            ->assertOk()
            ->assertSee('Initial Shift Note')
            ->assertSee('id="enEditModal"', false)
            ->assertSee('class="btn sm en-edit-btn"', false)
            ->assertSee('class="btn sm en-pin-btn"', false)
            ->assertDontSee('class="ib er en-del-btn"', false)
            ->assertDontSee('class="btn sm en-readers-btn"', false)
            ->assertDontSee('id="enReadersModal"', false)
            ->assertDontSee('data-tab="all"', false);

        $this->actingAsScoped($mgrActor)
            ->get(route('notes.index', ['tab' => 'sent', 'partial' => 1]))
            ->assertOk()
            ->assertSee('en-edit-btn', false)
            ->assertDontSee('en-del-btn', false)
            ->assertDontSee('en-readers-btn', false);

        // Editing & pinning own note succeeds; deleting or reading Readers is strictly 403!
        $this->actingAsScoped($mgrActor)
            ->putJson(route('notes.update', $note), [
                'title' => 'Updated Shift Note',
                'body' => 'Revised instructions',
                'priority' => 'urgent',
                'is_pinned' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $note->refresh();
        $this->assertSame('Updated Shift Note', $note->title);
        $this->assertSame('Revised instructions', $note->body);
        $this->assertSame('urgent', $note->priority);
        $this->assertTrue($note->is_pinned);

        $this->actingAsScoped($mgrActor)->patchJson(route('notes.pin', $note))->assertOk();
        $this->actingAsScoped($mgrActor)->deleteJson(route('notes.destroy', $note))->assertForbidden();
        $this->actingAsScoped($mgrActor)->getJson(route('notes.readers', $note))->assertForbidden();

        // Removing employee_notes.edit also blocks PUT update & PATCH pin even on their own note.
        $customRole->permissions()->sync(
            \App\Models\Permission::query()->whereIn('slug', ['employee_notes.view', 'employee_notes.create'])->pluck('id')
        );
        $mgrActor = $h['mgrAUser']->fresh();
        $this->actingAsScoped($mgrActor)
            ->get(route('notes.index', ['tab' => 'sent']))
            ->assertOk()
            ->assertDontSee('id="enEditModal"', false)
            ->assertDontSee('class="btn sm en-edit-btn"', false)
            ->assertDontSee('class="btn sm en-pin-btn"', false);
        $this->actingAsScoped($mgrActor)
            ->get(route('notes.index', ['tab' => 'sent', 'partial' => 1]))
            ->assertOk()
            ->assertDontSee('en-edit-btn', false)
            ->assertDontSee('en-pin-btn', false);
        $this->actingAsScoped($mgrActor)->putJson(route('notes.update', $note), [
            'title' => 'Blocked Edit',
            'body' => 'Blocked',
            'priority' => 'normal',
        ])->assertForbidden();
        $this->actingAsScoped($mgrActor)->patchJson(route('notes.pin', $note))->assertForbidden();

        // Grant Manage All + Readers + Delete: role can now inspect Readers, see All Notes tab, and delete any company note.
        $customRole->permissions()->sync(
            \App\Models\Permission::query()
                ->whereIn('slug', ['employee_notes.view', 'employee_notes.readers', 'employee_notes.delete', 'employee_notes.manage'])
                ->pluck('id')
        );
        $mgrActor = $h['mgrAUser']->fresh();
        $this->actingAsScoped($mgrActor)
            ->get(route('notes.index', ['tab' => 'all']))
            ->assertOk()
            ->assertSee('data-tab="all"', false)
            ->assertSee('id="enReadersModal"', false)
            ->assertSee('class="btn sm en-readers-btn"', false)
            ->assertSee('class="ib er en-del-btn"', false)
            ->assertDontSee('Send Important Note');

        $this->actingAsScoped($mgrActor)->getJson(route('notes.readers', $note))->assertOk();
        $this->actingAsScoped($mgrActor)->deleteJson(route('notes.destroy', $note))->assertOk();
        $this->assertDatabaseMissing('employee_notes', ['id' => $note->id]);
    }
}
