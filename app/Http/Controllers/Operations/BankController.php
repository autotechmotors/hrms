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

        $accounts = CompanyBankAccount::query()->visibleTo($user)->where('company_id', $companyId)->orderByDesc('is_primary')->get();
        $sheets = SalarySheet::query()->where('company_id', $companyId)->where('status', 'approved')->with(['lines.employee.activeBankAccount'])->withCount('lines')->latest('id')->get();
        $picked = (int) $request->input('salary_sheet_id', old('salary_sheet_id', 0));
        $pickedSheet = $picked > 0 ? $sheets->firstWhere('id', $picked) : null;
        $readyCount = 0;
        $missingCount = 0;
        $reviewCount = 0;
        if ($pickedSheet) {
            foreach ($pickedSheet->lines as $line) {
                if ((float) $line->net <= 0) {
                    $reviewCount++;
                } elseif ($this->lineReady($line->employee?->activeBankAccount)) {
                    $readyCount++;
                } else {
                    $missingCount++;
                }
            }
        }

        return view('operations.bank.index', [
            'accounts' => $accounts,
            'batches' => PaymentBatch::query()->visibleTo($user)->where('company_id', $companyId)->with(['run', 'sheet', 'account'])->withCount('lines')->latest()->get(),
            'sheets' => $sheets,
            'pickedSheetId' => $pickedSheet?->id,
            'readyCount' => $readyCount,
            'missingCount' => $missingCount,
            'reviewCount' => $reviewCount,
            'placeholderDebit' => $accounts->contains(fn (CompanyBankAccount $account) => $this->placeholderDebit($account)),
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
        if ($this->placeholderDebit($account)) {
            return back()->withErrors(['company_bank_account_id' => 'Put the real company debit account on Bank before you prepare a file. Sample Bank is not a payout account.'])->withInput();
        }

        $ready = 0;
        $missing = 0;
        $review = 0;
        foreach ($sheet->lines as $line) {
            if ((float) $line->net <= 0) {
                $review++;
            } elseif ($this->lineReady($line->employee?->activeBankAccount)) {
                $ready++;
            } else {
                $missing++;
            }
        }
        if ($ready === 0) {
            $message = $review > 0
                ? 'Nobody on this sheet has a positive net with an active bank account. Review zero or negative pay before preparing a file.'
                : 'Nobody on this sheet has an active bank account. Add payout accounts, then prepare the file.';

            return back()->withErrors(['salary_sheet_id' => $message])->withInput();
        }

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
            if ($amount <= 0) {
                continue;
            }
            $bank = $line->employee?->activeBankAccount;
            if ($this->lineReady($bank)) {
                $total += $amount;
            }
            $batch->lines()->create([
                'employee_id' => $line->employee_id,
                'amount' => $amount,
                'account_last4' => $bank?->account_last4,
            ]);
        }
        $batch->update(['total' => round($total, 2)]);

        $message = 'Bulk payment file prepared. '.$ready.' ready from '.$account->label.' · '.$account->masked_account.'.';
        if ($missing > 0) {
            $message .= ' '.$missing.' missing bank stay on a separate sheet and are not in the Ready total.';
        }
        if ($review > 0) {
            $message .= ' '.$review.' zero or negative net stay off the bank file for payroll review.';
        }

        return back()->with('success', $message);
    }

    public function export(PaymentBatch $batch): StreamedResponse
    {
        $this->authorizeBank();
        abort_unless((int) $batch->company_id === $this->companyId(), 404);
        $batch->load(['lines.employee.activeBankAccount', 'account', 'run', 'sheet']);
        $batch->account?->makeVisible(['account_number']);
        $batch->update(['status' => 'exported']);

        $filename = $batch->sheet
            ? 'salary-payout-'.$batch->sheet->starts_on->format('Y-m-d').'.xlsx'
            : 'salary-payout-'.($batch->run?->period_year ?? 'file').'-'.str_pad((string) ($batch->run?->period_month ?? 0), 2, '0', STR_PAD_LEFT).'.xlsx';

        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $readyTab = $book->getActiveSheet();
        $readyTab->setTitle('Ready');
        $missingTab = $book->createSheet();
        $missingTab->setTitle('Missing bank');

        $readyHeaders = [
            'Debit Account Number',
            'Debit IFSC',
            'Employee Code',
            'Name',
            'Account Holder Name',
            'IFSC Code',
            'Account Number',
            'Net Salary',
        ];
        $missingHeaders = [
            'Employee Code',
            'Name',
            'Net Salary',
            'Missing',
        ];
        $this->writeHead($readyTab, $readyHeaders, 'H');
        $this->writeHead($missingTab, $missingHeaders, 'D');

        $debitAccount = (string) ($batch->account?->account_number ?? '');
        $debitIfsc = (string) ($batch->account?->ifsc ?? '');
        $readyRow = 2;
        $missingRow = 2;
        foreach ($batch->lines as $line) {
            $person = $line->employee;
            $bank = $person?->activeBankAccount;
            if ($this->lineReady($bank)) {
                $readyTab->setCellValueExplicit('A'.$readyRow, $debitAccount, DataType::TYPE_STRING);
                $readyTab->setCellValueExplicit('B'.$readyRow, $debitIfsc, DataType::TYPE_STRING);
                $readyTab->setCellValueExplicit('C'.$readyRow, (string) ($person?->employee_code ?? ''), DataType::TYPE_STRING);
                $readyTab->setCellValue('D'.$readyRow, (string) ($person?->full_name ?? ''));
                $readyTab->setCellValue('E'.$readyRow, (string) ($bank?->beneficiary_name ?? ''));
                $readyTab->setCellValueExplicit('F'.$readyRow, (string) ($bank?->ifsc ?? ''), DataType::TYPE_STRING);
                $readyTab->setCellValueExplicit('G'.$readyRow, (string) ($bank?->account_number ?? ''), DataType::TYPE_STRING);
                $readyTab->setCellValue('H'.$readyRow, SalarySheetMoney::up($line->amount));
                $readyRow++;
                continue;
            }
            $missingTab->setCellValueExplicit('A'.$missingRow, (string) ($person?->employee_code ?? ''), DataType::TYPE_STRING);
            $missingTab->setCellValue('B'.$missingRow, (string) ($person?->full_name ?? ''));
            $missingTab->setCellValue('C'.$missingRow, SalarySheetMoney::up($line->amount));
            $missingTab->setCellValue('D'.$missingRow, 'No active bank account');
            $missingRow++;
        }

        $this->finishSheet($readyTab, $readyRow, 'H', 'H');
        $this->finishSheet($missingTab, $missingRow, 'D', 'C');
        $book->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeHead(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $tab, array $headers, string $lastColumn): void
    {
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 1], $header);
        }
        $tab->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $tab->getRowDimension(1)->setRowHeight(22);
    }

    private function finishSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $tab, int $nextRow, string $lastColumn, string $amountColumn): void
    {
        if ($nextRow > 2) {
            $last = $nextRow - 1;
            $tab->getStyle('A1:'.$lastColumn.$last)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
            $tab->getStyle($amountColumn.'2:'.$amountColumn.$last)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $tab->getStyle($amountColumn.'2:'.$amountColumn.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
        foreach (range('A', $lastColumn) as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }
    }

    private function lineReady(mixed $bank): bool
    {
        return $bank
            && filled($bank->ifsc)
            && filled($bank->account_number);
    }

    private function placeholderDebit(CompanyBankAccount $account): bool
    {
        return strcasecmp((string) $account->bank_name, 'Sample Bank') === 0
            || strtoupper((string) $account->ifsc) === 'SBIN0001234';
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
