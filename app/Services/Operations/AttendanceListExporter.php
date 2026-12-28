<?php

namespace App\Services\Operations;

use App\Models\Department;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceListExporter
{
    /**
     * @param  list<string>  $dates
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    public function excel(Department|string $department, Carbon $starts, Carbon $ends, array $dates, Collection $rows): StreamedResponse
    {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $summary = $book->getActiveSheet();
        $summary->setTitle('Summary');
        $this->summary($summary, $department, $starts, $ends, $rows);

        foreach ($rows as $row) {
            $tab = $book->createSheet();
            $tab->setTitle($this->tabTitle($row));
            $this->person($tab, $department, $starts, $ends, $dates, $row);
        }

        $book->setActiveSheetIndex(0);
        $name = $this->filename($department, $starts, $ends, 'xlsx');

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  list<string>  $dates
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    public function pdf(Department|string $department, Carbon $starts, Carbon $ends, array $dates, Collection $rows): StreamedResponse|Response
    {
        $deptName = $this->departmentName($department);
        $html = view('operations.salary-sheets.print-attendance', [
            'department' => $department instanceof Department ? $department : null,
            'departmentLabel' => $deptName,
            'starts' => $starts,
            'ends' => $ends,
            'dates' => $dates,
            'rows' => $rows,
        ])->render();

        $name = $this->filename($department, $starts, $ends, 'pdf');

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

    public function filename(Department|string $department, Carbon $starts, Carbon $ends, string $ext): string
    {
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $this->departmentName($department)) ?: 'attendance';

        return 'attendance-'.$slug.'-'.$starts->format('Ymd').'-'.$ends->format('Ymd').'.'.$ext;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function summary(Worksheet $tab, Department|string $department, Carbon $starts, Carbon $ends, Collection $rows): void
    {
        $tab->setCellValue('A1', 'Attendance list · no salary');
        $tab->setCellValue('A2', $this->departmentName($department).' · '.$starts->format('d M Y').' to '.$ends->format('d M Y'));
        $headers = [
            'Code', 'Name', 'Department', 'Category', 'Type',
            'Present', 'Absent', 'Paid leave', 'Unpaid leave',
            'Attended hours', 'Late (min)', 'Early leave (min)', 'Break (min)', 'OT (min)',
        ];
        foreach ($headers as $index => $header) {
            $tab->setCellValue([$index + 1, 4], $header);
        }
        $tab->getStyle('A4:N4')->applyFromArray($this->headStyle());

        $row = 5;
        foreach ($rows as $item) {
            $person = $item['employee'];
            $tab->fromArray([
                $person->employee_code,
                $person->full_name,
                $person->department?->name,
                $person->employeeType?->name,
                $person->isPieceSalary() ? 'Piece based' : ($person->isHoursSalary() ? 'Hours based' : '—'),
                (int) $item['present_days'],
                (int) $item['absent_days'],
                (float) $item['paid_leave_days'],
                (float) $item['unpaid_leave_days'],
                round(((int) $item['attended_minutes']) / 60, 2),
                (int) $item['late_minutes'],
                (int) $item['early_minutes'],
                (int) $item['break_minutes'],
                (int) ($item['ot_minutes'] ?? 0),
            ], null, 'A'.$row);
            $row++;
        }

        foreach (range('A', 'N') as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }
    }

    /**
     * @param  list<string>  $dates
     * @param  array<string, mixed>  $row
     */
    private function person(Worksheet $tab, Department|string $department, Carbon $starts, Carbon $ends, array $dates, array $row): void
    {
        $person = $row['employee'];
        $tab->setCellValue('A1', 'Person ID');
        $tab->setCellValue('B1', $person->employee_code);
        $tab->setCellValue('C1', 'Employee Name');
        $tab->setCellValue('D1', $person->full_name);
        $tab->setCellValue('E1', 'Department');
        $tab->setCellValue('F1', $person->department?->name ?: $this->departmentName($department));
        $tab->setCellValue('G1', 'Category');
        $tab->setCellValue('H1', $person->employeeType?->name);
        $tab->setCellValue('I1', 'Type');
        $tab->setCellValue('J1', $person->isPieceSalary() ? 'Piece based' : ($person->isHoursSalary() ? 'Hours based' : '—'));
        $tab->setCellValue('A2', 'Dates');
        $tab->setCellValue('B2', $starts->format('d M Y').' – '.$ends->format('d M Y'));
        $tab->getStyle('A1:J2')->getFont()->setBold(true);

        $labels = [
            4 => 'Date',
            5 => 'Check-In',
            6 => 'Check-Out',
            7 => 'Late',
            8 => 'OT',
            9 => 'Early Leave',
            10 => 'Break',
            11 => 'Attended',
            12 => 'Status',
            13 => 'Company holiday',
            14 => 'Leave',
            15 => 'Gate pass',
        ];
        foreach ($labels as $r => $label) {
            $tab->setCellValue('A'.$r, $label);
        }

        foreach ($dates as $index => $date) {
            $column = $index + 2;
            $cell = $row['days'][$date] ?? [];
            $day = Carbon::parse($date);
            $tab->setCellValue([$column, 4], $day->format('d')."\n".$day->format('D'));
            $tab->setCellValue([$column, 5], $this->dash($cell['in'] ?? null));
            $tab->setCellValue([$column, 6], $this->dash($cell['out'] ?? null));
            $tab->setCellValue([$column, 7], (int) ($cell['late'] ?? 0));
            $tab->setCellValue([$column, 8], $this->ot($cell['ot'] ?? 0));
            $tab->setCellValue([$column, 9], (int) ($cell['early'] ?? 0));
            $tab->setCellValue([$column, 10], (int) ($cell['break'] ?? 0));
            $tab->setCellValue([$column, 11], (int) ($cell['attended'] ?? 0));
            $tab->setCellValue([$column, 12], $cell['status'] ?? '—');
            $tab->setCellValue([$column, 13], $this->dash($cell['holiday'] ?? null));
            $tab->setCellValue([$column, 14], $this->dash($cell['leave'] ?? null));
            $tab->setCellValue([$column, 15], $this->dash($cell['gate'] ?? null));
        }

        $last = $this->column(count($dates) + 1);
        $tab->getStyle('A4:'.$last.'4')->applyFromArray($this->headStyle());
        $tab->getStyle('A4:'.$last.'4')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $tab->getRowDimension(4)->setRowHeight(28);
        $tab->getStyle('A12:'.$last.'15')->getFont()->setBold(true);
        $tab->getStyle('A4:'.$last.'15')->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $tab->getStyle('A4:A15')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        $tab->setCellValue('A17', 'Attendance summary');
        $tab->getStyle('A17')->getFont()->setBold(true);
        $pairs = [
            ['Present days', (int) $row['present_days']],
            ['Absent days', (int) $row['absent_days']],
            ['Paid leave days', (float) $row['paid_leave_days']],
            ['Unpaid leave days', (float) $row['unpaid_leave_days']],
            ['Attended hours', round(((int) $row['attended_minutes']) / 60, 2)],
            ['Late minutes', (int) $row['late_minutes']],
            ['Early leave minutes', (int) $row['early_minutes']],
            ['Break minutes', (int) $row['break_minutes']],
            ['OT minutes', (int) ($row['ot_minutes'] ?? 0)],
        ];
        foreach ($pairs as $index => $pair) {
            $r = 18 + $index;
            $tab->setCellValue('A'.$r, $pair[0]);
            $tab->setCellValue('B'.$r, $pair[1]);
        }

        $detailRow = 18 + count($pairs) + 2;
        $tab->setCellValue('A'.$detailRow, 'Day notes');
        $tab->getStyle('A'.$detailRow)->getFont()->setBold(true);
        $detailRow++;
        $tab->fromArray(['Date', 'Status', 'In', 'Out', 'Late', 'Early leave', 'OT', 'Break', 'Attended', 'Holiday', 'Leave', 'Gate pass'], null, 'A'.$detailRow);
        $tab->getStyle('A'.$detailRow.':L'.$detailRow)->applyFromArray($this->headStyle());
        $detailRow++;

        foreach ($dates as $date) {
            $cell = $row['days'][$date] ?? [];
            $tab->fromArray([
                Carbon::parse($date)->format('d M Y'),
                $cell['status'] ?? '—',
                $this->dash($cell['in'] ?? null),
                $this->dash($cell['out'] ?? null),
                (int) ($cell['late'] ?? 0),
                (int) ($cell['early'] ?? 0),
                $this->ot($cell['ot'] ?? 0),
                (int) ($cell['break'] ?? 0),
                (int) ($cell['attended'] ?? 0),
                $this->dash($cell['holiday'] ?? null),
                $this->dash($cell['leave'] ?? null),
                $this->dash($cell['gate'] ?? null),
            ], null, 'A'.$detailRow);
            $detailRow++;
        }

        foreach (range('A', 'L') as $column) {
            $tab->getColumnDimension($column)->setAutoSize(true);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function tabTitle(array $row): string
    {
        $code = preg_replace('/[^\w\- ]+/', '', (string) ($row['employee']->employee_code ?? 'person')) ?: 'person';

        return substr($code, 0, 28);
    }

    private function dash(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' || $text === '0' ? '—' : $text;
    }

    private function ot(mixed $value): int|string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return 0;
        }

        return is_numeric($value) ? (int) $value : (string) $value;
    }

    private function column(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    private function headStyle(): array
    {
        return [
            'font' => ['bold' => true, 'color' => ['rgb' => '1C161A']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F7F4F5']],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
        ];
    }

    private function departmentName(Department|string $department): string
    {
        return is_string($department) ? $department : (string) $department->name;
    }
}
