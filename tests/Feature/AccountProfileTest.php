<?php

namespace Tests\Feature;

use App\Models\EmployeeHoliday;
use App\Models\Holiday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class AccountProfileTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->travelTo(now()->setDate(2027, 1, 8));
    }

    public function test_profile_uses_own_pay_shift_sundays_and_matching_holidays_only(): void
    {
        $org = $this->makeCompany('HRMS');
        $user = $this->makeUser('employee', $org['company']);
        $person = $this->makeEmployee($org, 'EMP001');
        $other = $this->makeEmployee($org, 'EMP002');
        $user->update(['password' => 'TestSecret-42']);
        $person->update([
            'user_id' => $user->id, 'generated_password' => 'TestSecret-42',
            'date_of_birth' => '1996-05-08', 'first_name' => 'Aarav', 'last_name' => 'Patel',
            'phone' => '9876543210', 'address' => '12, Garden Road', 'city' => 'Surat',
            'state' => 'Gujarat', 'postal_code' => '395001',
        ]);
        $person->salaries()->create(['gross_monthly' => 32500, 'effective_from' => '2026-06-01']);
        $person->salaries()->create(['gross_monthly' => 45000, 'effective_from' => '2027-02-01']);
        $person->rents()->create(['monthly_amount' => 2800, 'effective_from' => '2026-08-01', 'effective_month' => '2026-08']);
        $person->workHour()->create([
            'uses_department' => false, 'shift_kind' => 'day', 'hours_per_day' => 9,
            'weekday_start' => '09:15', 'weekday_end' => '18:15', 'day_works_sunday' => true,
            'sunday_start' => '08:30', 'sunday_end' => '13:15',
        ]);
        EmployeeHoliday::create(['employee_id' => $person->id, 'holiday_date' => '2027-01-10', 'name' => 'Sunday leave']);
        foreach ([$person, $other] as $target) {
            Holiday::create([
                'company_id' => $org['company']->id, 'holiday_date' => $target === $person ? '2027-01-14' : '2027-01-15',
                'name' => $target === $person ? 'Kite festival' : 'Other team holiday',
                'kind' => 'public', 'employee_ids' => [$target->id],
            ]);
        }

        $this->actingAsScoped($user->fresh())->get(route('profile.edit', ['employee_id' => $other->id]))
            ->assertOk()->assertSee('EMP001')->assertDontSee('EMP002')->assertSee('08 May 1996')
            ->assertSee('32,500.00')->assertSee('01 Jun 2026')->assertDontSee('45,000.00')
            ->assertSee('2,800.00')->assertSee('01 Aug 2026')->assertSee('9:15 AM')->assertSee('8:30 AM')
            ->assertSee('Sunday leave')->assertSee('Kite festival')->assertDontSee('Other team holiday')
            ->assertDontSee('TestSecret-42')->assertDontSee('name="weekday_start"', false);
        $this->postJson(route('profile.login-password'), ['employee_id' => $other->id])
            ->assertOk()->assertJsonPath('password', 'TestSecret-42');
        $person->workHour()->update(['day_works_sunday' => false]);
        $this->get(route('profile.edit', ['month' => '2027-02']))
            ->assertOk()->assertSee('Weekly off')->assertDontSee('Kite festival');
        $person->workHour()->update([
            'night_weekday_start' => '20:30', 'night_weekday_end' => '05:30',
            'night_sunday_start' => '21:30', 'night_sunday_end' => '02:30', 'works_sunday' => true,
        ]);
        $person->shiftSpans()->create(['starts_on' => '2027-01-16', 'ends_on' => '2027-01-31', 'kind' => 'night']);
        $this->get(route('profile.edit'))->assertOk()
            ->assertSee('9:15 AM')->assertSee('8:30 PM – 5:30 AM (+1)')->assertSee('9:30 PM – 2:30 AM (+1)');
        $user->update(['password' => 'DifferentSecret']);
        $this->actingAsScoped($user->fresh())->postJson(route('profile.login-password'))->assertNotFound();
    }

    public function test_bank_change_keeps_history_and_only_one_active_account(): void
    {
        $org = $this->makeCompany('PAY');
        $person = $this->makeEmployee($org, 'PAY1');
        $user = $this->makeUser('employee', $org['company']);
        $person->update(['user_id' => $user->id]);
        $this->actingAsScoped($user->fresh());
        foreach (['1111122222', '3333344444'] as $number) {
            $this->post(route('employees.bank-accounts.store', $person), [
                'account_number' => $number, 'bank_name' => 'Example Bank',
                'beneficiary_name' => $person->full_name, 'effective_from' => '2027-01-01',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertCount(2, $person->bankAccounts);
        $this->assertSame(1, $person->bankAccounts->where('is_active', true)->count());
        $this->assertSame('3333344444', $person->activeBankAccount->account_number);
        $this->get(route('profile.edit'))->assertOk()->assertSee('data-new-bank', false)->assertSee('Historical');
    }

    public function test_employee_can_rename_and_replace_only_their_own_document(): void
    {
        Storage::fake('local');
        $org = $this->makeCompany('DOC');
        $person = $this->makeEmployee($org, 'DOC1');
        $other = $this->makeEmployee($org, 'DOC2');
        $user = $this->makeUser('employee', $org['company']);
        $person->update(['user_id' => $user->id]);
        $this->actingAsScoped($user->fresh())->post(route('employees.documents.store', $person), [
            'title' => 'Original', 'document' => UploadedFile::fake()->create('original.pdf', 32, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $doc = $person->documents()->firstOrFail();
        $path = $doc->file_path;
        $this->put(route('profile.documents.update', $doc), ['title' => 'Renamed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $doc->refresh()->title);
        Storage::disk('local')->assertExists($path);
        $this->put(route('profile.documents.update', $doc), [
            'title' => 'Replacement', 'document' => UploadedFile::fake()->create('new.pdf', 22, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists($doc->refresh()->file_path)->assertMissing($path);
        $doc->update(['employee_id' => $other->id]);
        $this->put(route('profile.documents.update', $doc), ['title' => 'Denied'])->assertForbidden();
        $this->assertSame('Replacement', $doc->refresh()->title);
    }
}
