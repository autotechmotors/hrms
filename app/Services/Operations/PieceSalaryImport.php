<?php

namespace App\Services\Operations;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

class PieceSalaryImport
{
    /**
     * @return list<array{code: string, amount: ?float, raw: string}>
     */
    public function rows(UploadedFile $file): array
    {
        $book = IOFactory::load($file->getRealPath());
        $sheet = $book->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);
        if ($rows === []) {
            return [];
        }

        $header = array_map(fn ($cell) => $this->norm((string) $cell), $rows[0] ?? []);
        $codeAt = $this->column($header, ['employee id', 'employee_id', 'employee code', 'code', 'id']);
        $amountAt = $this->column($header, ['net salary', 'net_salary', 'salary', 'net', 'amount']);
        $start = 0;
        if ($codeAt !== null && $amountAt !== null) {
            $start = 1;
        } else {
            $codeAt = 0;
            $amountAt = 1;
        }

        $out = [];
        foreach (array_slice($rows, $start) as $row) {
            $code = trim((string) ($row[$codeAt] ?? ''));
            $raw = trim((string) ($row[$amountAt] ?? ''));
            if ($code === '' && $raw === '') {
                continue;
            }
            $amount = is_numeric(str_replace([',', '₹', ' '], '', $raw))
                ? round((float) str_replace([',', '₹', ' '], '', $raw), 2)
                : null;
            $out[] = ['code' => $code, 'amount' => $amount, 'raw' => $raw];
        }

        return $out;
    }

    /**
     * @param  list<string>  $header
     * @param  list<string>  $names
     */
    private function column(array $header, array $names): ?int
    {
        foreach ($header as $index => $label) {
            if (in_array($label, $names, true)) {
                return (int) $index;
            }
        }

        return null;
    }

    private function norm(string $value): string
    {
        $value = strtolower(trim($value));
        $value = str_replace(['_', '-'], ' ', $value);

        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }
}
