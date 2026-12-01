<?php

namespace App\Exports;

use App\Models\PenilaianAkhir;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PenilaianAkhirExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    protected $praktikum;

    protected $grades;

    protected $meetingSlots;

    public function __construct($praktikum, array $grades, ?array $meetingSlots = null)
    {
        $this->praktikum = $praktikum;
        $this->grades = $grades;
        $this->meetingSlots = $meetingSlots ?? PenilaianAkhir::resolveMeetingSlots($praktikum);
    }

    public function collection()
    {
        return collect($this->grades);
    }

    public function headings(): array
    {
        $headings = ['NPM', 'Nama'];

        foreach ($this->meetingSlots as $slot) {
            $prefix = $slot['short_label'];
            $headings[] = "{$prefix} Prak";
            $headings[] = "{$prefix} Ast";
            $headings[] = "{$prefix} Dos";
        }

        $headings[] = 'Lprn';

        if ($this->praktikum->ada_tugas_akhir) {
            $headings[] = 'Tugas Akhir';
        }

        $headings[] = 'Tot Prak';
        $headings[] = 'Tot Ast';
        $headings[] = 'Tot Prak+Ast';
        $headings[] = 'Tot Dos';
        $headings[] = 'Nilai Akhir';
        $headings[] = 'Huruf';
        $headings[] = 'Status';

        return $headings;
    }

    public function map($gradeData): array
    {
        $pendaftaran = $gradeData['pendaftaran'];
        $g = $gradeData['grades'];

        $row = [
            $pendaftaran->praktikan->npm,
            $pendaftaran->praktikan->user->name,
        ];

        $slotScores = PenilaianAkhir::extractSlotScores($pendaftaran, $this->meetingSlots);
        $nilaiDosen = is_array($g['nilai_dosen'] ?? null) ? $g['nilai_dosen'] : [];

        foreach ($this->meetingSlots as $slot) {
            $i = $slot['index'];
            $row[] = $slotScores['prak'][$i] ?? 0;
            $row[] = $slotScores['ast'][$i] ?? 0;
            $row[] = PenilaianAkhir::resolveDosenScoreForSlot($nilaiDosen, $slot);
        }

        $row[] = $g['nilai_laporan'] ?? 0;

        if ($this->praktikum->ada_tugas_akhir) {
            $row[] = $g['nilai_tugas_akhir'] ?? 0;
        }

        $row[] = number_format($g['total_praktikum'], 2);
        $row[] = number_format($g['total_asistensi'], 2);
        $row[] = number_format($g['total_praktikum_asistensi'], 2);
        $row[] = number_format($g['total_dosen'], 2);
        $row[] = number_format($g['nilai_akhir'], 2);
        $row[] = $g['nilai_huruf'];

        $isGugur = $g['is_gugur'] ?? false;
        if ($isGugur) {
            $row[] = 'GUGUR';
        } else {
            $row[] = $g['status_kelulusan'];
        }

        return $row;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'size' => 11],
                'fill' => ['fillType' => 'solid', 'color' => ['rgb' => 'F4F4F5']],
                'borders' => [
                    'allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'D4D4D8']],
                ],
            ],
        ];
    }
}
