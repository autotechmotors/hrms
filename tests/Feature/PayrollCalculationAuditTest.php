<?php

namespace Tests\Feature;

use App\Models\Advance;
use App\Models\AttendanceDay;
use App\Models\AttendancePunch;
use App\Models\AttendanceRule;
use App\Models\DepartmentWorkHour;
use App\Models\Device;
use App\Models\EmployeeRent;
use App\Models\EmployeeSalary;
use App\Models\EmployeeWorkHour;
use App\Models\Holiday;
use App\Services\Devices\DeviceSync;
use App\Services\Operations\AdvanceRecoveryService;
use App\Services\Operations\PayDayMath;
use App\Services\Operations\SalaryPreviewService;
use App\Services\Operations\SalarySheetBuilder;
use App\Support\PayrollMath;
use App\Support\SalarySheetMoney;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrganization;
use Tests\TestCase;

class PayrollCalculationAuditTest extends TestCase
{
    use BuildsOrganization, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_half_up_decimal_rounding_and_no_ceil_drift(): void
    {
        $cases = [
            ['35.1', 35],
            ['35.4', 35],
            ['35.5', 36],
            ['35.9', 36],
            ['36.1', 36],
            ['36.5', 37],
            ['36.9', 37],
            [35.1, 35],
            [35.4, 35],
            [35.5, 36],
            [35.9, 36],
            [36.1, 36],
            [36.5, 37],
            [36.9, 37],
            [-35.4, -35],
            [-35.5, -36],
            ['29032.2580645161', 29032],
            ['967.7419354838', 968],
        ];

        foreach ($cases as [$input, $expected]) {
            $this->assertSame($expected, PayrollMath::roundRupees($input), 'PayrollMath failed for '.$input);
            $this->assertSame($expected, SalarySheetMoney::round($input), 'SalarySheetMoney::round failed for '.$input);
            $this->assertSame($expected, SalarySheetMoney::up($input), 'SalarySheetMoney::up failed for '.$input);
        }

        // Two-decimal decimal-safe rounding edge case (1.005 -> 1.01, not float-truncated 1.00)
        $this->assertSame(1.01, PayrollMath::roundHalfUp(1.005, 2));
        $this->assertSame(1.0, PayrollMath::roundHalfUp(1.004, 2));

        // Net cell sums exact full-precision components before HALF UP integer display
        $rows = SalarySheetMoney::moneyGridRows([
            '2026-12-07' => [
                'day_pay' => 967.74,
                'cut_rupees' => 947.89,
                'ot_rupees' => 29.78,
                'net' => 19.85,
            ],
        ], ['2026-12-07'], true);
        $netRow = collect($rows)->firstWhere('key', 'net');
        // Exact sum: 19.85 + 29.78 = 49.63 -> HALF UP = 50 (old component ceil would give 968 - 948 + 30 = 50 or drift on others)
        $this->assertSame('₹50', $netRow['cells'][0]);

        // Punch script must not regress to Math.ceil
        $script = file_get_contents(resource_path('views/operations/salary-sheets/_punch-script.blade.php'));
        $this->assertStringNotContainsString('Math.ceil', $script);
        $this->assertStringContainsString('halfUpRupees', $script);
    }

