<?php

namespace App\Services\Operations;

use App\Models\CompanyBankAccount;
use App\Models\PaymentBatch;
use App\Models\PaymentBatchLine;
use App\Models\SalarySheet;
use App\Support\BankName;
use App\Support\SalarySheetMoney;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class KotakBankExporter
{
    private const COMPANY_NAME = 'AUTOTECH MOTORS';

    private const FACTORY_ADDRESS_LINE = 'PLOT NO. 1 TO 20, BLOCK NO. 187,PRAMUKH PARK INDUSTRIAL, BAGUMARA,';

    private const FACTORY_LOCALITY_PHONE = 'Palsana, Surat            Mo: 9879422176';

    private const BANK_BRANCH_LINE = 'KOTAK MAHINDRA BANK, KADODRA';

    private const BANK_CITY_LINE = 'SURAT';

    public const FORMAT_STANDARD = 'standard';

    public const FORMAT_KOTAK = 'kotak';

    public const FORMAT_OTHER = 'other';

    public const FORMAT_PAYOUT = 'payout';

    public function isKotakIfsc(?string $ifsc): bool
    {
        return str_starts_with(strtoupper(trim((string) $ifsc)), 'KKBK');
    }

    public function lineReady(mixed $bank): bool
    {
        return BankName::accountReady($bank);
    }

    public function isKotakAccount(mixed $bank): bool
    {
        return BankName::accountIsKotak($bank);
    }

    /**
     * Split ready positive-net lines in a batch into Kotak (KKBK*) and Other IFSC buckets.
     *
     * @return array{
     *     kotak: array<int, array{amount: int, ifsc: string, account_number: string, beneficiary_name: string}>,
     *     other: array<int, array{amount: int, ifsc: string, account_number: string, beneficiary_name: string}>
     * }
     */
    public function splitBatchLines(PaymentBatch $batch): array
    {
        $kotak = [];
        $other = [];

        foreach ($batch->lines as $line) {
            /** @var PaymentBatchLine $line */
            $amount = (float) $line->amount;
            $bank = $line->employee?->activeBankAccount;
            if ($amount <= 0 || ! $this->lineReady($bank)) {
                continue;
            }

            $entry = [
                'amount' => (int) round(SalarySheetMoney::up($amount)),
                'ifsc' => strtoupper(trim((string) $bank->ifsc)),
                'account_number' => trim((string) $bank->account_number),
                'beneficiary_name' => trim((string) ($bank->beneficiary_name ?: ($line->employee?->full_name ?? ''))),
            ];

            if ($this->isKotakAccount($bank)) {
                $kotak[] = $entry;
            } else {
                $other[] = $entry;
            }
        }

        return ['kotak' => $kotak, 'other' => $other];
    }

    public function filename(PaymentBatch $batch, string $format): string
    {
        $stamp = ($batch->scheduled_on ?: now())->format('d-m-y');

        return match ($format) {
            self::FORMAT_KOTAK => $stamp.'_KOTAK_TO_KOTAK.xlsx',
            self::FORMAT_OTHER => $stamp.'_KOTAK_TO_OTHER.xlsx',
            default => $batch->sheet
                ? 'salary-payout-'.$batch->sheet->starts_on->format('Y-m-d').'.xlsx'
                : 'salary-payout-'.($batch->run?->period_year ?? 'file').'-'.str_pad((string) ($batch->run?->period_month ?? 0), 2, '0', STR_PAD_LEFT).'.xlsx',
        };
    }

    /**
     * @param  Collection<int, SalarySheet>  $sheets
     */
    public function kotakToKotak(PaymentBatch $batch, Collection $sheets): Spreadsheet
    {
        $split = $this->splitBatchLines($batch);
        $period = $this->periodLabel($batch, $sheets);
        $headerPeriod = $this->headerPeriodLabel($batch, $sheets, $period);
        $senderAddress = $this->senderAddress($batch);

        return $this->buildKotakWorkbook(
            batch: $batch,
            lastColumn: 'J',
            headerRowText: $this->internalHeaderText($batch, $headerPeriod),
            headerRowHeight: 285.75,
            headerFontSize: 16,
            headers: [
                'SR NO',
                'AMOUNT',
                'TXN DATE',
                'SENDING CUSTOMER AC NO',
                'BENEFICIARY AC TYPE',
                'BENEFICIARY AC NO',
                'BENEFICIARY NAME',
                'SENDER ADDRESS',
                'PAYMENT DETAIL 1',
                'PAYMENT DETAIL 2',
            ],
            widths: [
                'A' => 6,
                'B' => 11,
                'C' => 12,
                'D' => 24.5,
                'E' => 20,
                'F' => 22,
                'G' => 46,
                'H' => 16.5,
                'I' => 18.5,
                'J' => 27.5,
            ],
            rows: array_map(fn (array $row, int $i): array => [
                'A' => ['v' => (string) ($i + 1), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'B' => ['v' => $row['amount'], 'type' => null, 'fmt' => null],
                'C' => ['v' => $this->txnDate($batch), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'D' => ['v' => $this->debitAccountNumber($batch), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'E' => ['v' => 'SAVING', 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'F' => ['v' => $row['account_number'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'G' => ['v' => $row['beneficiary_name'], 'type' => DataType::TYPE_STRING, 'fmt' => null],
                'H' => ['v' => $senderAddress, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'I' => ['v' => 'NEFT', 'type' => DataType::TYPE_STRING, 'fmt' => null],
                'J' => ['v' => 'SALARY FOR '.$period, 'type' => DataType::TYPE_STRING, 'fmt' => null],
            ], $split['kotak'], array_keys($split['kotak'])),
        );
    }

    public function kotakToOther(PaymentBatch $batch): Spreadsheet
    {
        $split = $this->splitBatchLines($batch);
        $senderAddress = $this->senderAddress($batch);

        return $this->buildKotakWorkbook(
            batch: $batch,
            lastColumn: 'J',
            headerRowText: $this->otherHeaderText(),
            headerRowHeight: 101.25,
            headerFontSize: 11,
            headers: [
                'SR NO',
                'AMOUNT',
                'TXN DATE',
                'SENDING CUSTOMER AC NO',
                'BENEFICIARY BRANCH IFSC',
                'BENEFICIARY AC TYPE',
                'BENEFICIARY AC NO',
                'BENEFICIARY NAME',
                'SENDER ADDRESS',
                'PAYMENT DETAIL 1',
            ],
            widths: [
                'A' => 6,
                'B' => 11,
                'C' => 12,
                'D' => 24.5,
                'E' => 24,
                'F' => 20,
                'G' => 22,
                'H' => 44.5,
                'I' => 16.5,
                'J' => 17,
            ],
            rows: array_map(fn (array $row, int $i): array => [
                'A' => ['v' => (string) ($i + 1), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'B' => ['v' => $row['amount'], 'type' => null, 'fmt' => null],
                'C' => ['v' => $this->txnDate($batch), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'D' => ['v' => $this->debitAccountNumber($batch), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'E' => ['v' => $row['ifsc'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'F' => ['v' => 'SAVING', 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'G' => ['v' => $row['account_number'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'H' => ['v' => $row['beneficiary_name'], 'type' => DataType::TYPE_STRING, 'fmt' => null],
                'I' => ['v' => $senderAddress, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                'J' => ['v' => 'NEFT', 'type' => DataType::TYPE_STRING, 'fmt' => null],
            ], $split['other'], array_keys($split['other'])),
        );
    }

    /**
     * @param  array<int, string|null>  $headers
     * @param  array<string, float|int>  $widths
     * @param  array<int, array<string, array{v: mixed, type: string|null, fmt: string|null}|null>>  $rows
     */
    private function buildKotakWorkbook(
        PaymentBatch $batch,
        string $lastColumn,
        string $headerRowText,
        float $headerRowHeight,
        int $headerFontSize,
        array $headers,
        array $widths,
        array $rows,
    ): Spreadsheet {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Sheet1');

        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->setCellValue('A1', $headerRowText);
        $sheet->getStyle('A1:'.$lastColumn.'1')->applyFromArray([
            'font' => ['name' => 'Calibri', 'size' => $headerFontSize, 'bold' => false],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight($headerRowHeight);

        foreach ($headers as $index => $label) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            if ($label !== null) {
                $sheet->setCellValue($column.'2', $label);
            }
        }
        $sheet->getStyle('A2:'.$lastColumn.'2')->applyFromArray([
            'font' => ['name' => 'Arial Narrow', 'size' => 11, 'bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFFFF00']],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF000000']]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(16.5);

        $rowIndex = 3;
        foreach ($rows as $rowCells) {
            foreach ($rowCells as $column => $cell) {
                if ($cell === null) {
                    continue;
                }
                if ($cell['type'] !== null) {
                    $sheet->setCellValueExplicit($column.$rowIndex, (string) $cell['v'], $cell['type']);
                } else {
                    $sheet->setCellValue($column.$rowIndex, $cell['v']);
                }
                if ($cell['fmt'] !== null) {
                    $sheet->getStyle($column.$rowIndex)->getNumberFormat()->setFormatCode($cell['fmt']);
                }
            }
            $rowIndex++;
        }

        $lastDataRow = $rowIndex - 1;
        if ($lastDataRow >= 3) {
            $sheet->getStyle('A3:'.$lastColumn.$lastDataRow)->applyFromArray([
                'font' => ['name' => 'Calibri', 'size' => 11],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF000000']]],
            ]);
            $sheet->getStyle('B3:B'.$lastDataRow)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_GENERAL);
        }

        $totalRow = $lastDataRow >= 3 ? $lastDataRow + 2 : 4;
        $sheet->setCellValue('B'.$totalRow, $lastDataRow >= 3 ? '=SUM(B3:B'.$lastDataRow.')' : 0);
        $sheet->getStyle('B'.$totalRow)->applyFromArray([
            'font' => ['name' => 'Calibri', 'size' => 11, 'bold' => true],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FF000000']],
            ],
        ]);

        foreach ($widths as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $this->configurePageSetup($sheet);

        return $book;
    }

    private function configurePageSetup(Worksheet $sheet): void
    {
        $setup = $sheet->getPageSetup();
        $setup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $setup->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $setup->setFitToPage(true);
        $setup->setFitToWidth(1);
        $setup->setFitToHeight(0);
    }

    private function debitAccountNumber(PaymentBatch $batch): string
    {
        $batch->account?->makeVisible(['account_number']);

        return trim((string) ($batch->account?->account_number ?? ''));
    }

    private function txnDate(PaymentBatch $batch): string
    {
        return ($batch->scheduled_on ?: now())->format('d.m.y');
    }

    private function senderAddress(PaymentBatch $batch): string
    {
        $branch = trim((string) ($batch->account?->branch_name ?? ''));

        return strtoupper($branch !== '' ? $branch : 'KADODRA');
    }

    /**
     * @param  Collection<int, SalarySheet>  $sheets
     */
    private function headerPeriodLabel(PaymentBatch $batch, Collection $sheets, string $period): string
    {
        if ($sheets->isNotEmpty()) {
            /** @var CarbonInterface|null $start */
            $start = $sheets->pluck('starts_on')->filter()->sort()->first();
            /** @var CarbonInterface|null $end */
            $end = $sheets->pluck('ends_on')->filter()->sort()->last();
            if ($start && $end && $start->format('Y-m') === $end->format('Y-m') && ($start->diffInDays($end) + 1) <= 16) {
                return 'HALF MONTH OF '.strtoupper($start->format('F Y'));
            }
        }

        return $period;
    }

    /**
     * @param  Collection<int, SalarySheet>  $sheets
     */
    private function periodLabel(PaymentBatch $batch, Collection $sheets): string
    {
        if ($sheets->isNotEmpty()) {
            /** @var CarbonInterface|null $start */
            $start = $sheets->pluck('starts_on')->filter()->sort()->first();
            /** @var CarbonInterface|null $end */
            $end = $sheets->pluck('ends_on')->filter()->sort()->last();
            if ($start && $end) {
                if ($start->format('Y-m') === $end->format('Y-m')) {
                    return strtoupper($start->format('F Y'));
                }

                return strtoupper($start->format('M Y').' - '.$end->format('M Y'));
            }
        }

        if ($batch->run) {
            return strtoupper(date('F Y', mktime(0, 0, 0, (int) $batch->run->period_month, 1, (int) $batch->run->period_year)));
        }

        return strtoupper(($batch->scheduled_on ?: now())->format('F Y'));
    }

    private function internalHeaderText(PaymentBatch $batch, string $headerPeriod): string
    {
        $date = ($batch->scheduled_on ?: now())->format('d-m-y');

        return implode("\n", [
            self::COMPANY_NAME,
            self::FACTORY_ADDRESS_LINE,
            self::FACTORY_LOCALITY_PHONE.'                               DATE:'.$date,
            '',
            'TO,',
            'BRANCH MANAGER',
            self::BANK_BRANCH_LINE,
            self::BANK_CITY_LINE,
            '',
            'RESPECTED SIR,',
            'WE REQUEST YOU TO KINDLY CREDIT SALARY OF OUR STAFF TO THEIR ACCOUNT VIDE AGAINST OUR CHEQUE NO:',
            'THE DETAILS OF STAFF AND THE ACCOUNT MENTION BELOW FOR SALARY '.$headerPeriod,
        ]);
    }

    private function otherHeaderText(): string
    {
        return implode("\n", [
            self::COMPANY_NAME,
            self::FACTORY_ADDRESS_LINE,
            self::FACTORY_LOCALITY_PHONE,
        ]);
    }

    /**
     * Advance payout workbook. Salary batch files stay on kotakToKotak / kotakToOther.
     *
     * @param  list<array{amount: int, ifsc: string, account_number: string, beneficiary_name: string}>  $rows
     */
    public function advanceWorkbook(CompanyBankAccount $account, string $format, array $rows, string $period, ?\DateTimeInterface $on = null): Spreadsheet
    {
        $account->makeVisible(['account_number']);
        $on = $on ? \Carbon\Carbon::parse($on) : now();
        $debit = trim((string) $account->account_number);
        $sender = strtoupper(trim((string) ($account->branch_name ?: 'KADODRA')));
        $txn = $on->format('d.m.y');
        $kotak = $format === self::FORMAT_KOTAK;

        return $this->buildKotakWorkbook(
            batch: new PaymentBatch,
            lastColumn: 'J',
            headerRowText: $kotak ? $this->advanceInternalHeader($on, $period) : $this->otherHeaderText(),
            headerRowHeight: $kotak ? 285.75 : 101.25,
            headerFontSize: $kotak ? 16 : 11,
            headers: $kotak
                ? ['SR NO', 'AMOUNT', 'TXN DATE', 'SENDING CUSTOMER AC NO', 'BENEFICIARY AC TYPE', 'BENEFICIARY AC NO', 'BENEFICIARY NAME', 'SENDER ADDRESS', 'PAYMENT DETAIL 1', 'PAYMENT DETAIL 2']
                : ['SR NO', 'AMOUNT', 'TXN DATE', 'SENDING CUSTOMER AC NO', 'BENEFICIARY BRANCH IFSC', 'BENEFICIARY AC TYPE', 'BENEFICIARY AC NO', 'BENEFICIARY NAME', 'SENDER ADDRESS', 'PAYMENT DETAIL 1'],
            widths: $kotak
                ? ['A' => 6, 'B' => 11, 'C' => 12, 'D' => 24.5, 'E' => 20, 'F' => 22, 'G' => 46, 'H' => 16.5, 'I' => 18.5, 'J' => 27.5]
                : ['A' => 6, 'B' => 11, 'C' => 12, 'D' => 24.5, 'E' => 24, 'F' => 20, 'G' => 22, 'H' => 44.5, 'I' => 16.5, 'J' => 17],
            rows: array_map(function (array $row, int $i) use ($kotak, $txn, $debit, $sender, $period): array {
                if ($kotak) {
                    return [
                        'A' => ['v' => (string) ($i + 1), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'B' => ['v' => $row['amount'], 'type' => null, 'fmt' => null],
                        'C' => ['v' => $txn, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'D' => ['v' => $debit, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'E' => ['v' => 'SAVING', 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'F' => ['v' => $row['account_number'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'G' => ['v' => $row['beneficiary_name'], 'type' => DataType::TYPE_STRING, 'fmt' => null],
                        'H' => ['v' => $sender, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                        'I' => ['v' => 'NEFT', 'type' => DataType::TYPE_STRING, 'fmt' => null],
                        'J' => ['v' => 'ADVANCE '.$period, 'type' => DataType::TYPE_STRING, 'fmt' => null],
                    ];
                }

                return [
                    'A' => ['v' => (string) ($i + 1), 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'B' => ['v' => $row['amount'], 'type' => null, 'fmt' => null],
                    'C' => ['v' => $txn, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'D' => ['v' => $debit, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'E' => ['v' => $row['ifsc'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'F' => ['v' => 'SAVING', 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'G' => ['v' => $row['account_number'], 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'H' => ['v' => $row['beneficiary_name'], 'type' => DataType::TYPE_STRING, 'fmt' => null],
                    'I' => ['v' => $sender, 'type' => DataType::TYPE_STRING, 'fmt' => '@'],
                    'J' => ['v' => 'NEFT', 'type' => DataType::TYPE_STRING, 'fmt' => null],
                ];
            }, $rows, array_keys($rows)),
        );
    }

    public function advanceFilename(string $format, ?\DateTimeInterface $on = null): string
    {
        $stamp = ($on ? \Carbon\Carbon::parse($on) : now())->format('d-m-y');

        return match ($format) {
            self::FORMAT_OTHER => $stamp.'_ADVANCE_KOTAK_TO_OTHER.xlsx',
            self::FORMAT_PAYOUT => $stamp.'_ADVANCE_PAYOUT.xlsx',
            default => $stamp.'_ADVANCE_KOTAK_TO_KOTAK.xlsx',
        };
    }

    /**
     * Clean consolidated Advance Payout Excel covering both Kotak and Other bank transfers.
     *
     * @param  list<array{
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
     * }>  $rows
     */
    public function advancePayoutWorkbook(array $rows, string $period, ?\DateTimeInterface $on = null): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $tab = $book->getActiveSheet();
        $tab->setTitle('Advance Payout');

        $stamp = ($on ? \Carbon\Carbon::parse($on) : now())->format('d M Y, h:i A');
        $tab->mergeCells('A1:I1');
        $tab->setCellValue('A1', self::COMPANY_NAME.' — ADVANCE PAYOUT SHEET ('.$period.') · Generated: '.$stamp);
        $tab->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '17171F']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $tab->getRowDimension(1)->setRowHeight(24);

        $headers = [
            'Employee Code',
            'Employee Name',
            'Department',
            'IFSC Code',
            'Account Holder Name',
            'Account Number',
            'Bank Route',
            'Approved By & Date',
            'Advance Amount',
        ];
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 2], $header);
        }
        $tab->getStyle('A2:I2')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $tab->getRowDimension(2)->setRowHeight(22);

        $rowNum = 3;
        foreach ($rows as $row) {
            $tab->setCellValueExplicit('A'.$rowNum, (string) ($row['code'] ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('B'.$rowNum, (string) ($row['name'] ?? ''));
            $tab->setCellValue('C'.$rowNum, (string) ($row['department'] ?? ''));
            $tab->setCellValueExplicit('D'.$rowNum, (string) ($row['ifsc'] ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('E'.$rowNum, (string) ($row['beneficiary_name'] ?? ''));
            $tab->setCellValueExplicit('F'.$rowNum, (string) ($row['account_number'] ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('G'.$rowNum, (string) ($row['bucket_label'] ?? ''));
            $approvedLabel = trim((string) (($row['approved_by'] ?? '').($row['approved_at'] ? ' ('.$row['approved_at'].')' : '')));
            $tab->setCellValue('H'.$rowNum, $approvedLabel !== '' ? $approvedLabel : '—');
            $tab->setCellValue('I'.$rowNum, (int) ($row['amount'] ?? 0));
            $rowNum++;
        }

        if ($rowNum > 3) {
            $last = $rowNum - 1;
            $tab->setCellValue('H'.$rowNum, 'TOTAL');
            $tab->setCellValue('I'.$rowNum, '=SUM(I3:I'.$last.')');
            $tab->getStyle('A2:I'.$rowNum)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
            $tab->getStyle('A'.$rowNum.':I'.$rowNum)->getFont()->setBold(true);
            $tab->getStyle('I3:I'.$rowNum)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $tab->getStyle('I3:I'.$rowNum)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        foreach (range('A', 'I') as $col) {
            $tab->getColumnDimension($col)->setAutoSize(true);
        }

        return $book;
    }

    private function advanceInternalHeader(\Carbon\CarbonInterface $on, string $period): string
    {
        return implode("\n", [
            self::COMPANY_NAME,
            self::FACTORY_ADDRESS_LINE,
            self::FACTORY_LOCALITY_PHONE.'                               DATE:'.$on->format('d-m-y'),
            '',
            'TO,',
            'BRANCH MANAGER',
            self::BANK_BRANCH_LINE,
            self::BANK_CITY_LINE,
            '',
            'RESPECTED SIR,',
            'WE REQUEST YOU TO KINDLY CREDIT ADVANCE OF OUR STAFF TO THEIR ACCOUNT VIDE AGAINST OUR CHEQUE NO:',
            'THE DETAILS OF STAFF AND THE ACCOUNT MENTION BELOW FOR ADVANCE '.$period,
        ]);
    }
}
