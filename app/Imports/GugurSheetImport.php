<?php

namespace App\Imports;

use App\Models\PendaftaranPraktikum;
use App\Models\PenilaianAkhir;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;

class GugurSheetImport implements ToCollection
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
     * Parse GUGUR worksheet rows into preview items without mutating the database.
     *
     * @return array<int, array<string, mixed>>
     */
    public function extractPreview(Collection $rows, string $sheetName = 'GUGUR'): array
    {
        $pendaftarans = PendaftaranPraktikum::with(['praktikan.user', 'praktikum', 'penilaianAkhir', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis'])
            ->where('praktikum_id', $this->praktikumId)
            ->where('status', 'verified')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        // Skip the first 2 rows of headers (Row 1: headers, Row 2: empty, Row 3: data)
        $dataRows = $rows->slice(2);
        $previewItems = [];

        foreach ($dataRows as $rIdx => $row) {
            $rawNpm = trim((string) ($row[0] ?? ''));
            if (empty($rawNpm)) {
                continue;
            }

            $cleanNpm = preg_replace('/\s+/', '', $rawNpm);
            $rawNama = trim((string) ($row[1] ?? ''));
            $alasan = trim((string) ($row[3] ?? ''));

            $pendaftaran = $pendaftarans->first(function ($item) use ($cleanNpm) {
                return preg_replace('/\s+/', '', trim((string) $item->praktikan->npm)) === $cleanNpm;
            });

            if (! $pendaftaran) {
                $previewItems[] = [
                    'type' => 'gugur',
                    'sheet' => $sheetName,
                    'row_number' => $rIdx + 1,
                    'npm' => $rawNpm,
                    'nama' => $rawNama !== '' ? $rawNama : '-',
                    'pendaftaran_id' => null,
                    'alasan' => $alasan,
                    'is_valid' => false,
                    'error' => 'NPM tidak terdaftar pada praktikum ini.',
                    'payload' => null,
                ];

                continue;
            }

            $penilaianAkhir = $pendaftaran->penilaianAkhir;
            $nilaiDosen = $penilaianAkhir?->nilai_dosen ?? [];
            $nilaiLaporan = $penilaianAkhir?->nilai_laporan ?? 0;
            $nilaiTugasAkhir = $penilaianAkhir?->nilai_tugas_akhir ?? 0;

            $calculated = PenilaianAkhir::calculateGrades($pendaftaran, $nilaiDosen, $nilaiLaporan, $nilaiTugasAkhir, true, $alasan);

            $previewItems[] = [
                'type' => 'gugur',
                'sheet' => $sheetName,
                'row_number' => $rIdx + 1,
                'npm' => $pendaftaran->praktikan->npm,
                'nama' => $pendaftaran->praktikan->user->name ?? $rawNama,
                'pendaftaran_id' => $pendaftaran->id,
                'alasan' => $alasan,
                'is_valid' => true,
                'error' => null,
                'payload' => $calculated,
            ];
        }

        return $previewItems;
    }
}
