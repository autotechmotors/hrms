<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\Concerns\UsesWorkspace;
use App\Models\CompanyBankAccount;
use App\Models\PaymentBatch;
use App\Models\SalarySheet;
use App\Services\Operations\KotakBankExporter;
use App\Support\SalarySheetMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

    public function __construct(private readonly KotakBankExporter $exporter) {}

    public function index(Request $request): View
    {
        $this->authorizeBankRead($request);
        $companyId = $this->companyId();
        $this->keepOnePrimary($companyId);

        $accounts = CompanyBankAccount::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->withCount('batches')
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get();

        $sheets = SalarySheet::query()
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->with(['lines.employee.activeBankAccount'])
            ->withCount('lines')
            ->latest('id')
            ->get();

        $pickedIds = $this->requestedSheetIds($request, true)
            ->filter(fn (int $id): bool => $sheets->contains('id', $id))
            ->values();

        $summary = $pickedIds->isNotEmpty()
            ? $this->summarizeSheets($sheets->whereIn('id', $pickedIds->all()))
            : $this->emptySummary();

        $batches = PaymentBatch::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->with(['run', 'sheet', 'account', 'lines.employee.activeBankAccount'])
            ->withCount('lines')
            ->latest()
            ->get();

        $batchSheetMap = $this->loadBatchSheetMap($batches);
        foreach ($batches as $batch) {
            $split = $this->exporter->splitBatchLines($batch);
            $batch->setAttribute('kotak_count', count($split['kotak']));
            $batch->setAttribute('other_count', count($split['other']));
            $batch->setAttribute(
                'sheets_collection',
                collect($batch->resolvedSheetIds())->map(fn (int $id) => $batchSheetMap->get($id))->filter()->values(),
            );
        }

        return view('operations.bank.index', [
            'accounts' => $accounts,
            'batches' => $batches,
            'sheets' => $sheets,
            'pickedSheetIds' => $pickedIds->all(),
            'pickedSheetId' => $pickedIds->first(),
            'readyCount' => $summary['ready'],
            'kotakCount' => $summary['kotak'],
            'otherCount' => $summary['other'],
            'missingCount' => $summary['missing'],
            'reviewCount' => $summary['review'],
            'placeholderDebit' => $accounts->contains(fn (CompanyBankAccount $account) => $this->placeholderDebit($account)),
            'canEdit' => $request->user()->hasPermission('bank_accounts.manage') || $request->user()->hasPermission('payments.release'),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->authorizeBankRead($request);
        $companyId = $this->companyId();
        $ids = $this->requestedSheetIds($request, false);
        if ($ids->isEmpty()) {
            return response()->json($this->emptySummary());
        }

        $sheets = SalarySheet::query()
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereIn('id', $ids->all())
            ->with(['lines.employee.activeBankAccount'])
            ->get();

        $summary = $this->summarizeSheets($sheets);

        return response()->json([
            'ready' => $summary['ready'],
            'kotak' => $summary['kotak'],
            'other' => $summary['other'],
            'missing' => $summary['missing'],
            'review' => $summary['review'],
            'total' => round($summary['total'], 2),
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
            'ifsc' => ['nullable', 'string', 'max:20'],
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
            'ifsc' => (string) ($data['ifsc'] ?? ''),
            'gst_number' => $data['gst_number'] ?? null,
            'is_primary' => $makePrimary,
        ]);
        $this->keepOnePrimary($companyId);

        return back()->with('success', 'Company bank account saved. The full number is stored encrypted.');
    }

    public function destroyAccount(Request $request, CompanyBankAccount $account): RedirectResponse|JsonResponse
    {
        $this->authorizeBank();
        $companyId = $this->companyId();
        abort_unless((int) $account->company_id === $companyId, 404);

        if (PaymentBatch::query()->where('company_bank_account_id', $account->id)->exists()) {
            $message = 'This account is linked to existing payment files. Delete those payment files first before deleting the company account.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->withErrors(['bank' => $message]);
        }

        $label = $account->label;
        $account->delete();
        $this->keepOnePrimary($companyId);

        $nextPrimary = CompanyBankAccount::query()
            ->where('company_id', $companyId)
            ->where('is_primary', true)
            ->first();

        $message = $label.' removed.';
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'primary' => $nextPrimary ? [
                    'id' => $nextPrimary->id,
                    'label' => $nextPrimary->label,
                    'masked_account' => $nextPrimary->masked_account,
                    'bank_name' => $nextPrimary->bank_name,
                    'ifsc' => $nextPrimary->ifsc,
                ] : null,
            ]);
        }

        return back()->with('success', $message);
    }

    public function storeBatch(Request $request): RedirectResponse
    {
        $this->authorizeBank();
        $companyId = $this->companyId();

        $singleLegacyInput = $request->has('salary_sheet_id') && ! $request->has('salary_sheet_ids');
        $ids = $this->requestedSheetIds($request, false)->all();
        $request->merge(['salary_sheet_ids' => $ids]);
        $data = $request->validate([
            'salary_sheet_ids' => ['required', 'array', 'min:1'],
            'salary_sheet_ids.*' => ['integer'],
            'company_bank_account_id' => ['required', 'integer'],
            'scheduled_on' => ['required', 'date'],
        ]);

        $sheetsById = SalarySheet::query()
            ->where('company_id', $companyId)
            ->where('status', 'approved')
            ->whereIn('id', $data['salary_sheet_ids'])
            ->with('lines.employee.activeBankAccount')
            ->get()
            ->keyBy('id');

        abort_if($sheetsById->count() !== count($data['salary_sheet_ids']), 404);

        $orderedSheets = collect($data['salary_sheet_ids'])
            ->map(fn (int $id) => $sheetsById->get($id))
            ->filter()
            ->values();

        $account = CompanyBankAccount::query()
            ->visibleTo($request->user())
            ->where('company_id', $companyId)
            ->findOrFail($data['company_bank_account_id']);

        if ($this->placeholderDebit($account)) {
            return back()->withErrors(['company_bank_account_id' => 'Put the real company debit account on Bank before you prepare a file. Sample Bank is not a payout account.'])->withInput();
        }

        $summary = $this->summarizeSheets($orderedSheets);
        if ($summary['ready'] === 0) {
            $message = $summary['review'] > 0
                ? 'Nobody on the selected sheets has a positive net with an active bank account. Review zero or negative pay before preparing a file.'
                : 'Nobody on the selected sheets has an active bank account. Add payout accounts, then prepare the file.';

            $errorKey = $singleLegacyInput
                ? 'salary_sheet_id'
                : 'salary_sheet_ids';

            return back()->withErrors([$errorKey => $message])->withInput();
        }

        DB::transaction(function () use ($companyId, $orderedSheets, $data, $account, $summary): void {
            $batch = PaymentBatch::query()->create([
                'company_id' => $companyId,
                'salary_sheet_id' => $orderedSheets->first()->id,
                'salary_sheet_ids' => $data['salary_sheet_ids'],
                'company_bank_account_id' => $account->id,
                'scheduled_on' => $data['scheduled_on'],
                'status' => 'draft',
                'total' => round($summary['total'], 2),
            ]);

            foreach ($summary['entries'] as $entry) {
                $batch->lines()->create($entry);
            }
        });

        $message = 'Bulk payment file prepared. '.$summary['ready'].' ready ('.$summary['kotak'].' Kotak, '.$summary['other'].' Other) from '.$account->label.' · '.$account->masked_account.'.';
        if ($summary['missing'] > 0) {
            $message .= ' '.$summary['missing'].' missing bank stay on a separate sheet and are not in the Ready total.';
        }
        if ($summary['review'] > 0) {
            $message .= ' '.$summary['review'].' zero or negative net stay off the bank file for payroll review.';
        }

        return back()->with('success', $message);
    }

    public function destroyBatch(Request $request, PaymentBatch $batch): RedirectResponse|JsonResponse
    {
        $this->authorizeBank();
        abort_unless((int) $batch->company_id === $this->companyId(), 404);

        DB::transaction(function () use ($batch): void {
            $batch->lines()->delete();
            $batch->delete();
        });

        $message = 'Payment file deleted.';
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    public function export(Request $request, PaymentBatch $batch): StreamedResponse
    {
        $this->authorizeBank();
        abort_unless((int) $batch->company_id === $this->companyId(), 404);
        $batch->load(['lines.employee.activeBankAccount', 'account', 'company', 'run', 'sheet']);
        $batch->account?->makeVisible(['account_number']);
        $batch->update(['status' => 'exported']);

        $format = strtolower(trim((string) $request->query('format', KotakBankExporter::FORMAT_STANDARD)));
        if (! in_array($format, [KotakBankExporter::FORMAT_STANDARD, KotakBankExporter::FORMAT_KOTAK, KotakBankExporter::FORMAT_OTHER], true)) {
            $format = KotakBankExporter::FORMAT_STANDARD;
        }

        $sheets = SalarySheet::query()
            ->whereIn('id', $batch->resolvedSheetIds())
            ->orderBy('starts_on')
            ->get();

        $book = match ($format) {
            KotakBankExporter::FORMAT_KOTAK => $this->exporter->kotakToKotak($batch, $sheets),
            KotakBankExporter::FORMAT_OTHER => $this->exporter->kotakToOther($batch),
            default => $this->buildStandardWorkbook($batch),
        };
        $filename = $this->exporter->filename($batch, $format);

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function authorizeBankRead(Request $request): void
    {
        $user = $request->user();
        abort_unless(
            $user->hasPermission('bank.view')
            || $user->hasPermission('bank_accounts.view')
            || $user->hasPermission('bank_accounts.manage')
            || $user->hasPermission('payments.release'),
            403,
        );
    }

    /**
     * Collect selected salary sheet IDs from either `salary_sheet_ids[]` or legacy `salary_sheet_id`.
     *
     * @return Collection<int, int>
     */
    private function requestedSheetIds(Request $request, bool $includeOld): Collection
    {
        $multi = $request->input('salary_sheet_ids');
        $single = $request->input('salary_sheet_id');
        if ($includeOld) {
            $multi = $multi ?? old('salary_sheet_ids');
            $single = $single ?? old('salary_sheet_id');
        }

        return collect(is_array($multi) ? $multi : [])
            ->merge($single ? [$single] : [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();
    }

    /**
     * @return array{ready: int, kotak: int, other: int, missing: int, review: int, total: float, entries: array<int, array{employee_id: int, amount: float, account_last4: string|null}>}
     */
    private function emptySummary(): array
    {
        return ['ready' => 0, 'kotak' => 0, 'other' => 0, 'missing' => 0, 'review' => 0, 'total' => 0.0, 'entries' => []];
    }

    /**
     * Aggregate employee payouts across one or more approved salary sheets.
     *
     * @param  Collection<int, SalarySheet>  $sheets
     * @return array{ready: int, kotak: int, other: int, missing: int, review: int, total: float, entries: array<int, array{employee_id: int, amount: float, account_last4: string|null}>}
     */
    private function summarizeSheets(Collection $sheets): array
    {
        $grouped = $sheets
            ->flatMap(fn (SalarySheet $sheet) => $sheet->lines)
            ->groupBy('employee_id');

        $ready = 0;
        $kotak = 0;
        $other = 0;
        $missing = 0;
        $review = 0;
        $total = 0.0;
        $entries = [];

        foreach ($grouped as $employeeId => $lines) {
            $amount = round((float) $lines->sum('net'), 2);
            if ($amount <= 0) {
                $review++;
                continue;
            }
            $employee = $lines->first()?->employee;
            $bank = $employee?->activeBankAccount;
            if ($this->exporter->lineReady($bank)) {
                $ready++;
                if ($this->exporter->isKotakAccount($bank)) {
                    $kotak++;
                } else {
                    $other++;
                }
                $total += $amount;
            } else {
                $missing++;
            }

            $entries[] = [
                'employee_id' => (int) $employeeId,
                'amount' => $amount,
                'account_last4' => $bank?->account_last4,
            ];
        }

        return [
            'ready' => $ready,
            'kotak' => $kotak,
            'other' => $other,
            'missing' => $missing,
            'review' => $review,
            'total' => $total,
            'entries' => $entries,
        ];
    }

    /**
     * @param  Collection<int, PaymentBatch>  $batches
     * @return Collection<int, SalarySheet>
     */
    private function loadBatchSheetMap(Collection $batches): Collection
    {
        $ids = $batches
            ->flatMap(fn (PaymentBatch $batch): array => $batch->resolvedSheetIds())
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return collect();
        }

        return SalarySheet::query()
            ->whereIn('id', $ids)
            ->with('department')
            ->get()
            ->keyBy('id');
    }

    private function buildStandardWorkbook(PaymentBatch $batch): Spreadsheet
    {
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
            if ($this->exporter->lineReady($bank)) {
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

        return $book;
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
