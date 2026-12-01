<?php

namespace App\Imports;

use App\Models\PendaftaranPraktikum;
use App\Models\PenilaianAkhir;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;

class NilaiSheetImport implements ToCollection
{
    protected $praktikumId;

    public function __construct($praktikumId)
    {
        $this->praktikumId = $praktikumId;
    }

    public function collection(Collection $rows)
    {
        foreach ($this->extractPreview($rows) as $item) {
            if (! $item['is_valid'] || ! $item['pendaftaran_id']) {
                continue;
            }

            PenilaianAkhir::updateOrCreate(
                ['pendaftaran_id' => $item['pendaftaran_id']],
                $item['payload']
            );
        }
    }

    /**
     * Parse worksheet rows into preview items without mutating the database.
     *
     * @return array<int, array<string, mixed>>
     */
    public function extractPreview(Collection $rows, string $sheetName = 'NILAI'): array
    {
        $pendaftarans = PendaftaranPraktikum::with(['praktikan.user', 'praktikum', 'penilaianAkhir', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis'])
            ->where('praktikum_id', $this->praktikumId)
            ->where('status', 'verified')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $praktikum = $pendaftarans->first()?->praktikum ?? \App\Models\Praktikum::find($this->praktikumId);
        if (! $praktikum) {
            return [];
        }

        $meetingSlots = PenilaianAkhir::resolveMeetingSlots($praktikum);
        $totalSlots = count($meetingSlots);

        // 1. Find Header Row & NPM Column
        $npmColIdx = 0;
        $namaColIdx = 1;
        $headerRowIdx = null;

        foreach ($rows as $rIdx => $row) {
            foreach ($row as $cIdx => $cell) {
                $val = strtoupper(trim((string) $cell));
                if ($val === 'NPM' || str_contains($val, 'NPM') || $val === 'NIM') {
                    $npmColIdx = $cIdx;
                    $headerRowIdx = $rIdx;
                    break 2;
                }
            }
        }

        if ($headerRowIdx !== null) {
            foreach (($rows[$headerRowIdx] ?? []) as $cIdx => $cell) {
                $val = strtoupper(trim((string) $cell));
                if ($val === 'NAMA' || str_contains($val, 'NAMA')) {
                    $namaColIdx = $cIdx;
                    break;
                }
            }
        }

        // Fallback: If no explicit NPM header string found, find first row where column 0 or 1 looks like NPM
        if ($headerRowIdx === null) {
            foreach ($rows as $rIdx => $row) {
                $c0 = preg_replace('/[^\d]/', '', (string) ($row[0] ?? ''));
                $c1 = preg_replace('/[^\d]/', '', (string) ($row[1] ?? ''));
                if (strlen($c0) >= 7) {
                    $npmColIdx = 0;
                    $namaColIdx = 1;
                    $headerRowIdx = max(0, $rIdx - 1);
                    break;
                } elseif (strlen($c1) >= 7) {
                    $npmColIdx = 1;
                    $namaColIdx = 2;
                    $headerRowIdx = max(0, $rIdx - 1);
                    break;
                }
            }
        }

        if ($headerRowIdx === null) {
            $headerRowIdx = 0;
        }

        // 2. Map Meeting Dosen Columns Dynamically (supports Pertemuan X / P{i} and legacy Modul X / M{i})
        $dosenColMap = [];

        for ($r = 0; $r <= min($headerRowIdx + 1, $rows->count() - 1); $r++) {
            $hRow = $rows[$r] ?? [];
            foreach ($hRow as $cIdx => $cellVal) {
                $cellStr = strtolower(trim((string) $cellVal));
                if ($cellStr === '') {
                    continue;
                }

                foreach ($meetingSlots as $slot) {
                    $i = $slot['index'];
                    $slotLabel = $slot['normalized_label'];

                    $matchesSlotLabel = $slotLabel !== '' && (
                        $cellStr === $slotLabel
                        || $cellStr === "nilai dosen {$slotLabel}"
                        || (str_contains($cellStr, $slotLabel) && (str_contains($cellStr, 'dos') || str_contains($cellStr, 'dosen')))
                    );

                    if (
                        $matchesSlotLabel ||
                        preg_match('/^(?:p|m)0*'.$i.'(?!\d)[\s\-\_\(\)]*(?:dos|dosen)?$/i', $cellStr) ||
                        preg_match('/(?:dosen|dos).*\b(?:pertemuan|modul)[\s\-_]*0*'.$i.'(?!\d)/i', $cellStr) ||
                        preg_match('/\b(?:pertemuan|modul)[\s\-_]*0*'.$i.'(?!\d).*(?:dosen|dos)?$/i', $cellStr)
                    ) {
                        if (! isset($dosenColMap[$i]) || str_contains($cellStr, 'dos') || str_contains($cellStr, 'dosen')) {
                            $dosenColMap[$i] = $cIdx;
                        }
                    }
                }
            }
        }

        // Fallback column map for any meeting not explicitly matched by header name
        for ($i = 1; $i <= $totalSlots; $i++) {
            if (! isset($dosenColMap[$i])) {
                $matrixDosCol = ($npmColIdx + 2) + 2 + ($i - 1) * 3;
                $templateDosCol = ($npmColIdx + 2) + ($i - 1);

                $dataSample = $rows->slice($headerRowIdx + 1, 10);
                $hasMatrixData = $dataSample->pluck($matrixDosCol)->filter(fn ($v) => is_numeric($v) && intval($v) > 0)->count() > 0;

                if ($hasMatrixData) {
                    $dosenColMap[$i] = $matrixDosCol;
                } else {
                    $dosenColMap[$i] = $templateDosCol;
                }
            }
        }

        // 3. Process Data Rows
        $previewItems = [];
        $dataRows = $rows->slice($headerRowIdx + 1);

        foreach ($dataRows as $rIdx => $row) {
            $rawNpm = trim((string) ($row[$npmColIdx] ?? ''));
            if (empty($rawNpm)) {
                continue;
            }

            $cleanNpm = preg_replace('/[^\d]/', '', $rawNpm);
            if (empty($cleanNpm)) {
                continue;
            }

            $rawNama = trim((string) ($row[$namaColIdx] ?? ''));

            $pendaftaran = $pendaftarans->first(function ($item) use ($cleanNpm) {
                $pNpm = preg_replace('/[^\d]/', '', trim((string) $item->praktikan->npm));

                return $pNpm === $cleanNpm;
            });

            if (! $pendaftaran) {
                $previewItems[] = [
                    'type' => 'nilai',
                    'sheet' => $sheetName,
                    'row_number' => $rIdx + 1,
                    'npm' => $rawNpm,
                    'nama' => $rawNama !== '' ? $rawNama : '-',
                    'pendaftaran_id' => null,
                    'old_nilai_dosen' => [],
                    'new_nilai_dosen' => [],
                    'old_nilai_akhir' => null,
                    'new_nilai_akhir' => null,
                    'old_nilai_huruf' => null,
                    'new_nilai_huruf' => null,
                    'is_valid' => false,
                    'error' => 'NPM tidak terdaftar pada praktikum ini.',
                    'payload' => null,
                ];

                continue;
            }

            $existingRecord = $pendaftaran->penilaianAkhir;
            $existingDosenRaw = $existingRecord?->nilai_dosen ?? [];
            $oldDosen = [];
            foreach ($meetingSlots as $slot) {
                $oldDosen[$slot['index']] = PenilaianAkhir::resolveDosenScoreForSlot($existingDosenRaw, $slot);
            }

            // Extract lecturer scores
            $nilaiDosen = [];
            $rowErrors = [];
            foreach ($meetingSlots as $slot) {
                $i = $slot['index'];
                $colIdx = $dosenColMap[$i] ?? (($npmColIdx + 2) + ($i - 1));
                $rawVal = $row[$colIdx] ?? null;

                if ($rawVal !== null && trim((string) $rawVal) !== '') {
                    $strVal = str_replace(',', '.', trim((string) $rawVal));
                    if (is_numeric($strVal)) {
                        $rounded = (int) round((float) $strVal);
                        if ($rounded < 0 || $rounded > 100) {
                            $rowErrors[] = "Nilai {$slot['short_label']} ({$rounded}) harus 0-100.";
                        }
                        $nilaiDosen[$i] = $rounded;
                    } else {
                        $rowErrors[] = "Nilai {$slot['short_label']} bukan angka.";
                        $nilaiDosen[$i] = $oldDosen[$i];
                    }
                } else {
                    $nilaiDosen[$i] = $oldDosen[$i];
                }
            }

            $nilaiLaporan = $existingRecord?->nilai_laporan ?? 0;
            $nilaiTugasAkhir = $existingRecord?->nilai_tugas_akhir ?? 0;
            $isGugur = $existingRecord?->is_gugur ?? false;
            $alasanGugur = $existingRecord?->alasan_gugur ?? null;

            $calculated = PenilaianAkhir::calculateGrades($pendaftaran, $nilaiDosen, $nilaiLaporan, $nilaiTugasAkhir, $isGugur, $alasanGugur);

            $previewItems[] = [
                'type' => 'nilai',
                'sheet' => $sheetName,
                'row_number' => $rIdx + 1,
                'npm' => $pendaftaran->praktikan->npm,
                'nama' => $pendaftaran->praktikan->user->name ?? $rawNama,
                'pendaftaran_id' => $pendaftaran->id,
                'old_nilai_dosen' => $oldDosen,
                'new_nilai_dosen' => $calculated['nilai_dosen'],
                'old_nilai_akhir' => $existingRecord?->nilai_akhir,
                'new_nilai_akhir' => $calculated['nilai_akhir'],
                'old_nilai_huruf' => $existingRecord?->nilai_huruf,
                'new_nilai_huruf' => $calculated['nilai_huruf'],
                'is_valid' => empty($rowErrors),
                'error' => empty($rowErrors) ? null : implode(' ', $rowErrors),
                'payload' => empty($rowErrors) ? $calculated : null,
            ];
        }

        return $previewItems;
    }
}
