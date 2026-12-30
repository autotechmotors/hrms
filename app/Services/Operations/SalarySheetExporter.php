<?php

namespace App\Services\Operations;

use App\Models\SalarySheet;
use App\Models\SalarySheetLine;
use App\Support\SalarySheetMoney;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalarySheetExporter
{
    public function excel(SalarySheet $sheet): StreamedResponse
    {
        $sheet->loadMissing(['lines.employee.department', 'lines.employee.employeeType', 'lines.employee.activeBankAccount', 'company', 'department']);
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $summary = $book->getActiveSheet();
        $summary->setTitle('Summary');
        $this->summary($summary, $sheet);

        foreach ($sheet->lines as $line) {
            $tab = $book->createSheet();
            $tab->setTitle($this->tabTitle($line));
            $this->person($tab, $sheet, $line);
        }

        $book->setActiveSheetIndex(0);

        return $this->xlsxDownload($book, $this->filename($sheet, 'xlsx'));
    }

    public function pdf(SalarySheet $sheet): StreamedResponse|Response
    {
        $sheet->loadMissing(['lines.employee.department', 'lines.employee.employeeType', 'lines.employee.activeBankAccount', 'company', 'department']);

        return $this->pdfDownload($sheet, $this->filename($sheet, 'pdf'));
    }

    public function excelPerson(SalarySheet $sheet, SalarySheetLine $line): StreamedResponse
    {
        $sheet->loadMissing(['company', 'department']);
        $line->loadMissing(['employee.department', 'employee.employeeType']);
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $tab = $book->getActiveSheet();
        $tab->setTitle($this->tabTitle($line));
        $this->person($tab, $sheet, $line);

        return $this->xlsxDownload($book, $this->personFilename($sheet, $line, 'xlsx'));
    }

    public function payoutExcel(SalarySheet $sheet): StreamedResponse
    {
        $sheet->loadMissing(['lines.employee.activeBankAccount', 'department']);

        return $this->payoutExcelFromLines($sheet->lines, 'payout-'.$this->filename($sheet, 'xlsx'));
    }

    /**
     * Export a clean 6-column Bank Payout Excel from an arbitrary collection of SalarySheetLine rows.
     *
     * @param  Collection<int, SalarySheetLine>  $lines
     */
    public function payoutExcelFromLines(Collection $lines, string $filename): StreamedResponse
    {
        $lines->each->loadMissing(['employee.activeBankAccount']);
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $tab = $book->getActiveSheet();
        $tab->setTitle('Payout');

        $headers = [
            'Employee Code',
            'Name',
            'IFSC Code',
            'Account Holder Name',
            'Account Number',
            'Net Salary',
        ];
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 1], $header);
        }
        $tab->getStyle('A1:F1')->applyFromArray($this->headStyle());
        $tab->getRowDimension(1)->setRowHeight(22);

        $row = 2;
        foreach ($lines as $line) {
            if ((float) $line->net <= 0) {
                continue;
            }
            $person = $line->employee;
            $bank = $person?->activeBankAccount;

            $tab->setCellValueExplicit('A'.$row, (string) ($person?->employee_code ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('B'.$row, (string) ($person?->full_name ?? ''));
            $tab->setCellValueExplicit('C'.$row, (string) ($bank?->ifsc ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('D'.$row, (string) ($bank?->beneficiary_name ?? ''));
            $tab->setCellValueExplicit('E'.$row, (string) ($bank?->account_number ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('F'.$row, SalarySheetMoney::up($line->net));
            $row++;
        }

        if ($row > 2) {
            $lastRow = $row - 1;
            $tab->getStyle('A1:F'.$lastRow)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
            $tab->getStyle('F2:F'.$lastRow)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
            $tab->getStyle('F2:F'.$lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        foreach (range('A', 'F') as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }

        return $this->xlsxDownload($book, $filename);
    }

    private function xlsxDownload(Spreadsheet $book, string $name): StreamedResponse
    {
        return response()->streamDownload(function () use ($book) {
            $writer = new Xlsx($book);
            $writer->save('php://output');
        }, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function pdfPerson(SalarySheet $sheet, SalarySheetLine $line): StreamedResponse|Response
    {
        $sheet->loadMissing(['company', 'department']);
        $line->loadMissing(['employee.department', 'employee.employeeType']);
        $sheet->setRelation('lines', collect([$line]));

        return $this->pdfDownload($sheet, $this->personFilename($sheet, $line, 'pdf'));
    }

    public function filename(SalarySheet $sheet, string $ext): string
    {
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $sheet->title) ?: 'salary';

        return $slug.'-'.$sheet->starts_on->format('Ymd').'-'.$sheet->ends_on->format('Ymd').'.'.$ext;
    }

    public function personFilename(SalarySheet $sheet, SalarySheetLine $line, string $ext): string
    {
        $code = preg_replace('/[^A-Za-z0-9]+/', '-', (string) $line->employee?->employee_code) ?: 'person';
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $sheet->title) ?: 'salary';

        return $slug.'-'.$code.'-'.$sheet->starts_on->format('Ymd').'-'.$sheet->ends_on->format('Ymd').'.'.$ext;
    }

    private function pdfDownload(SalarySheet $sheet, string $name): StreamedResponse|Response
    {
        $html = view('operations.salary-sheets.print', ['sheet' => $sheet])->render();

        if (! class_exists(Dompdf::class)) {
            return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        $dompdf = new Dompdf([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
            'dpi' => 96,
        ]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A3', 'landscape');
        $dompdf->render();

        return response()->streamDownload(function () use ($dompdf) {
            echo $dompdf->output();
        }, $name, ['Content-Type' => 'application/pdf']);
    }

    private function summary(Worksheet $tab, SalarySheet $sheet): void
    {
        $tab->setCellValue('A1', $sheet->company?->name ?: 'Salary sheet');
        $tab->setCellValue('A2', $sheet->title.' · '.$sheet->starts_on->format('d M Y').' to '.$sheet->ends_on->format('d M Y'));
        // Merged so the long company and period lines do not stretch the Code column.
        $tab->mergeCells('A1:G1');
        $tab->mergeCells('A2:G2');
        $headers = [
            'Code',
            'Name',
            'Bank',
            'IFSC Code',
            'Account No.',
            'Acc. Holder Name',
            'Net Salary',
        ];
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 4], $header);
        }
        $tab->getStyle('A4:G4')->applyFromArray($this->headStyle());

        $row = 5;
        foreach ($sheet->lines as $line) {
            $person = $line->employee;
            $bank = $person?->activeBankAccount;
            $tab->setCellValueExplicit('A'.$row, (string) ($person?->employee_code ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('B'.$row, (string) ($person?->full_name ?? ''));
            $tab->setCellValue('C'.$row, $bank ? \App\Support\BankName::orFromIfsc($bank->bank_name, $bank->ifsc) : '');
            $tab->setCellValueExplicit('D'.$row, (string) ($bank?->ifsc ?? ''), DataType::TYPE_STRING);
            // Text, so Excel keeps leading zeros and does not show 1.23E+15.
            $tab->setCellValueExplicit('E'.$row, (string) ($bank?->account_number ?? ''), DataType::TYPE_STRING);
            $tab->setCellValue('F'.$row, (string) ($bank?->beneficiary_name ?? ''));
            $tab->setCellValue('G'.$row, SalarySheetMoney::up($line->net));
            $row++;
        }

        if ($sheet->lines->isNotEmpty()) {
            $tab->setCellValue('F'.$row, 'Total');
            $tab->setCellValue('G'.$row, '=SUM(G5:G'.($row - 1).')');
            $tab->getStyle('A'.$row.':G'.$row)->getFont()->setBold(true);
            $tab->getStyle('A4:G'.$row)->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
            $tab->getStyle('G5:G'.$row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1);
        }

        foreach (range('A', 'G') as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }
    }

    private function person(Worksheet $tab, SalarySheet $sheet, SalarySheetLine $line): void
    {
        $person = $line->employee;
        $dates = $this->dates($sheet);
        $tab->setCellValue('A1', 'Person ID');
        $tab->setCellValue('B1', $person?->employee_code);
        $tab->setCellValue('C1', 'Employee Name');
        $tab->setCellValue('D1', $person?->full_name);
        $tab->setCellValue('E1', 'Department');
        $tab->setCellValue('F1', $person?->department?->name);
        $tab->setCellValue('G1', 'Joining Date');
        $tab->setCellValue('H1', $person?->joining_date?->format('d M Y'));
        $tab->setCellValue('I1', 'Category');
        $tab->setCellValue('J1', $person?->employeeType?->name);
        $tab->getStyle('A1:J1')->getFont()->setBold(true);

        $isPiece = $this->isPieceLine($line);
        $days = is_array($line->days) ? $line->days : [];
        $labels = [
            3 => 'Date',
            4 => 'Check-In',
            5 => 'Check-Out',
            6 => 'Late',
            7 => 'OT',
            8 => 'Early Leave',
            9 => 'Break',
            10 => 'Attended',
            11 => 'Status',
            12 => 'Company holiday',
            13 => 'Leave',
            14 => 'Gate pass',
        ];
        foreach ($labels as $row => $label) {
            $tab->setCellValue('A'.$row, $label);
        }

        foreach ($dates as $index => $date) {
            $column = $index + 2;
            $cell = $days[$date] ?? [];
            $day = Carbon::parse($date);
            $head = $day->format('d')."\n".$day->format('D');
            $frac = SalarySheetMoney::dayNight($cell);
            if ($frac !== null) {
                $head .= "\n".$frac[0]."\n".$frac[1];
            }
            $otMinutes = (int) ($cell['ot_minutes'] ?? 0);
            $attended = (int) ($cell['attended'] ?? 0);
            $tab->setCellValue([$column, 3], $head);
            $tab->setCellValue([$column, 4], SalarySheetMoney::clock($cell['in'] ?? null).(! empty($cell['in_manual']) ? ' [m]' : ''));
            $tab->setCellValue([$column, 5], SalarySheetMoney::clock($cell['out'] ?? null).(! empty($cell['out_manual']) ? ' [m]' : ''));
            $tab->setCellValue([$column, 6], (int) ($cell['late'] ?? 0));
            $tab->setCellValue([$column, 7], $otMinutes > 0 ? $otMinutes.' m' : ((($cell['ot'] ?? 0) === 0 || ($cell['ot'] ?? '') === '') ? '—' : $cell['ot']));
            $tab->setCellValue([$column, 8], (int) ($cell['early'] ?? 0));
            $tab->setCellValue([$column, 9], (int) ($cell['break'] ?? 0));
            $tab->setCellValue([$column, 10], $attended > 0 ? $attended.' m' : '—');
            $tab->setCellValue([$column, 11], $cell['status'] ?? '—');
            $tab->setCellValue([$column, 12], ($cell['holiday'] ?? '') !== '' ? $cell['holiday'] : '—');
            $tab->setCellValue([$column, 13], ($cell['leave'] ?? '') !== '' ? $cell['leave'] : '—');
            $tab->setCellValue([$column, 14], ($cell['gate'] ?? '') !== '' ? $cell['gate'] : '—');
        }

        $extra = SalarySheetMoney::moneyGridRows($days, $dates, ! $isPiece);
        $extraStart = 15;
        foreach ($extra as $offset => $row) {
            $excelRow = $extraStart + $offset;
            $tab->setCellValue('A'.$excelRow, $row['label']);
            foreach ($row['cells'] as $index => $value) {
                $tab->setCellValue([$index + 2, $excelRow], $value);
            }
        }
        $gridEnd = $extraStart + count($extra) - 1;

        $last = $this->column(count($dates) + 1);
        $tab->getStyle('A3:'.$last.'3')->applyFromArray($this->headStyle());
        $tab->getStyle('A3:'.$last.'3')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $tab->getRowDimension(3)->setRowHeight(42);
        $tab->getStyle('A11:'.$last.'14')->getFont()->setBold(true);
        $tab->getStyle('A3:'.$last.$gridEnd)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'wrapText' => true],
        ]);
        $tab->getStyle('A3:A'.$gridEnd)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        foreach (range($extraStart, $gridEnd) as $excelRow) {
            $tab->getRowDimension($excelRow)->setRowHeight(36);
        }

        $summaryRow = $gridEnd + 2;
        $tab->setCellValue('A'.$summaryRow, 'Pay summary');
        $tab->getStyle('A'.$summaryRow)->getFont()->setBold(true);
        $tab->setCellValue('A'.($summaryRow + 1), 'Item');
        $tab->setCellValue('B'.($summaryRow + 1), 'Hours');
        $tab->setCellValue('C'.($summaryRow + 1), 'Amount');
        $tab->getStyle('A'.($summaryRow + 1).':C'.($summaryRow + 1))->getFont()->setBold(true);

        $pairs = SalarySheetMoney::summaryRows($line, $isPiece);
        foreach ($pairs as $index => $pair) {
            $row = $summaryRow + 2 + $index;
            $tab->setCellValue('A'.$row, $pair[0]);
            $tab->setCellValue('B'.$row, $pair[1] ?? '');
            $tab->setCellValue('C'.$row, $pair[2] === null ? '' : $pair[2]);
        }
        $lastPair = $summaryRow + 1 + count($pairs);
        $tab->getStyle('A'.$lastPair.':C'.$lastPair)->getFont()->setBold(true);

        $row = $lastPair + 2;
        $adjust = $line->breakdown['net_adjustment'] ?? null;
        if (is_array($adjust) && ($adjust['reason'] ?? '') !== '') {
            $tab->setCellValue('A'.$row, 'Net pay change');
            $tab->getStyle('A'.$row)->getFont()->setBold(true);
            $row++;
            $tab->setCellValue('A'.$row, 'From counted');
            $tab->setCellValue('C'.$row, SalarySheetMoney::up($adjust['from'] ?? 0));
            $row++;
            $tab->setCellValue('A'.$row, 'To net pay');
            $tab->setCellValue('C'.$row, SalarySheetMoney::up($adjust['to'] ?? $line->net));
            $row++;
            $tab->setCellValue('A'.$row, 'Difference');
            $tab->setCellValue('C'.$row, SalarySheetMoney::up($adjust['delta'] ?? 0));
            $row++;
            $tab->setCellValue('A'.$row, 'Reason');
            $tab->setCellValue('B'.$row, (string) $adjust['reason']);
            $row++;
        }
        foreach ($line->breakdown['deductions'] ?? [] as $item) {
            $tab->setCellValue('A'.$row, $item['name']);
            $tab->setCellValue('C'.$row, SalarySheetMoney::up($item['amount'] ?? 0));
            $row++;
        }
        foreach ($line->breakdown['advances'] ?? [] as $item) {
            $tab->setCellValue('A'.$row, $item['name']);
            $tab->setCellValue('C'.$row, SalarySheetMoney::up($item['amount'] ?? 0));
            $row++;
        }

        $tab->getColumnDimension('A')->setWidth(24);
        $tab->getColumnDimension('B')->setWidth(12);
        $tab->getColumnDimension('C')->setWidth(12);
        for ($i = 2; $i <= count($dates) + 1; $i++) {
            $tab->getColumnDimension($this->column($i))->setWidth(12);
        }
    }

    /**
     * @return list<string>
     */
    private function dates(SalarySheet $sheet): array
    {
        $dates = [];
        $cursor = $sheet->starts_on->copy();
        while ($cursor->lte($sheet->ends_on)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        return $dates;
    }

    private function isPieceLine(SalarySheetLine $line): bool
    {
        return ($line->breakdown['salary_type'] ?? null) === 'piece'
            || (bool) $line->employee?->isPieceSalary();
    }

    private function hours(int $minutes): float
    {
        return round($minutes / 60, 2);
    }

    private function column(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(65 + ($number % 26)).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }

    private function tabTitle(SalarySheetLine $line): string
    {
        $code = preg_replace('/[^\w\- ]+/', '', (string) $line->employee?->employee_code) ?: 'person';

        return substr($code, 0, 31);
    }

    /**
     * @return array<string, mixed>
     */
    private function headStyle(): array
    {
        return [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ];
    }
}
