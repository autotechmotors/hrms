<?php

namespace App\Services\Operations;

use App\Models\Advance;
use App\Models\AdvancePayoutSheet;
use App\Models\CompanyBankAccount;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Support\SalarySheetMoney;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdvancePayoutService
{
    public function __construct(private readonly KotakBankExporter $exporter) {}

    /**
     * Approved advances whose request date or approve date sits in the range,
     * and that are not already on a generated payout sheet.
     *
     * @param  list<int>|null  $onlyAdvanceIds
     * @return Collection<int, Advance>
     */
    public function candidates(int $companyId, User $user, string $from, string $to, ?int $departmentId, ?array $onlyAdvanceIds = null): Collection
    {
        $fromAt = Carbon::parse($from, 'Asia/Kolkata')->startOfDay();
        $toAt = Carbon::parse($to, 'Asia/Kolkata')->endOfDay();
        $visible = Employee::query()->visibleTo($user)->where('company_id', $companyId)->pluck('id');

        return Advance::query()
            ->with(['employee.department', 'employee.activeBankAccount', 'decider.employee', 'author.employee'])
            ->whereIn('employee_id', $visible->all() ?: [0])
            ->whereIn('status', ['active', 'completed'])
            ->whereDoesntHave('payoutLine')
            ->when(
                $onlyAdvanceIds !== null && $onlyAdvanceIds !== [],
                fn ($query) => $query->whereIn('id', $onlyAdvanceIds),
                fn ($query) => $query->where(function ($inner) use ($fromAt, $toAt, $from, $to): void {
                    $inner->whereBetween('starts_on', [$from, $to])
                        ->orWhereBetween('created_at', [$fromAt, $toAt])
                        ->orWhereBetween('decided_at', [$fromAt, $toAt]);
                })
            )
            ->when($departmentId, fn ($query) => $query->whereHas('employee', fn ($employee) => $employee->where('department_id', $departmentId)))
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>|null  $onlyAdvanceIds
     * @return array{ready: int, kotak: int, other: int, missing: int, kotak_amount: float, other_amount: float, missing_names: list<string>, rows: list<array<string, mixed>>}
     */
    public function preview(int $companyId, User $user, string $from, string $to, ?int $departmentId, ?array $onlyAdvanceIds = null): array
    {
        $kotak = 0;
        $other = 0;
        $missing = 0;
        $kotakAmount = 0.0;
        $otherAmount = 0.0;
        $missingNames = [];
        $rows = [];

        foreach ($this->candidates($companyId, $user, $from, $to, $departmentId, $onlyAdvanceIds) as $advance) {
            $bank = $advance->employee?->activeBankAccount;
            $ready = $this->exporter->lineReady($bank);
            $bucket = ! $ready ? 'missing' : ($this->exporter->isKotakAccount($bank) ? 'kotak' : 'other');
            $amount = (float) $advance->amount;
            if ($bucket === 'kotak') {
                $kotak++;
                $kotakAmount += $amount;
            } elseif ($bucket === 'other') {
                $other++;
                $otherAmount += $amount;
            } else {
                $missing++;
                if ($advance->employee) {
                    $missingNames[] = $advance->employee->employee_code.' · '.$advance->employee->full_name;
                }
            }
            $approver = $advance->decider?->employee;
            $rows[] = [
                'advance_id' => (int) $advance->id,
                'employee' => $advance->employee?->full_name,
                'code' => $advance->employee?->employee_code,
                'department' => $advance->employee?->department?->name,
                'title' => $advance->title,
                'amount' => $amount,
                'bucket' => $bucket,
                'approved_by' => $approver
                    ? ($approver->full_name.' ('.$approver->employee_code.')')
                    : ($advance->decider?->name ?? '—'),
                'requested_at' => optional($advance->created_at)?->timezone('Asia/Kolkata')->format('d M Y h:i A'),
                'decided_at' => optional($advance->decided_at)?->timezone('Asia/Kolkata')->format('d M Y h:i A'),
            ];
        }

        return [
            'ready' => $kotak + $other,
            'kotak' => $kotak,
            'other' => $other,
            'missing' => $missing,
            'kotak_amount' => $kotakAmount,
            'other_amount' => $otherAmount,
            'missing_names' => array_slice(array_values(array_unique($missingNames)), 0, 5),
            'rows' => $rows,
        ];
    }

    /**
     * @param  list<int>|null  $onlyAdvanceIds
     */
    public function generate(int $companyId, User $user, string $from, string $to, ?int $departmentId, ?array $onlyAdvanceIds = null): AdvancePayoutSheet
    {
        $account = $this->debitAccount($companyId);
        $preview = $this->preview($companyId, $user, $from, $to, $departmentId, $onlyAdvanceIds);
        if ($preview['ready'] === 0) {
            throw ValidationException::withMessages([
                'from' => __('No approved advance with a bank account is ready in this date range.'),
            ]);
        }

        return DB::transaction(function () use ($companyId, $user, $from, $to, $departmentId, $account, $preview, $onlyAdvanceIds): AdvancePayoutSheet {
            $sheet = AdvancePayoutSheet::query()->create([
                'company_id' => $companyId,
                'company_bank_account_id' => $account->id,
                'department_id' => $departmentId,
                'generated_by' => $user->id,
                'from_on' => $from,
                'to_on' => $to,
                'kotak_count' => $preview['kotak'],
                'other_count' => $preview['other'],
                'missing_count' => $preview['missing'],
                'kotak_amount' => $preview['kotak_amount'],
                'other_amount' => $preview['other_amount'],
                'generated_at' => now(),
            ]);

            foreach ($this->candidates($companyId, $user, $from, $to, $departmentId, $onlyAdvanceIds) as $advance) {
                $bank = $advance->employee?->activeBankAccount;
                $ready = $this->exporter->lineReady($bank);
                $bucket = ! $ready ? 'missing' : ($this->exporter->isKotakAccount($bank) ? 'kotak' : 'other');
                $sheet->lines()->create([
                    'advance_id' => $advance->id,
                    'employee_id' => $advance->employee_id,
                    'amount' => $advance->amount,
                    'bucket' => $bucket,
                    'requested_at' => $advance->created_at,
                    'decided_at' => $advance->decided_at,
                ]);
            }

            return $sheet->fresh([
                'generator.employee',
                'department',
                'lines.employee.department',
                'lines.employee.activeBankAccount',
                'lines.advance.decider.employee',
                'lines.advance.author.employee',
            ]);
        });
    }

    /**
     * Consolidated ready payout rows (both Kotak & Other) for clean Payout Excel export.
     *
     * @return list<array{
     *     code: string,
     *     name: string,
     *     department: string,
     *     ifsc: string,
     *     beneficiary_name: string,
     *     account_number: string,
     *     amount: int,
     *     bucket_label: string,
     *     approved_by: string,
     *     approved_at: string
     * }>
     */
    public function payoutExcelRows(AdvancePayoutSheet $sheet): array
    {
        $sheet->loadMissing([
            'lines.employee.department',
            'lines.employee.activeBankAccount',
            'lines.advance.decider.employee',
        ]);

        $rows = [];
        foreach ($sheet->lines as $line) {
            if (! in_array($line->bucket, [KotakBankExporter::FORMAT_KOTAK, KotakBankExporter::FORMAT_OTHER], true)) {
                continue;
            }
            $bank = $line->employee?->activeBankAccount;
            if (! $this->exporter->lineReady($bank)) {
                continue;
            }
            $bank->makeVisible(['account_number']);
            $deciderEmp = $line->advance?->decider?->employee;
            $approvedBy = $deciderEmp
                ? ($deciderEmp->full_name.' ('.$deciderEmp->employee_code.')')
                : ($line->advance?->decider?->name ?? '—');

            $rows[] = [
                'code' => (string) ($line->employee?->employee_code ?? ''),
                'name' => (string) ($line->employee?->full_name ?? ''),
                'department' => (string) ($line->employee?->department?->name ?? '—'),
                'ifsc' => strtoupper(trim((string) $bank->ifsc)),
                'beneficiary_name' => trim((string) ($bank->beneficiary_name ?: ($line->employee?->full_name ?? ''))),
                'account_number' => trim((string) $bank->account_number),
                'amount' => (int) round(SalarySheetMoney::up((float) $line->amount)),
                'bucket_label' => $line->bucket === KotakBankExporter::FORMAT_KOTAK ? 'Kotak to Kotak' : 'Kotak to Other',
                'approved_by' => $approvedBy,
                'approved_at' => $line->decided_at ? $line->decided_at->timezone('Asia/Kolkata')->format('d M Y h:i A') : '',
            ];
        }

        return $rows;
    }

    public function deleteSheet(AdvancePayoutSheet $sheet): void
    {
        DB::transaction(function () use ($sheet): void {
            $sheet->lines()->delete();
            $sheet->delete();
        });
    }

    /**
     * @return list<array{amount: int, ifsc: string, account_number: string, beneficiary_name: string}>
     */
    public function excelRows(AdvancePayoutSheet $sheet, string $format): array
    {
        $sheet->loadMissing(['lines.employee.activeBankAccount']);
        $rows = [];
        foreach ($sheet->lines as $line) {
            if ($line->bucket !== $format) {
                continue;
            }
            $bank = $line->employee?->activeBankAccount;
            if (! $this->exporter->lineReady($bank)) {
                continue;
            }
            $bank->makeVisible(['account_number']);
            $rows[] = [
                'amount' => (int) round(SalarySheetMoney::up((float) $line->amount)),
                'ifsc' => strtoupper(trim((string) $bank->ifsc)),
                'account_number' => trim((string) $bank->account_number),
                'beneficiary_name' => trim((string) ($bank->beneficiary_name ?: ($line->employee?->full_name ?? ''))),
            ];
        }

        return $rows;
    }

    public function debitAccount(int $companyId): CompanyBankAccount
    {
        $account = CompanyBankAccount::query()
            ->where('company_id', $companyId)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->first();
        if (! $account) {
            throw ValidationException::withMessages([
                'account' => __('Save the company debit account on Bank before generating an advance payout file.'),
            ]);
        }
        if (strcasecmp((string) $account->bank_name, 'Sample Bank') === 0 || strtoupper((string) $account->ifsc) === 'SBIN0001234') {
            throw ValidationException::withMessages([
                'account' => __('Put the real company debit account on Bank before you prepare a file. Sample Bank is not a payout account.'),
            ]);
        }

        return $account;
    }

    public function departmentId(int $companyId, User $user, mixed $value): ?int
    {
        $id = (int) $value;
        if ($id <= 0) {
            return null;
        }

        $department = Department::query()
            ->visibleTo($user)
            ->where('company_id', $companyId)
            ->whereKey($id)
            ->first();
        if (! $department) {
            throw ValidationException::withMessages([
                'department_id' => __('Choose a department you can see, or All departments.'),
            ]);
        }

        return (int) $department->id;
    }
}