    public function test_atx022_night_shift_11h_rate_half_up_short_day_ot_and_advance_ledger(): void
    {
        $org = $this->makeCompany('AUD');
        $hr = $this->makeUser('hr-admin', $org['company']);
        $accounts = $this->makeUser('accounts', $org['company']);

        // Configure department just like X-Liner: 11h required/day, night window 19:30-08:30 (13h span), night_works_sunday = false
        DepartmentWorkHour::query()->create([
            'department_id' => $org['department']->id,
            'hours_per_day' => 11.00,
            'weekday_start' => '08:30:00',
            'weekday_end' => '19:30:00',
            'sunday_start' => '08:30:00',
            'sunday_end' => '13:00:00',
            'works_sunday' => true,
            'night_weekday_start' => '19:30:00',
            'night_weekday_end' => '08:30:00',
            'night_sunday_start' => '21:00:00',
            'night_sunday_end' => '02:00:00',
            'night_works_sunday' => false,
        ]);
        AttendanceRule::query()->create([
            'company_id' => $org['company']->id,
            'grace_minutes' => 0,
            'mark_absent_without_punch' => true,
            'holiday_sandwich_enabled' => true,
        ]);

        $emp = $this->makeEmployee($org, 'ATX022');
        $emp->forceFill(['salary_type' => 'hours', 'joining_date' => '2026-12-01'])->save();
        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 30000,
            'effective_from' => '2026-12-01',
        ]);
        EmployeeWorkHour::query()->create([
            'employee_id' => $emp->id,
            'uses_department' => true,
            'shift_kind' => 'night',
        ]);
        EmployeeRent::query()->create([
            'employee_id' => $emp->id,
            'monthly_amount' => 500,
            'effective_month' => '2026-12',
            'effective_from' => '2026-12-01',
            'created_by' => $hr->id,
        ]);

        $adv = Advance::query()->create([
            'employee_id' => $emp->id,
            'title' => 'Salary advance',
            'amount' => 10000,
            'emi' => 10000,
            'balance' => 10000,
            'starts_on' => '2026-12-15',
            'status' => 'active',
            'created_by' => $hr->id,
            'decided_by' => $accounts->id,
            'decided_at' => now(),
        ]);

        // Holidays matching Dec 2026 Sundays Dec 13 and Dec 27
        Holiday::query()->create(['company_id' => $org['company']->id, 'holiday_date' => '2026-12-13', 'name' => 'Holiday', 'kind' => 'public']);
        Holiday::query()->create(['company_id' => $org['company']->id, 'holiday_date' => '2026-12-27', 'name' => 'Holiday', 'kind' => 'public']);

        $devIn = Device::query()->create(['company_id' => $org['company']->id, 'name' => 'IN', 'register_id' => 'D-IN', 'punch_role' => Device::ROLE_IN, 'status' => 'online']);
        $devOut = Device::query()->create(['company_id' => $org['company']->id, 'name' => 'OUT', 'register_id' => 'D-OUT', 'punch_role' => Device::ROLE_OUT, 'status' => 'online']);
        $devBoth = Device::query()->create(['company_id' => $org['company']->id, 'name' => 'BOTH', 'register_id' => 'D-BOTH', 'punch_role' => Device::ROLE_BOTH, 'status' => 'online']);

        // 1. Short partial night visit (19:06 -> 19:46 = 40m total on 2026-12-01): MUST award 0 OT (never 24m pre-shift OT!)
        AttendanceDay::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-12-01',
            'punch_in' => '19:06:00',
            'punch_out' => '19:46:00',
            'minutes_worked' => 40,
            'status' => 'present',
            'source' => 'manual',
        ]);

        // 2. Overnight morning bounce on BOTH terminal after OUT must NOT eat Dec 03 shift (19:05 -> Dec 04 08:38)
        $sync = app(DeviceSync::class);
        $punches = [
            ['2026-12-02 18:35:00', $devIn->id, 'in'],
            ['2026-12-03 08:36:57', $devOut->id, 'out'],
            ['2026-12-03 08:38:23', $devBoth->id, 'in'], // 86s door bounce on BOTH door after overnight OUT!
            ['2026-12-03 19:05:00', $devIn->id, 'in'],
            ['2026-12-04 08:38:00', $devOut->id, 'out'],
        ];
        foreach ($punches as $i => [$at, $devId, $dir]) {
            AttendancePunch::query()->create([
                'employee_id' => $emp->id,
                'device_id' => $devId,
                'punched_at' => Carbon::parse($at, 'Asia/Kolkata'),
                'direction' => $dir,
                'external_key' => 'bounce-dec-'.$i,
            ]);
        }
        $sync->rebuild($emp, Carbon::parse('2026-12-02'));
        $sync->rebuild($emp, Carbon::parse('2026-12-03'));

        // Fill remaining Dec Mon-Sat working nights cleanly on time (19:30 -> 08:30), leaving 1 absent day (Dec 26)
        $cursor = Carbon::parse('2026-12-04');
        while ($cursor->lte(Carbon::parse('2026-12-31'))) {
            $d = $cursor->toDateString();
            if ($cursor->dayOfWeek !== 0 && $d !== '2026-12-26' && ! in_array($d, ['2026-12-13', '2026-12-27'], true)) {
                AttendanceDay::query()->create([
                    'employee_id' => $emp->id,
                    'work_date' => $d,
                    'punch_in' => '19:30:00',
                    'punch_out' => '08:30:00',
                    'minutes_worked' => 780,
                    'status' => 'present',
                    'source' => 'manual',
                ]);
            }
            $cursor->addDay();
        }

        // Sunday Dec 20 (Sunday Off): works 19:10 -> next 08:35 = 805m, + Dec 02 (25+8=33m) + Dec 03 (25+8=33m) + other?
        // Actually check exact Dec 20 (785m = 19:30->08:35) + Dec 02/03 OT at 11h rate (30000/31/11 = 87.9765/hr)
        AttendanceDay::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-12-20',
            'punch_in' => '19:30:00',
            'punch_out' => '08:35:00',
            'minutes_worked' => 785,
            'status' => 'present',
            'source' => 'manual',
        ]);

        // Set exact Dec 01..31 test condition cleanly for Dec 01 check & 11h rate:
        $pay = app(PayDayMath::class)->range($emp->fresh(), Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

        // Dec 01 short visit (40m < 780m window): MUST have 0 OT minutes!
        $this->assertSame(0, (int) $pay['days']['2026-12-01']['ot_minutes']);
        // Dec 03 real night shift (19:05 -> 08:38 = 813m) MUST NOT be lost as Absent!
        $this->assertSame('P', $pay['days']['2026-12-03']['status']);
        $this->assertSame(33, (int) $pay['days']['2026-12-03']['ot_minutes']); // 25m pre + 8m post

        // Verify 11h rate math on Dec 02 (55 + 7 = 62m? 18:35..19:30 = 55m + 08:30..08:36 = 6m + 57s->7m => 62m):
        // Hourly rate = 30000 / 31 / 11 = 87.976539589... NOT 74.441687...
        $expectedRate = 30000 / 31 / 11;
        $dec03OtMin = (int) $pay['days']['2026-12-03']['ot_minutes'];
        $this->assertEqualsWithDelta(round(($dec03OtMin / 60) * $expectedRate, 2), $pay['days']['2026-12-03']['ot_rupees'], 0.02);

        // Verify 1 absent day math with HALF UP: monthly=30000, absent=967.74 -> earned=29032.26 -> rupees(earned) + rupees(cutoff) == 30000!
        $this->assertSame(968, SalarySheetMoney::round(30000 / 31));
        $this->assertSame(29032, SalarySheetMoney::round(30000 - (30000 / 31)));
        $this->assertSame(30000, SalarySheetMoney::round(30000 - (30000 / 31)) + SalarySheetMoney::round(30000 / 31));

        // Verify 1,079m OT at 11h rate == 1582.11 -> 1582 whole rupees (not 1339!)
        $this->assertSame(1582, SalarySheetMoney::round((1079 / 60) * (30000 / 31 / 11)));

        // Generate pending sheet: Earned + Rent + OT - Advance = Net, and Recovery Ledger shows Planned while Recovered stays 0 until approval
        $sheet = app(SalarySheetBuilder::class)->make(
            (int) $org['company']->id,
            (int) $org['department']->id,
            [$emp->id],
            '2026-12-01',
            '2026-12-31',
            $hr->id,
            'Dec Payroll',
            [],
            [$emp->id => 10000],
        );
        $line = $sheet->lines()->firstOrFail();
        $expectedNet = PayrollMath::computeNetPay((float) $line->earned, (float) ($line->breakdown['overtime_pay'] ?? 0), (float) $line->advance, (float) $line->deductions, (float) $line->rent);
        $this->assertSame($expectedNet, (float) $line->net);

        $pendingHist = app(AdvanceRecoveryService::class)->historyFor($emp);
        $this->assertSame(0.0, (float) $pendingHist['recovered']);
        $this->assertSame(10000.0, (float) $pendingHist['planned']);
        $this->assertSame(10000.0, (float) $pendingHist['outstanding']);

        // Approving posts the recovery once and moves planned -> recovered
        $this->actingAsScoped($accounts)->postJson(route('salary-sheets.approve', $sheet))->assertOk();
        $approvedHist = app(AdvanceRecoveryService::class)->historyFor($emp->fresh());
        $this->assertSame(10000.0, (float) $approvedHist['recovered']);
        $this->assertSame(0.0, (float) $approvedHist['planned']);
        $this->assertSame(0.0, (float) $approvedHist['outstanding']);
        $this->assertSame('completed', $adv->fresh()->status);

        // Approved sheet snapshot stays immutable even if attendance mutates afterward
        $snapshotNet = (float) $line->fresh()->net;
        AttendanceDay::query()->where('employee_id', $emp->id)->whereDate('work_date', '2026-12-26')->delete();
        app(SalarySheetBuilder::class)->refreshSheet($sheet->fresh());
        $this->assertSame($snapshotNet, (float) $line->fresh()->net);
    }

    public function test_unrostered_night_shift_rotation_on_day_profile_does_not_generate_fake_full_day_ot(): void
    {
        $org = $this->makeCompany('ROT');
        DepartmentWorkHour::query()->create([
            'department_id' => $org['department']->id,
            'hours_per_day' => 11.00,
            'weekday_start' => '08:30:00',
            'weekday_end' => '19:30:00',
            'sunday_start' => '08:30:00',
            'sunday_end' => '13:00:00',
            'works_sunday' => true,
            'night_weekday_start' => '19:30:00',
            'night_weekday_end' => '08:30:00',
            'night_works_sunday' => false,
        ]);
        $emp = $this->makeEmployee($org, 'ATB054');
        $emp->forceFill(['salary_type' => 'hours', 'joining_date' => '2026-12-01'])->save();
        EmployeeSalary::query()->create([
            'employee_id' => $emp->id,
            'gross_monthly' => 14500,
            'effective_from' => '2026-12-01',
        ]);

        // Unrostered night shift: worked 19:38 -> next morning 08:42 (0 day overlap, ~784m night work)
        AttendanceDay::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-12-17',
            'punch_in' => '19:38:00',
            'punch_out' => '08:42:00',
            'minutes_worked' => 784,
            'status' => 'present',
            'source' => 'manual',
        ]);

        // Legitimate Day + Night double shift on Dec 18 MUST STILL earn Day pay + Night OT!
        $devIn = Device::query()->create(['company_id' => $org['company']->id, 'name' => 'IN', 'register_id' => 'R-IN', 'punch_role' => Device::ROLE_IN, 'status' => 'online']);
        $devOut = Device::query()->create(['company_id' => $org['company']->id, 'name' => 'OUT', 'register_id' => 'R-OUT', 'punch_role' => Device::ROLE_OUT, 'status' => 'online']);
        foreach ([
            ['2026-12-18 08:30:00', $devIn->id, 'in'],
            ['2026-12-18 19:30:00', $devOut->id, 'out'],
            ['2026-12-18 20:00:00', $devIn->id, 'in'],
            ['2026-12-19 07:00:00', $devOut->id, 'out'],
        ] as $idx => [$at, $devId, $dir]) {
            AttendancePunch::query()->create([
                'employee_id' => $emp->id,
                'device_id' => $devId,
                'punched_at' => Carbon::parse($at, 'Asia/Kolkata'),
                'direction' => $dir,
                'external_key' => 'double-'.$idx,
            ]);
        }
        app(DeviceSync::class)->rebuild($emp, Carbon::parse('2026-12-18'));

        $pay = app(PayDayMath::class)->range($emp->fresh(), Carbon::parse('2026-12-17'), Carbon::parse('2026-12-18'));

        // Dec 17 rotated Night shift evaluated on 19:30-08:30: 8m late cut, 12m OT (08:30->08:42), NEVER 784m fake OT or full-day absent cut!
        $dec17 = $pay['days']['2026-12-17'];
        $this->assertSame('19:30–08:30', $dec17['window']);
        $this->assertSame(8, (int) $dec17['late']);
        $this->assertSame(12, (int) $dec17['ot_minutes']);
        $this->assertLessThan(20, (float) $dec17['cut_rupees']);

        // Dec 18 real Day + Night double shift still pays 660m (11h) OT!
        $dec18 = $pay['days']['2026-12-18'];
        $this->assertSame('08:30–19:30', $dec18['window']);
        $this->assertSame(0, (int) $dec18['late']);
        $this->assertSame(660, (int) $dec18['ot_minutes']);
    }
}
