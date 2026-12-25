<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\SalarySheetLine;

class AdvancePayBasis
{
    /**
     * @return array{kind: string, label: string, salary: ?float, known: bool}
     */
    public static function for(?Employee $employee, ?float $pieceNet = null): array
    {
        if (! $employee) {
            return ['kind' => 'unknown', 'label' => '—', 'salary' => null, 'known' => false];
        }

        if ($employee->isPieceSalary()) {
            $net = $pieceNet;
            if ($net === null) {
                $line = SalarySheetLine::query()
                    ->where('employee_id', $employee->id)
                    ->whereHas('sheet', fn ($query) => $query->whereIn('status', ['pending', 'approved']))
                    ->latest('id')
                    ->first(['net']);
                $net = $line ? (float) $line->net : null;
            }

            return [
                'kind' => 'piece',
                'label' => $net === null ? 'Piece based' : '₹'.number_format($net, 2).' net',
                'salary' => $net,
                'known' => $net !== null,
            ];
        }

        $monthly = (float) ($employee->currentSalary?->gross_monthly ?? 0);

        return [
            'kind' => 'hours',
            'label' => $monthly > 0 ? '₹'.number_format($monthly, 2).' / month' : 'Salary not set',
            'salary' => $monthly > 0 ? $monthly : null,
            'known' => $monthly > 0,
        ];
    }

    public static function exceeds(?float $salary, float $amount): bool
    {
        return $salary !== null && $amount > $salary + 0.001;
    }
}
