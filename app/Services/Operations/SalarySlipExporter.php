<?php

namespace App\Services\Operations;

use App\Models\Company;
use Dompdf\Dompdf;
use Illuminate\Http\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class SalarySlipExporter
{
    public function letterheadPath(): string
    {
        return public_path('assets/images/autotech-letterhead.png');
    }

    public function letterheadDataUri(): ?string
    {
        $path = $this->letterheadPath();
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        return $raw !== false && $raw !== ''
            ? 'data:image/png;base64,'.base64_encode($raw)
            : null;
    }

    /**
     * @param  array{mode: string, months: list<string>, letterhead: bool, slips: list<array<string, mixed>>}  $payload
     */
    public function pdf(array $payload, ?Company $company = null): StreamedResponse|Response
    {
        $slips = $payload['slips'];
        $letterhead = (bool) ($payload['letterhead'] ?? true);
        $dataUri = $letterhead ? $this->letterheadDataUri() : null;

        $html = view('operations.salary-slips.print', [
            'title' => $this->baseFilename($payload),
            'slips' => $slips,
            'letterhead' => $letterhead && $dataUri !== null,
            'letterheadDataUri' => $dataUri,
            'company' => $company,
        ])->render();

        $filename = $this->baseFilename($payload).'.pdf';

        if (! class_exists(Dompdf::class)) {
            return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        set_time_limit(180);

        $dompdf = new Dompdf([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'dpi' => 96,
        ]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        return response()->streamDownload(function () use ($dompdf): void {
            echo $dompdf->output();
        }, $filename, ['Content-Type' => 'application/pdf']);
    }

    /**
     * @param  array{mode: string, months: list<string>, letterhead: bool, slips: list<array<string, mixed>>}  $payload
     */
    public function excel(array $payload, ?Company $company = null): StreamedResponse
    {
        $slips = $payload['slips'];
        $letterhead = (bool) ($payload['letterhead'] ?? true);
        $mode = $payload['mode'] === 'multi' ? 'multi' : 'single';

        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Times New Roman')->setSize(10);

        $sheetCount = 0;
        if (count($slips) > 1) {
            $summary = $book->getActiveSheet();
            $summary->setTitle('Summary');
            $this->writeSummarySheet($summary, $slips, $mode, $letterhead, $company);
            $sheetCount++;
        }

        $usedTitles = ['Summary' => true];
        foreach ($slips as $slip) {
            $tab = $sheetCount === 0 ? $book->getActiveSheet() : $book->createSheet();
            $tab->setTitle($this->uniqueTabTitle($slip['employee']['code'] ?? 'SLIP', $usedTitles));
            if ($mode === 'multi') {
                $this->writeMultiExcel($tab, $slip, $letterhead, $company);
            } else {
                $this->writeSingleExcel($tab, $slip, $letterhead, $company);
            }
            $sheetCount++;
        }

        $book->setActiveSheetIndex(0);
        $filename = $this->baseFilename($payload).'.xlsx';

        return response()->streamDownload(function () use ($book): void {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  array{mode: string, months: list<string>, letterhead: bool, slips: list<array<string, mixed>>}  $payload
     */
    public function docx(array $payload, ?Company $company = null): StreamedResponse
    {
        $slips = $payload['slips'];
        $letterhead = (bool) ($payload['letterhead'] ?? true);
        $mode = $payload['mode'] === 'multi' ? 'multi' : 'single';

        $documentXml = $this->buildDocxXml($slips, $mode, $letterhead, $company);
        $tmp = tempnam(sys_get_temp_dir(), 'hrms_slip_');
        if ($tmp === false) {
            throw new RuntimeException('Could not allocate temporary file for Word export.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Could not create Word document archive.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'</Relationships>');

        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        $filename = $this->baseFilename($payload).'.docx';

        return response()->streamDownload(function () use ($tmp): void {
            readfile($tmp);
            @unlink($tmp);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function baseFilename(array $payload): string
    {
        $slips = $payload['slips'] ?? [];
        $mode = ($payload['mode'] ?? 'single') === 'multi' ? 'salary-certificate' : 'salary-slip';
        $months = $payload['months'] ?? [];
        $period = count($months) > 1
            ? ($months[0].'-to-'.$months[count($months) - 1])
            : ($months[0] ?? now()->format('Y-m'));

        if (count($slips) === 1) {
            $code = preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($slips[0]['employee']['code'] ?? 'employee')) ?: 'employee';

            return $mode.'-'.$code.'-'.$period;
        }

        return $mode.'-'.count($slips).'-employees-'.$period;
    }

    /**
     * @param  list<array<string, mixed>>  $slips
     */
    private function writeSummarySheet(Worksheet $tab, array $slips, string $mode, bool $letterhead, ?Company $company): void
    {
        $row = 1;
        if (! $letterhead && $company) {
            $tab->setCellValue('A1', strtoupper((string) ($company->legal_name ?: $company->name)));
            $tab->mergeCells('A1:F1');
            $tab->getStyle('A1')->getFont()->setBold(true)->setSize(13);
            $row = 3;
        }

        $headers = $mode === 'multi'
            ? ['Employee Code', 'Employee Name', 'Designation', 'Department', 'Months', 'Total Paid']
            : ['Employee Code', 'Employee Name', 'Designation', 'Department', 'Pay Period', 'Net Payable'];

        foreach ($headers as $idx => $head) {
            $tab->setCellValue([$idx + 1, $row], $head);
        }
        $tab->getStyle('A'.$row.':F'.$row)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $headerRow = $row;
        $row++;

        foreach ($slips as $slip) {
            $tab->setCellValueExplicit('A'.$row, (string) $slip['employee']['code'], DataType::TYPE_STRING);
            $tab->setCellValue('B'.$row, (string) $slip['employee']['name']);
            $tab->setCellValue('C'.$row, (string) $slip['employee']['designation']);
            $tab->setCellValue('D'.$row, (string) $slip['employee']['department']);
            $tab->setCellValue('E'.$row, $mode === 'multi' ? count($slip['rows']).' months' : (string) $slip['period']['label']);
            $tab->setCellValue('F'.$row, (int) ($mode === 'multi' ? $slip['total_amount'] : $slip['net_payable']));
            $row++;
        }

        if ($row > $headerRow + 1) {
            $last = $row - 1;
            $tab->getStyle('A'.$headerRow.':F'.$last)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '111111']]],
            ]);
            $tab->getStyle('F'.($headerRow + 1).':F'.$last)->getNumberFormat()->setFormatCode('#,##0.00');
        }

        foreach (range('A', 'F') as $col) {
            $tab->getColumnDimension($col)->setAutoSize(true);
        }
    }

    /**
     * Exact Single Month Payslip layout matching Attachment 2 (.xls), skipping duplicate company rows when on letterhead.
     *
     * @param  array<string, mixed>  $slip
     */
    private function writeSingleExcel(Worksheet $tab, array $slip, bool $letterhead, ?Company $company): void
    {
        $tab->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_LETTER)->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $emp = $slip['employee'];
        $per = $slip['period'];
        $earn = $slip['earnings'];
        $ded = $slip['deductions'];
        $reimb = $slip['reimbursements'];
        $pay = $slip['payment'];

        $r = 1;
        if (! $letterhead && $company) {
            $tab->setCellValue("A{$r}", strtoupper((string) ($company->legal_name ?: $company->name)));
            $tab->mergeCells("A{$r}:F{$r}");
            $tab->getStyle("A{$r}")->getFont()->setBold(true)->setSize(18);
            $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $tab->getRowDimension($r)->setRowHeight(22);
            $r++;

            $addr = collect([$company->address, $company->city, $company->state, $company->postal_code])->filter()->implode(', ');
            $phone = $company->phone ? 'Mo: '.$company->phone : '';
            $tab->setCellValue("A{$r}", trim($addr.($phone !== '' ? "\n".$phone : '')));
            $tab->mergeCells("A{$r}:F{$r}");
            $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
            $tab->getRowDimension($r)->setRowHeight(44);
            $r++;
        }

        $startRow = $r;
        $tab->setCellValue("A{$r}", 'Payslip for the Month of  '.$per['label']);
        $tab->mergeCells("A{$r}:F{$r}");
        $tab->getStyle("A{$r}")->getFont()->setBold(true)->setSize(11);
        $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $tab->getRowDimension($r)->setRowHeight(24);
        $r++;

        $rSummary = $r;
        $tab->setCellValue("A{$r}", 'Employee Pay Summary');
        $tab->mergeCells("A{$r}:C{$r}");
        $tab->getStyle("A{$r}")->getFont()->setBold(true);
        $tab->setCellValue("D{$r}", 'Employee Net Pay');
        $tab->mergeCells("D{$r}:F".($r + 2));
        $tab->getStyle("D{$r}")->getFont()->setBold(true);
        $tab->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $r++;

        $tab->setCellValue("A{$r}", 'Employee Name           :  '.$emp['name'].' ('.$emp['code'].')');
        $tab->mergeCells("A{$r}:C{$r}");
        $r++;

        $tab->setCellValue("A{$r}", 'Designation                  : '.$emp['designation']);
        $tab->mergeCells("A{$r}:C{$r}");
        $r++;

        $tab->setCellValue("A{$r}", 'Date of Joining             : '.$emp['joining_short']);
        $tab->mergeCells("A{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'Rs. '.number_format((int) $slip['net_payable']).'/-');
        $tab->mergeCells("D{$r}:F{$r}");
        $tab->getStyle("D{$r}")->getFont()->setBold(true)->setSize(12);
        $tab->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        $tab->setCellValue("A{$r}", 'Pay Period                    : '.$per['label']);
        $tab->mergeCells("A{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'Paid Days: '.$per['paid_days'].' | LOP Days: '.$per['lop_days']);
        $tab->mergeCells("D{$r}:F{$r}");
        $tab->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        $tab->setCellValue("A{$r}", 'Pay Date                       : '.$per['pay_date']);
        $tab->mergeCells("A{$r}:C{$r}");
        $box = $emp['department'] !== '—' ? ['Department: '.$emp['department']] : [];
        foreach ($this->bankLines($pay) as $bankLine) {
            $box[] = $bankLine;
        }
        $tab->setCellValue("D{$r}", implode("\n", $box));
        $tab->mergeCells("D{$r}:F".($r + 2));
        $tab->getStyle("D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        if (count($box) > 2) {
            foreach ([$r, $r + 1, $r + 2] as $boxRow) {
                $tab->getRowDimension($boxRow)->setRowHeight(20);
            }
        }
        $r++;

        $tab->setCellValue("A{$r}", 'PF A/C Number           : '.$emp['pf_number']);
        $tab->mergeCells("A{$r}:C{$r}");
        $r++;

        $tab->setCellValue("A{$r}", 'UAN Number               : '.$emp['uan_number']);
        $tab->mergeCells("A{$r}:C{$r}");
        $r++;

        // Earnings / Deductions
        $rHead = $r;
        $tab->setCellValue("A{$r}", 'EARNINGS');
        $tab->setCellValue("B{$r}", 'AMOUNT');
        $tab->mergeCells("B{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'DEDUCTIONS');
        $tab->setCellValue("E{$r}", 'AMOUNT');
        $tab->mergeCells("E{$r}:F{$r}");
        $tab->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $tab->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $tab->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        $currFmt = '"₹"#,##0.00;"-₹"#,##0.00';
        $rowsED = [
            ['Basic Salary', $earn['basic'], 'PF', $ded['pf'], false],
            ['Allowances', $earn['allowances'], 'TDS', $ded['tds'], false],
            ...(($ded['advance'] ?? 0) > 0
                ? [
                    ['Other Benefits', $earn['other_benefits'], 'Advance', $ded['advance'], false],
                    ['', null, 'Other Deduction', $ded['other'], false],
                ]
                : [['Other Benefits', $earn['other_benefits'], 'Other Deduction', $ded['other'], false]]),
            ['Gross Earnings', $earn['gross'], 'Total Deductions', $ded['total'], true],
        ];
        foreach ($rowsED as [$lLabel, $lVal, $rLabel, $rVal, $bold]) {
            $tab->setCellValue("A{$r}", $lLabel);
            if ($lVal !== null) {
                $tab->setCellValue("B{$r}", (float) $lVal);
            }
            $tab->mergeCells("B{$r}:C{$r}");
            $tab->setCellValue("D{$r}", $rLabel);
            $tab->setCellValue("E{$r}", (float) $rVal);
            $tab->mergeCells("E{$r}:F{$r}");
            $tab->getStyle("B{$r}:C{$r}")->getNumberFormat()->setFormatCode($currFmt);
            $tab->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode($currFmt);
            $tab->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $tab->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            if ($bold) {
                $tab->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            }
            $r++;
        }

        // Reimbursements & Bank/Cash split
        $tab->setCellValue("A{$r}", 'REIMBURSEMENTS');
        $tab->mergeCells("A{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'PAYMENT DETAILS');
        $tab->mergeCells("D{$r}:F{$r}");
        $tab->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $r++;

        $tab->setCellValue("A{$r}", 'Reimbursement 1');
        $tab->setCellValue("B{$r}", (float) $reimb['r1']);
        $tab->mergeCells("B{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'Bank');
        $tab->setCellValue("E{$r}", (int) $pay['bank']);
        $tab->mergeCells("E{$r}:F{$r}");
        $tab->getStyle("B{$r}:C{$r}")->getNumberFormat()->setFormatCode($currFmt);
        $tab->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $tab->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $r++;

        $tab->setCellValue("A{$r}", 'Reimbursement 2');
        $tab->setCellValue("B{$r}", (float) $reimb['r2']);
        $tab->mergeCells("B{$r}:C{$r}");
        $tab->setCellValue("D{$r}", 'Cash');
        $tab->setCellValue("E{$r}", (int) $pay['cash']);
        $tab->mergeCells("E{$r}:F{$r}");
        $tab->getStyle("B{$r}:C{$r}")->getNumberFormat()->setFormatCode($currFmt);
        $tab->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $tab->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $r++;

        $tab->setCellValue("A{$r}", 'Total Reimbursements');
        $tab->setCellValue("B{$r}", (float) $reimb['total']);
        $tab->mergeCells("B{$r}:C{$r}");
        $tab->setCellValue("D{$r}", $this->paymentNote($ded, $pay));
        $tab->mergeCells("D{$r}:F{$r}");
        $tab->getStyle("A{$r}:C{$r}")->getFont()->setBold(true);
        $tab->getStyle("B{$r}:C{$r}")->getNumberFormat()->setFormatCode($currFmt);
        $tab->getStyle("B{$r}:C{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        // NETPAY summary footer
        $tab->setCellValue("A{$r}", 'NETPAY');
        $tab->mergeCells("A{$r}:D{$r}");
        $tab->setCellValue("E{$r}", 'AMOUNT RS. '.number_format((int) $slip['net_payable']).'/-');
        $tab->mergeCells("E{$r}:F{$r}");
        $tab->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
        $r++;

        foreach ([
            ['Gross Earnings', $earn['gross'], false],
            ['Total Deductions', $ded['total'], false],
            ['Total Reimbursements', $reimb['total'], false],
            ['Total Net Payable', $slip['net_payable'], true],
        ] as [$label, $amt, $isTotal]) {
            $tab->setCellValue("A{$r}", $label);
            $tab->mergeCells("A{$r}:D{$r}");
            $tab->setCellValue("E{$r}", (float) $amt);
            $tab->mergeCells("E{$r}:F{$r}");
            $tab->getStyle("E{$r}:F{$r}")->getNumberFormat()->setFormatCode($currFmt);
            $tab->getStyle("E{$r}:F{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            if ($isTotal) {
                $tab->getStyle("A{$r}:D{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                $tab->getStyle("A{$r}:F{$r}")->getFont()->setBold(true);
            }
            $r++;
        }

        $tab->setCellValue("A{$r}", 'Total Net Payable - '.$slip['net_words']);
        $tab->mergeCells("A{$r}:F{$r}");
        $tab->getStyle("A{$r}")->getFont()->setBold(true);
        $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);
        $tab->getRowDimension($r)->setRowHeight(20);
        $r++;

        $tab->setCellValue("A{$r}", '**Total Net Payable = Gross Earnings - Total Deductions + Total Reimbursements');
        $tab->mergeCells("A{$r}:F{$r}");
        $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $endRow = $r;

        $tab->getStyle("A{$startRow}:F{$endRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '111111']]],
        ]);
        if ($rHead > 0 && $rSummary > 0) {
            $tab->getStyle("A{$rSummary}:F{$rSummary}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F3F4F6');
        }

        $tab->getColumnDimension('A')->setWidth(24);
        $tab->getColumnDimension('B')->setWidth(15);
        $tab->getColumnDimension('C')->setWidth(6);
        $tab->getColumnDimension('D')->setWidth(20);
        $tab->getColumnDimension('E')->setWidth(14);
        $tab->getColumnDimension('F')->setWidth(9);
    }

    /**
     * @param  array<string, mixed>  $pay
     * @return list<string>
     */
    private function bankLines(array $pay): array
    {
        if (empty($pay['show_bank'])) {
            return [];
        }
        if (empty($pay['has_bank'])) {
            return ['Bank: Not available'];
        }

        return array_values(array_filter([
            'Bank: '.($pay['bank_name'] ?: '—'),
            'A/C No: '.$pay['account_number'],
            filled($pay['ifsc']) ? 'IFSC: '.$pay['ifsc'] : null,
        ]));
    }

    /**
     * @param  array<string, mixed>  $ded
     * @param  array<string, mixed>  $pay
     */
    private function paymentNote(array $ded, array $pay): string
    {
        return ! empty($ded['advance_left'])
            ? 'Advance Balance Left: Rs. '.number_format((float) $ded['advance_left'], 2)
            : 'Payment Mode: '.$pay['mode'];
    }

    /**
     * @param  array<string, mixed>  $slip
     */
    private function writeMultiExcel(Worksheet $tab, array $slip, bool $letterhead, ?Company $company): void
    {
        $tab->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_LETTER)->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $r = 1;
        if (! $letterhead && $company) {
            $tab->setCellValue("A{$r}", strtoupper((string) ($company->legal_name ?: $company->name)));
            $tab->mergeCells("A{$r}:E{$r}");
            $tab->getStyle("A{$r}")->getFont()->setBold(true)->setSize(16);
            $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $r += 2;
        }

        $tab->setCellValue("E{$r}", 'Date: '.$slip['issue_date']);
        $tab->getStyle("E{$r}")->getFont()->setBold(true);
        $tab->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $r++;

        $tab->setCellValue("A{$r}", $slip['heading']);
        $tab->mergeCells("A{$r}:E{$r}");
        $tab->getStyle("A{$r}")->getFont()->setBold(true)->setSize(14)->setUnderline(true);
        $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r += 2;

        $tab->setCellValue("A{$r}", $slip['body_text']);
        $tab->mergeCells("A{$r}:E{$r}");
        $tab->getStyle("A{$r}")->getAlignment()->setWrapText(true);
        $tab->getRowDimension($r)->setRowHeight(36);
        $r += 2;

        $tab->setCellValue("A{$r}", $slip['section_heading']);
        $tab->mergeCells("A{$r}:E{$r}");
        $tab->getStyle("A{$r}")->getFont()->setBold(true)->setSize(12)->setUnderline(true);
        $tab->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        $tblHead = $r;
        foreach (['Sr. No.', 'Month', 'Cheque/Cash', 'Pay Date', 'Amount'] as $idx => $head) {
            $tab->setCellValue([$idx + 1, $r], $head);
        }
        $tab->getStyle("A{$r}:E{$r}")->getFont()->setBold(true);
        $tab->getStyle("A{$r}:E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $r++;

        foreach ($slip['rows'] as $item) {
            $tab->setCellValue("A{$r}", (int) $item['sr']);
            $tab->setCellValue("B{$r}", (string) $item['month']);
            $tab->setCellValue("C{$r}", (string) $item['mode']);
            $tab->setCellValue("D{$r}", (string) $item['pay_date']);
            $tab->setCellValue("E{$r}", ((int) $item['amount']).'/-');
            $tab->getStyle("A{$r}:E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $r++;
        }

        $tblEnd = $r - 1;
        $tab->getStyle("A{$tblHead}:E{$tblEnd}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '111111']]],
        ]);
        $r += 2;
        $tab->setCellValue("E{$r}", $slip['sign_off']);
        $tab->getStyle("E{$r}")->getFont()->setBold(true);
        $tab->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        $tab->getColumnDimension('A')->setWidth(10);
        $tab->getColumnDimension('B')->setWidth(22);
        $tab->getColumnDimension('C')->setWidth(18);
        $tab->getColumnDimension('D')->setWidth(18);
        $tab->getColumnDimension('E')->setWidth(16);
    }

    /**
     * @param  list<array<string, mixed>>  $slips
     */
    private function buildDocxXml(array $slips, string $mode, bool $letterhead, ?Company $company): string
    {
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $parts = [];

        foreach ($slips as $index => $slip) {
            if ($index > 0) {
                $parts[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
            }

            if (! $letterhead && $company) {
                $parts[] = $this->docxParagraph(strtoupper((string) ($company->legal_name ?: $company->name)), true, 32, 'center', false, 60);
                $addr = collect([$company->address, $company->city, $company->state, $company->postal_code])->filter()->implode(', ');
                if ($addr !== '') {
                    $parts[] = $this->docxParagraph($addr, false, 18, 'center', false, 140);
                }
            }

            if ($mode === 'multi') {
                $parts[] = $this->docxMultiCertificate($slip);
            } else {
                $parts[] = $this->docxSinglePayslip($slip);
            }
        }

        // Top 2520 twips (~1.75in = 44.5mm) and bottom 2160 twips (~1.5in = 38mm) clear physical AutoTech letterhead graphics.
        $topMargin = $letterhead ? 2520 : 1080;
        $bottomMargin = $letterhead ? 2160 : 1080;

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="'.$w.'">'
            .'<w:body>'
            .implode('', $parts)
            .'<w:sectPr>'
            .'<w:pgSz w:w="12240" w:h="15840"/>'
            .'<w:pgMar w:top="'.$topMargin.'" w:right="1080" w:bottom="'.$bottomMargin.'" w:left="1080" w:header="720" w:footer="720" w:gutter="0"/>'
            .'</w:sectPr>'
            .'</w:body>'
            .'</w:document>';
    }

    /**
     * @param  array<string, mixed>  $slip
     */
    private function docxMultiCertificate(array $slip): string
    {
        $xml = '';
        $xml .= $this->docxParagraph('Date: '.$slip['issue_date'], true, 24, 'right', false, 180);
        $xml .= $this->docxParagraph($slip['heading'], true, 30, 'center', true, 200);

        $emp = $slip['employee'];
        $xml .= $this->docxMixedParagraph([
            ['This is to Certify that ', false],
            [$emp['salutation_name'], true],
            [' is working in our firm as a post of ', false],
            [$emp['designation'], true],
            [' during ', false],
            [$slip['duration_text'], true],
            [', the firm has Paid Salary by Details as given as below.', false],
        ], 24, 'left', 220);

        $xml .= $this->docxParagraph($slip['section_heading'], true, 26, 'center', true, 160);

        // Table: Sr. No., Month, Cheque/Cash, Pay Date, Amount (total width ~ 10080 twips)
        $widths = [1100, 2700, 2280, 2000, 2000];
        $rowsXml = $this->docxTableRow(['Sr. No.', 'Month', 'Cheque/Cash', 'Pay Date', 'Amount'], $widths, true, 'center');
        foreach ($slip['rows'] as $row) {
            $rowsXml .= $this->docxTableRow([
                (string) $row['sr'],
                (string) $row['month'],
                (string) $row['mode'],
                (string) $row['pay_date'],
                ((int) $row['amount']).'/-',
            ], $widths, false, 'center');
        }
        $xml .= '<w:tbl><w:tblPr><w:tblW w:w="10080" w:type="dxa"/><w:tblBorders>'
            .'<w:top w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'<w:left w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'<w:bottom w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'<w:right w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'<w:insideH w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'<w:insideV w:val="single" w:sz="6" w:space="0" w:color="111111"/>'
            .'</w:tblBorders></w:tblPr>'.$rowsXml.'</w:tbl>';

        $xml .= $this->docxParagraph('', false, 24, 'right', false, 240);
        $xml .= $this->docxParagraph($slip['sign_off'], true, 26, 'right', false, 0);

        return $xml;
    }

    /**
     * @param  array<string, mixed>  $slip
     */
    private function docxSinglePayslip(array $slip): string
    {
        $emp = $slip['employee'];
        $per = $slip['period'];
        $earn = $slip['earnings'];
        $ded = $slip['deductions'];
        $reimb = $slip['reimbursements'];
        $pay = $slip['payment'];
        $rs = fn (int|float $v): string => 'Rs. '.number_format((float) $v, 2);

        $xml = $this->docxParagraph('Payslip for the Month of '.$per['label'], true, 26, 'center', false, 140);

        $w2 = [5040, 5040];
        $rows = '';
        $rows .= $this->docxTableRow([
            'Employee Pay Summary',
            'Employee Net Pay: Rs. '.number_format((int) $slip['net_payable']).'/-',
        ], $w2, true, 'left');
        $rows .= $this->docxTableRow([
            'Employee Name: '.$emp['name'].' ('.$emp['code'].')',
            'Paid Days: '.$per['paid_days'].' | LOP Days: '.$per['lop_days'],
        ], $w2, false, 'left');
        $rows .= $this->docxTableRow([
            'Designation: '.$emp['designation'],
            'Department: '.$emp['department'],
        ], $w2, false, 'left');
        $rows .= $this->docxTableRow([
            'Date of Joining: '.$emp['joining_short'],
            'Pay Period: '.$per['label'],
        ], $w2, false, 'left');
        $rows .= $this->docxTableRow([
            'Pay Date: '.$per['pay_date'],
            'PF / UAN: '.$emp['pf_number'].' / '.$emp['uan_number'],
        ], $w2, false, 'left');
        $bank = $this->bankLines($pay);
        if ($bank !== []) {
            $rows .= $this->docxTableRow([$bank[0], implode(' | ', array_slice($bank, 1)) ?: '—'], $w2, false, 'left');
        }

        $xml .= '<w:tbl><w:tblPr><w:tblW w:w="10080" w:type="dxa"/><w:tblBorders>'
            .'<w:top w:val="single" w:sz="6" w:color="111111"/><w:bottom w:val="single" w:sz="6" w:color="111111"/>'
            .'<w:left w:val="single" w:sz="6" w:color="111111"/><w:right w:val="single" w:sz="6" w:color="111111"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="111111"/><w:insideV w:val="single" w:sz="4" w:color="111111"/>'
            .'</w:tblBorders></w:tblPr>'.$rows.'</w:tbl>';

        $xml .= $this->docxParagraph('', false, 16, 'left', false, 100);

        $w4 = [3040, 2000, 3040, 2000];
        $edRows = $this->docxTableRow(['EARNINGS', 'AMOUNT', 'DEDUCTIONS', 'AMOUNT'], $w4, true, 'center');
        $edRows .= $this->docxTableRow(['Basic Salary', $rs($earn['basic']), 'PF', $rs($ded['pf'])], $w4, false, 'left');
        $edRows .= $this->docxTableRow(['Allowances', $rs($earn['allowances']), 'TDS', $rs($ded['tds'])], $w4, false, 'left');
        if (($ded['advance'] ?? 0) > 0) {
            $edRows .= $this->docxTableRow(['Other Benefits', $rs($earn['other_benefits']), 'Advance', $rs($ded['advance'])], $w4, false, 'left');
            $edRows .= $this->docxTableRow(['', '', 'Other Deduction', $rs($ded['other'])], $w4, false, 'left');
        } else {
            $edRows .= $this->docxTableRow(['Other Benefits', $rs($earn['other_benefits']), 'Other Deduction', $rs($ded['other'])], $w4, false, 'left');
        }
        $edRows .= $this->docxTableRow(['Gross Earnings', $rs($earn['gross']), 'Total Deductions', $rs($ded['total'])], $w4, true, 'left');
        $edRows .= $this->docxTableRow(['Reimbursement 1', $rs($reimb['r1']), 'Bank Payment', number_format((int) $pay['bank'])], $w4, false, 'left');
        $edRows .= $this->docxTableRow(['Reimbursement 2', $rs($reimb['r2']), 'Cash Payment', number_format((int) $pay['cash'])], $w4, false, 'left');
        $edRows .= $this->docxTableRow(['Total Reimbursements', $rs($reimb['total']), 'Total Net Payable', $rs($slip['net_payable'])], $w4, true, 'left');

        $xml .= '<w:tbl><w:tblPr><w:tblW w:w="10080" w:type="dxa"/><w:tblBorders>'
            .'<w:top w:val="single" w:sz="6" w:color="111111"/><w:bottom w:val="single" w:sz="6" w:color="111111"/>'
            .'<w:left w:val="single" w:sz="6" w:color="111111"/><w:right w:val="single" w:sz="6" w:color="111111"/>'
            .'<w:insideH w:val="single" w:sz="4" w:color="111111"/><w:insideV w:val="single" w:sz="4" w:color="111111"/>'
            .'</w:tblBorders></w:tblPr>'.$edRows.'</w:tbl>';

        $xml .= $this->docxParagraph($this->paymentNote($ded, $pay), false, 20, 'right', false, 60);
        $xml .= $this->docxParagraph('Total Net Payable - '.$slip['net_words'], true, 20, 'center', false, 80);
        $xml .= $this->docxParagraph('**Total Net Payable = Gross Earnings - Total Deductions + Total Reimbursements', false, 18, 'center', false, 80);

        return $xml;
    }

    private function docxParagraph(string $text, bool $bold, int $halfPt, string $align, bool $underline, int $afterTwips): string
    {
        return $this->docxMixedParagraph([[$text, $bold, $underline]], $halfPt, $align, $afterTwips);
    }

    /**
     * @param  list<array{0: string, 1?: bool, 2?: bool}>  $runs
     */
    private function docxMixedParagraph(array $runs, int $halfPt, string $align, int $afterTwips): string
    {
        $jc = in_array($align, ['left', 'center', 'right', 'both'], true) ? $align : 'left';
        $runXml = '';
        foreach ($runs as $run) {
            $text = htmlspecialchars($run[0], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $bold = ! empty($run[1]) ? '<w:b/>' : '';
            $ul = ! empty($run[2]) ? '<w:u w:val="single"/>' : '';
            $runXml .= '<w:r><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/>'
                .$bold.$ul.'<w:sz w:val="'.$halfPt.'"/><w:szCs w:val="'.$halfPt.'"/></w:rPr>'
                .'<w:t xml:space="preserve">'.$text.'</w:t></w:r>';
        }

        return '<w:p><w:pPr><w:jc w:val="'.$jc.'"/><w:spacing w:after="'.$afterTwips.'" w:line="276" w:lineRule="auto"/></w:pPr>'.$runXml.'</w:p>';
    }

    /**
     * @param  list<string>  $cells
     * @param  list<int>  $widths
     */
    private function docxTableRow(array $cells, array $widths, bool $bold, string $align): string
    {
        $jc = in_array($align, ['left', 'center', 'right'], true) ? $align : 'center';
        $xml = '<w:tr>';
        foreach ($cells as $idx => $value) {
            $w = $widths[$idx] ?? 2000;
            $text = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $bTag = $bold ? '<w:b/>' : '';
            $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$w.'" w:type="dxa"/>'
                .'<w:tcMar><w:top w:w="70" w:type="dxa"/><w:bottom w:w="70" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tcMar>'
                .'<w:vAlign w:val="center"/></w:tcPr>'
                .'<w:p><w:pPr><w:jc w:val="'.$jc.'"/><w:spacing w:before="0" w:after="0"/></w:pPr>'
                .'<w:r><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/>'
                .$bTag.'<w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr>'
                .'<w:t xml:space="preserve">'.$text.'</w:t></w:r></w:p></w:tc>';
        }

        return $xml.'</w:tr>';
    }

    /**
     * @param  array<string, bool>  $used
     */
    private function uniqueTabTitle(string $rawCode, array &$used): string
    {
        $clean = preg_replace('/[\\\\\/\?\*\[\]:]+/', '', trim($rawCode)) ?: 'SLIP';
        $base = substr($clean, 0, 28);
        $title = $base;
        $i = 2;
        while (isset($used[$title])) {
            $suffix = '-'.$i;
            $title = substr($base, 0, 31 - strlen($suffix)).$suffix;
            $i++;
        }
        $used[$title] = true;

        return $title;
    }
}
