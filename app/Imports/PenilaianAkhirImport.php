<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\IOFactory;

class PenilaianAkhirImport implements WithMultipleSheets
{
    protected $praktikumId;

    protected $file;

    public function __construct($praktikumId, $file = null)
    {
        $this->praktikumId = $praktikumId;
        $this->file = $file;
    }

    /**
     * Parse all worksheets in an uploaded workbook for preview without mutating the database.
     *
     * @return array{nilai_rows: array<int, array<string, mixed>>, gugur_rows: array<int, array<string, mixed>>, valid_count: int, invalid_count: int}
     */
    public static function buildPreview(string $praktikumId, string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $nilaiRows = [];
        $gugurRows = [];

        $nilaiImporter = new NilaiSheetImport($praktikumId);
        $gugurImporter = new GugurSheetImport($praktikumId);

        foreach ($spreadsheet->getSheetNames() as $name) {
            $sheet = $spreadsheet->getSheetByName($name);
            if (! $sheet) {
                continue;
            }

            $rows = collect($sheet->toArray(null, true, true, false))
                ->map(fn ($r) => collect($r));

            if (strtoupper(trim($name)) === 'GUGUR') {
                array_push($gugurRows, ...$gugurImporter->extractPreview($rows, $name));
            } else {
                array_push($nilaiRows, ...$nilaiImporter->extractPreview($rows, $name));
            }
        }

        $allRows = array_merge($nilaiRows, $gugurRows);
        $validCount = collect($allRows)->where('is_valid', true)->count();
        $invalidCount = collect($allRows)->where('is_valid', false)->count();

        return [
            'nilai_rows' => $nilaiRows,
            'gugur_rows' => $gugurRows,
            'valid_count' => $validCount,
            'invalid_count' => $invalidCount,
        ];
    }

    public function sheets(): array
    {
        if ($this->file && file_exists($this->file->getRealPath())) {
            try {
                $spreadsheet = IOFactory::load($this->file->getRealPath());
                $sheetNames = $spreadsheet->getSheetNames();

                $sheets = [];
                foreach ($sheetNames as $name) {
                    if ($name === 'GUGUR') {
                        $sheets[$name] = new GugurSheetImport($this->praktikumId);
                    } else {
                        $sheets[$name] = new NilaiSheetImport($this->praktikumId);
                    }
                }

                return $sheets;
            } catch (\Exception $e) {
                // Fallback if parsing fails
            }
        }

        return [
            'NILAI' => new NilaiSheetImport($this->praktikumId),
            'GUGUR' => new GugurSheetImport($this->praktikumId),
        ];
    }
}
