<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\CompanyBankAccount;
use App\Models\PaymentBatch;
use App\Models\SalarySheet;
use App\Support\SalarySheetMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BankController extends Controller
{
    use UsesWorkspace;

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(
            $user->hasPermission('bank.view')
            || $user->hasPermission('bank_accounts.view')
            || $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('payments.release'),
            403,
        );
        $companyId = $this->companyId();
        $this->keepOnePrimary($companyId);

        return view('operations.bank.index', [
            'accounts' => CompanyBankAccount::query()->visibleTo($user)->where('company_id', $companyId)->orderByDesc('is_primary')->get(),
            'batches' => PaymentBatch::query()->visibleTo($user)->where('company_id', $companyId)->with(['run', 'sheet', 'account'])->withCount('lines')->latest()->get(),
            'sheets' => SalarySheet::query()->where('company_id', $companyId)->where('status', 'approved')->withCount('lines')->latest('id')->get(),
            'canEdit' => $user->hasPermission('bank_accounts.manage') || $user->hasPermission('payments.release'),
        ]);
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $this->authorizeBank();
        $gst = strtoupper(preg_replace('/\s+/', '', $request->string('gst_number')->toString()) ?? '');
        $request->merge([
            'gst_number' => $gst === '' ? null : $gst,
            'ifsc' => strtoupper(trim($request->string('ifsc')->toString())),
        ]);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'account_holder' => ['required', 'string', 'max:120'],
            'bank_name' => ['required', 'string', 'max:120'],
            'branch_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'min:6', 'max:30'],
            'ifsc' => ['required', 'string', 'max:20'],
            'gst_number' => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]Z[A-Z0-9]$/'],
            'is_primary' => ['nullable', 'boolean'],
        ]);
        $companyId = $this->companyId();
        $makePrimary = $request->boolean('is_primary')
            || ! CompanyBankAccount::query()->where('company_id', $companyId)->where('is_primary', true)->exists();
        if ($makePrimary) {
            CompanyBankAccount::query()->where('company_id', $companyId)->update(['is_primary' => false]);
        }

        CompanyBankAccount::query()->create([
            'company_id' => $companyId,
            'label' => $data['label'],
            'account_holder' => $data['account_holder'],
            'bank_name' => $data['bank_name'],
            'branch_name' => $data['branch_name'] ?? null,
            'account_number' => $data['account_number'],
            'account_last4' => substr(preg_replace('/\D/', '', $data['account_number']) ?: $data['account_number'], -4),
            'ifsc' => $data['ifsc'],
            'gst_number' => $data['gst_number'] ?? null,
            'is_primary' => $makePrimary,
        ]);
        $this->keepOnePrimary($companyId);

        return back()->with('success', 'Company bank account saved. The full number is stored encrypted.');
    }

    public function storeBatch(Request $request): RedirectResponse
    {
        $this->authorizeBank();
        $companyId = $this->companyId();
        $data = $request->validate([
            'salary_sheet_id' => ['required', 'integer'],
            'company_bank_account_id' => ['required', 'integer'],
            'scheduled_on' => ['required', 'date'],
        ]);
        $sheet = SalarySheet::query()->where('company_id', $companyId)->where('status', 'approved')->findOrFail($data['salary_sheet_id']);
        $account = CompanyBankAccount::query()->visibleTo($request->user())->where('company_id', $companyId)->findOrFail($data['company_bank_account_id']);
        $sheet->load('lines.employee.activeBankAccount');

        $batch = PaymentBatch::query()->create([
            'company_id' => $companyId,
            'salary_sheet_id' => $sheet->id,
            'company_bank_account_id' => $account->id,
            'scheduled_on' => $data['scheduled_on'],
            'status' => 'draft',
            'total' => 0,
        ]);
        $total = 0;
        foreach ($sheet->lines as $line) {
            $amount = (float) $line->net;
            $total += $amount;
            $batch->lines()->create([
                'employee_id' => $line->employee_id,
                'amount' => $amount,
                'account_last4' => $line->employee?->activeBankAccount?->account_last4,
            ]);
        }
        $batch->update(['total' => round($total, 2)]);

        return back()->with('success', 'Bulk payment file prepared. Each line is that person\'s salary net, from the company account to their account. Download it and upload it to the bank.');
    }

    public function export(PaymentBatch $batch): StreamedResponse
    {
        $this->authorizeBank();
        abort_unless((int) $batch->company_id === $this->companyId(), 404);
        $batch->load(['lines.employee.activeBankAccount', 'account', 'run', 'sheet']);
        $batch->update(['status' => 'exported']);

        $filename = $batch->sheet
            ? 'salary-payout-'.$batch->sheet->starts_on->format('Y-m-d').'.xlsx'
            : 'salary-payout-'.($batch->run?->period_year ?? 'file').'-'.str_pad((string) ($batch->run?->period_month ?? 0), 2, '0', STR_PAD_LEFT).'.xlsx';

        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $tab = $book->getActiveSheet();
        $tab->setTitle('Payout');
        $headers = [
            'Employee Code',
            'Name',
            'Account Holder Name',
            'IFSC Code',
            'Account Number',
            'Net Salary',
        ];
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 1], $header);
        }
        $tab->getStyle('A1:F1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $tab->getRowDimension(1)->setRowHeight(22);

        $row = 2;
        foreach ($batch->lines as $line) {
            $person = $line->employee;
            $bank = $person?->activeBankAccount;
            $tab->setCellValueExplicit('A'.$row, (string) ($person?->employee_code ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('B'.$row, (string) ($person?->full_name ?? ''));
            $tab->setCellValue('C'.$row, (string) ($bank?->beneficiary_name ?? ''));
            $tab->setCellValueExplicit('D'.$row, (string) ($bank?->ifsc ?? ''), DataType::TYPE_STRING);
            $tab->setCellValueExplicit('E'.$row, (string) ($bank?->account_number ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('F'.$row, SalarySheetMoney::up($line->amount));
            $row++;
        }

        if ($row > 2) {
            $last = $row - 1;
            $tab->getStyle('A1:F'.$last)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
            $tab->getStyle('F2:F'.$last)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $tab->getStyle('F2:F'.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
        foreach (range('A', 'F') as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function keepOnePrimary(int $companyId): void
    {
        $primary = CompanyBankAccount::query()
            ->where('company_id', $companyId)
            ->where('is_primary', true)
            ->orderBy('id')
            ->pluck('id');

        if ($primary->count() === 1) {
            return;
        }

        $keep = $primary->first()
            ?? CompanyBankAccount::query()->where('company_id', $companyId)->orderBy('id')->value('id');

        if (! $keep) {
            return;
        }

        CompanyBankAccount::query()->where('company_id', $companyId)->whereKeyNot($keep)->update(['is_primary' => false]);
        CompanyBankAccount::query()->whereKey($keep)->update(['is_primary' => true]);
    }
}
