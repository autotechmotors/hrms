<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeCustomFieldValue;
use App\Models\User;
use App\Support\BankName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeExporter
{
    public function download(Builder $query, bool $includeBankDetails = true): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Employees');

        $headers = EmployeeImporter::HEADERS;
        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }
        $lastCol = $this->columnLetter(count($headers));
        $sheet->getStyle('A1:'.$lastCol.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        $stringCols = [
            'employee_id', 'phone', 'alternate_phone', 'postal_code',
            'department_code', 'employee_type_code', 'employment_status_code', 'role',
            'account_number', 'ifsc', 'reporting_manager_id',
        ];
        $relations = [
            'department:id,code,name',
            'employeeType:id,code,name',
            'employmentStatus:id,code,name',
            'role:id,slug,name',
            'user:id',
            'user.roles:id,slug,name',
            'manager:id,employee_code',
            'currentSalary',
            'salaries',
            'customValues.field',
        ];
        if ($includeBankDetails) {
            $relations[] = 'activeBankAccount';
        }

        $row = 2;
        $query->with($relations)
            ->orderBy('employee_code')
            ->chunk(200, function ($employees) use ($sheet, $headers, $stringCols, $includeBankDetails, &$row): void {
                foreach ($employees as $employee) {
                    /** @var Employee $employee */
                    $salary = $employee->isHoursSalary()
                        ? ($employee->currentSalary ?? $employee->salaries->sortByDesc(fn ($s) => [$s->effective_from?->toDateString(), $s->id])->first())
                        : null;
                    $bank = $includeBankDetails ? $employee->activeBankAccount : null;
                    $bloodGroup = $this->bloodGroup($employee);
                    $role = $employee->role ?? $employee->user?->roles?->first();

                    $values = [
                        'employee_id' => (string) $employee->employee_code,
                        'first_name' => (string) $employee->first_name,
                        'middle_name' => (string) ($employee->middle_name ?? ''),
                        'last_name' => (string) ($employee->last_name ?? ''),
                        'email' => (string) ($employee->email ?? ''),
                        'phone' => (string) ($employee->phone ?? ''),
                        'alternate_phone' => (string) ($employee->alternate_phone ?? ''),
                        'gender' => (string) ($employee->gender ?? ''),
                        'date_of_birth' => optional($employee->date_of_birth)->toDateString() ?? '',
                        'joining_date' => optional($employee->joining_date)->toDateString() ?? '',
                        'address' => (string) ($employee->address ?? ''),
                        'city' => (string) ($employee->city ?? ''),
                        'state' => (string) ($employee->state ?? ''),
                        'postal_code' => (string) ($employee->postal_code ?? ''),
                        'department_code' => (string) ($employee->department?->name ?: ($employee->department?->code ?? '')),
                        'employee_type_code' => (string) ($employee->employeeType?->name ?: ($employee->employeeType?->code ?? '')),
                        'employment_status_code' => (string) ($employee->employmentStatus?->name ?: ($employee->employmentStatus?->code ?? '')),
                        'role' => (string) ($role?->name ?: ($role?->slug ?? '')),
                        'reporting_manager_id' => (string) ($employee->manager?->employee_code ?? ''),
                        'salary_type' => (string) ($employee->salary_type ?? Employee::SALARY_HOURS),
                        'salary' => $salary && (float) $salary->gross_monthly > 0 ? round((float) $salary->gross_monthly, 2) : '',
                        'starts_on' => $salary ? (optional($salary->effective_from)->toDateString() ?? '') : '',
                        'bank_holder_name' => (string) ($bank?->beneficiary_name ?? ''),
                        'bank' => $bank ? BankName::orFromIfsc($bank->bank_name, $bank->ifsc) : '',
                        'account_number' => (string) ($bank?->account_number ?? ''),
                        'ifsc' => (string) ($bank?->ifsc ?? ''),
                        'branch' => (string) ($bank?->branch_name ?? ''),
                        'effective_from' => $bank ? (optional($bank->effective_from)->toDateString() ?? '') : '',
                        'blood_group' => $bloodGroup,
                    ];

                    foreach ($headers as $colIndex => $colName) {
                        $coord = $this->columnLetter($colIndex + 1).$row;
                        $val = $values[$colName] ?? '';
                        if (in_array($colName, $stringCols, true)) {
                            $sheet->setCellValueExplicit($coord, (string) $val, DataType::TYPE_STRING);
                        } else {
                            $sheet->setCellValue($coord, $val);
                        }
                    }
                    $row++;
                }
            });

        if ($row > 2) {
            $sheet->getStyle('A1:'.$lastCol.($row - 1))->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
        }

        for ($i = 1; $i <= count($headers); $i++) {
            $sheet->getColumnDimension($this->columnLetter($i))->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, 'employees.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function downloadCredentials(
        Builder $query,
        string $scopeLabel = 'All Departments',
        ?User $actor = null,
        bool $autoGenerateMissing = true,
        ?EmployeeLoginService $logins = null,
    ): StreamedResponse {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('ID & Password');

        $headers = ['Employee Name', 'Employee ID', 'Password'];
        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }

        $lastCol = $this->columnLetter(count($headers));
        $sheet->getStyle('A1:'.$lastCol.'1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E10613']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('A2');

        $employees = $query
            ->with([
                'department:id,code,name',
            ])
            ->get()
            ->sort(function (Employee $a, Employee $b): int {
                $deptCmp = strnatcasecmp((string) ($a->department?->name ?? 'zzzzzz'), (string) ($b->department?->name ?? 'zzzzzz'));
                if ($deptCmp !== 0) {
                    return $deptCmp;
                }

                return strnatcasecmp((string) $a->employee_code, (string) $b->employee_code);
            })
            ->values();

        $loginService = $autoGenerateMissing ? ($logins ?? app(EmployeeLoginService::class)) : null;
        $row = 2;

        foreach ($employees as $employee) {
            /** @var Employee $employee */
            $password = (string) ($employee->generated_password ?? '');
            if ($loginService && ($employee->user_id === null || trim($password) === '')) {
                $generated = $loginService->ensure($employee, false, $actor);
                $password = (string) ($generated['password'] ?? '');
            }

            $sheet->setCellValueExplicit('A'.$row, (string) $employee->full_name, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$row, (string) $employee->employee_code, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C'.$row, $password, DataType::TYPE_STRING);

            if ($row % 2 === 1) {
                $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setRGB('FAFAFC');
            }
            $sheet->getStyle('B'.$row.':C'.$row)->getFont()->setBold(true);

            $row++;
        }

        if ($row > 2) {
            $sheet->getStyle('A1:'.$lastCol.($row - 1))->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E4E4EE']]],
            ]);
        }

        for ($i = 1; $i <= count($headers); $i++) {
            $sheet->getColumnDimension($this->columnLetter($i))->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $slug = Str::slug($scopeLabel ?: 'all-departments') ?: 'all-departments';
        $filename = 'employee-id-password-'.$slug.'-'.now()->format('Y-m-d').'.xlsx';

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function bloodGroup(Employee $employee): string
    {
        $match = $employee->customValues->first(function (EmployeeCustomFieldValue $val): bool {
            $field = $val->field;

            return $field && ($field->code === 'BLOOD' || mb_strtolower(trim($field->name)) === 'blood group');
        });

        return (string) ($match?->value ?? '');
    }

    private function columnLetter(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }
}
