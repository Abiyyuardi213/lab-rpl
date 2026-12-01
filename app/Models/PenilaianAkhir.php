<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PenilaianAkhir extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'pendaftaran_id',
        'nilai_dosen',
        'nilai_laporan',
        'nilai_tugas_akhir',
        'total_praktikum',
        'total_asistensi',
        'total_praktikum_asistensi',
        'total_dosen',
        'nilai_akhir',
        'nilai_huruf',
        'status_kelulusan',
        'is_gugur',
        'alasan_gugur',
    ];

    protected $casts = [
        'nilai_dosen' => 'array',
        'is_gugur' => 'boolean',
        'nilai_laporan' => 'integer',
        'nilai_tugas_akhir' => 'integer',
        'total_praktikum' => 'float',
        'total_asistensi' => 'float',
        'total_praktikum_asistensi' => 'float',
        'total_dosen' => 'float',
        'nilai_akhir' => 'float',
    ];

    public function pendaftaran()
    {
        return $this->belongsTo(PendaftaranPraktikum::class, 'pendaftaran_id');
    }

    public static function isTugasAkhirTitle(?string $title): bool
    {
        $lower = strtolower(trim((string) $title));

        return $lower !== '' && (str_contains($lower, 'tugas akhir') || str_contains($lower, 'ta ') || str_contains($lower, 'akhir'));
    }

    private static function normalizeTitle(?string $title): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $title)));
    }

    private static function matchesSlotTitle(?string $title, int $index, string $normalizedSlotLabel = ''): bool
    {
        $norm = self::normalizeTitle($title);
        if ($norm === '') {
            return false;
        }

        if ($normalizedSlotLabel !== '' && ($norm === $normalizedSlotLabel || str_contains($norm, $normalizedSlotLabel))) {
            return true;
        }

        return (bool) preg_match('/\b(?:pertemuan|modul)\s*0*'.$index.'(?!\d)/i', $norm);
    }

    /**
     * Resolve dynamic meeting slots for a practicum from its non-TA schedules,
     * grouping multi-session and susulan schedules by normalized title,
     * with fallback to 1..jumlah_modul when no schedules exist yet.
     *
     * @return array<int, array{index:int, short_label:string, label:string, normalized_label:string, jadwal_ids:array<int, int|string>}>
     */
    public static function resolveMeetingSlots(Praktikum $praktikum, $schedules = null): array
    {
        if ($schedules === null) {
            $schedules = $praktikum->relationLoaded('jadwals')
                ? $praktikum->jadwals
                : JadwalPraktikum::where('praktikum_id', $praktikum->id)
                    ->orderBy('tanggal', 'asc')
                    ->orderBy('waktu_mulai', 'asc')
                    ->get();
        }

        $sorted = collect($schedules)
            ->filter(fn ($s) => ! self::isTugasAkhirTitle($s->judul_modul))
            ->sortBy(fn ($s) => sprintf('%s %s %010d', $s->tanggal ?? '', $s->waktu_mulai ?? '', (int) $s->id))
            ->values();

        $groups = [];

        // Pass 1: Establish canonical chronological order from regular (non-susulan) schedules
        foreach ($sorted->where('is_susulan', false) as $s) {
            $label = trim((string) $s->judul_modul);
            $norm = self::normalizeTitle($label);
            if ($norm === '') {
                continue;
            }
            if (! isset($groups[$norm])) {
                $groups[$norm] = [
                    'label' => $label,
                    'normalized_label' => $norm,
                    'jadwal_ids' => [],
                ];
            }
            $groups[$norm]['jadwal_ids'][] = $s->id;
        }

        // Pass 2: Attach susulan schedules to their matching meeting group (or append if standalone)
        foreach ($sorted->where('is_susulan', true) as $s) {
            $label = trim((string) $s->judul_modul);
            $norm = self::normalizeTitle($label);
            if ($norm === '') {
                continue;
            }
            if (! isset($groups[$norm])) {
                $groups[$norm] = [
                    'label' => $label,
                    'normalized_label' => $norm,
                    'jadwal_ids' => [],
                ];
            }
            $groups[$norm]['jadwal_ids'][] = $s->id;
        }

        if (! empty($groups)) {
            $slots = [];
            $i = 1;
            foreach ($groups as $group) {
                $slots[] = [
                    'index' => $i,
                    'short_label' => 'P'.$i,
                    'label' => $group['label'],
                    'normalized_label' => $group['normalized_label'],
                    'jadwal_ids' => array_values(array_unique($group['jadwal_ids'])),
                ];
                $i++;
            }

            return $slots;
        }

        $fallbackCount = max(0, (int) $praktikum->jumlah_modul);
        $slots = [];
        for ($i = 1; $i <= $fallbackCount; $i++) {
            $slots[] = [
                'index' => $i,
                'short_label' => 'P'.$i,
                'label' => 'Pertemuan '.$i,
                'normalized_label' => 'pertemuan '.$i,
                'jadwal_ids' => [],
            ];
        }

        return $slots;
    }

    /**
     * Find an existing TugasAsistensi matching a resolved meeting slot,
     * supporting both current meeting titles and legacy "Modul X" titles.
     */
    public static function findTugasForSlot($tugasList, array $slot): ?TugasAsistensi
    {
        $index = (int) $slot['index'];
        $normLabel = (string) ($slot['normalized_label'] ?? '');

        $candidates = collect($tugasList)->filter(function ($t) use ($index, $normLabel) {
            return self::matchesSlotTitle($t->judul, $index, $normLabel);
        });

        if ($candidates->isEmpty()) {
            return null;
        }

        return $candidates->first(fn ($t) => $t->nilai !== null) ?? $candidates->first();
    }

    /**
     * Extract practical and assistance scores indexed by meeting slot number.
     *
     * @return array{prak: array<int, int>, ast: array<int, int>}
     */
    public static function extractSlotScores(PendaftaranPraktikum $pendaftaran, array $slots): array
    {
        $presensis = $pendaftaran->relationLoaded('presensis')
            ? $pendaftaran->presensis
            : $pendaftaran->presensis()->with(['jadwal', 'penilaian'])->get();

        $tugasList = $pendaftaran->relationLoaded('tugasAsistensis')
            ? $pendaftaran->tugasAsistensis
            : $pendaftaran->tugasAsistensis()->get();

        $prakScores = [];
        $astScores = [];

        foreach ($slots as $slot) {
            $i = (int) $slot['index'];
            $normLabel = (string) ($slot['normalized_label'] ?? '');
            $jadwalIds = $slot['jadwal_ids'] ?? [];

            $presCandidates = collect();
            if (! empty($jadwalIds)) {
                $presCandidates = $presensis->filter(fn ($p) => in_array($p->jadwal_id, $jadwalIds));
            }
            if ($presCandidates->isEmpty()) {
                $presCandidates = $presensis->filter(function ($p) use ($i, $normLabel) {
                    return $p->jadwal && self::matchesSlotTitle($p->jadwal->judul_modul, $i, $normLabel);
                });
            }

            $presensi = $presCandidates->first(fn ($p) => $p->penilaian !== null) ?? $presCandidates->first();
            $prakScores[$i] = ($presensi && $presensi->penilaian) ? (int) $presensi->penilaian->nilai : 0;

            $tugas = self::findTugasForSlot($tugasList, $slot);
            $astScores[$i] = $tugas ? (int) ($tugas->nilai ?? 0) : 0;
        }

        return [
            'prak' => $prakScores,
            'ast' => $astScores,
        ];
    }

    /**
     * Resolve lecturer score for a meeting slot, supporting integer keys and legacy labels.
     */
    public static function resolveDosenScoreForSlot(array $nilaiDosen, array $slot): int
    {
        $i = (int) $slot['index'];
        $label = (string) ($slot['label'] ?? '');

        $keys = [
            $i,
            (string) $i,
            $label,
            'Pertemuan '.$i,
            'Modul '.$i,
        ];

        foreach ($keys as $key) {
            if ($key !== '' && array_key_exists($key, $nilaiDosen) && $nilaiDosen[$key] !== null && $nilaiDosen[$key] !== '') {
                return (int) $nilaiDosen[$key];
            }
        }

        return 0;
    }

    public static function calculateGrades(PendaftaranPraktikum $pendaftaran, array $nilaiDosen = [], ?int $nilaiLaporan = null, ?int $nilaiTugasAkhir = null, bool $isGugur = false, ?string $alasanGugur = null, $schedules = null): array
    {
        $praktikum = $pendaftaran->praktikum;

        $presensis = $pendaftaran->relationLoaded('presensis') ? $pendaftaran->presensis : $pendaftaran->presensis()->with(['jadwal', 'penilaian'])->get();
        if (! $schedules) {
            $schedules = JadwalPraktikum::where('praktikum_id', $praktikum->id)
                ->orderBy('tanggal', 'asc')
                ->orderBy('waktu_mulai', 'asc')
                ->get();
        }

        $slots = self::resolveMeetingSlots($praktikum, $schedules);
        $totalMeetings = count($slots);

        // Auto-detect Tugas Akhir score from presensis if $nilaiTugasAkhir is null or 0
        $taPresensi = $presensis->first(function ($p) {
            return $p->jadwal && self::isTugasAkhirTitle($p->jadwal->judul_modul);
        });

        $autoTaScore = ($taPresensi && $taPresensi->penilaian) ? $taPresensi->penilaian->nilai : 0;

        if (($nilaiTugasAkhir === null || $nilaiTugasAkhir == 0) && $autoTaScore > 0) {
            $nilaiTugasAkhir = $autoTaScore;
        }

        $adaTugasAkhir = $praktikum->ada_tugas_akhir || $taPresensi !== null || ($nilaiTugasAkhir ?? 0) > 0;

        $slotScores = self::extractSlotScores($pendaftaran, $slots);
        $prakScores = $slotScores['prak'];
        $astScores = $slotScores['ast'];

        $dosScores = [];
        foreach ($slots as $slot) {
            $dosScores[$slot['index']] = self::resolveDosenScoreForSlot($nilaiDosen, $slot);
        }

        $sumPrak = array_sum($prakScores);
        if ($adaTugasAkhir) {
            $totalPrak = ($sumPrak + ($nilaiTugasAkhir ?? 0)) / ($totalMeetings + 1);
        } else {
            $totalPrak = $totalMeetings > 0 ? $sumPrak / $totalMeetings : 0;
        }

        $sumAst = array_sum($astScores);
        $totalAst = $totalMeetings > 0 ? $sumAst / $totalMeetings : 0;

        $totalPrakAst = (($nilaiLaporan ?? 0) + $totalPrak + $totalAst) / 3;

        $sumDos = array_sum($dosScores);
        $totalDos = $totalMeetings > 0 ? $sumDos / $totalMeetings : 0;

        $nilaiAkhir = ($totalPrakAst * 0.4) + ($totalDos * 0.6);

        $nilaiHuruf = 'E';
        if ($nilaiAkhir >= 91) {
            $nilaiHuruf = 'A+';
        } elseif ($nilaiAkhir >= 86) {
            $nilaiHuruf = 'A';
        } elseif ($nilaiAkhir >= 80) {
            $nilaiHuruf = 'A-';
        } elseif ($nilaiAkhir >= 76) {
            $nilaiHuruf = 'B+';
        } elseif ($nilaiAkhir >= 73) {
            $nilaiHuruf = 'B';
        } elseif ($nilaiAkhir >= 66) {
            $nilaiHuruf = 'B-';
        } elseif ($nilaiAkhir >= 61) {
            $nilaiHuruf = 'C+';
        } elseif ($nilaiAkhir >= 51) {
            $nilaiHuruf = 'C';
        } elseif ($nilaiAkhir >= 41) {
            $nilaiHuruf = 'D';
        } else {
            $nilaiHuruf = 'E';
        }

        $statusKelulusan = in_array($nilaiHuruf, ['D', 'E'], true) ? 'TIDAK LULUS' : 'LULUS';

        return [
            'nilai_dosen' => $dosScores,
            'nilai_laporan' => $nilaiLaporan,
            'nilai_tugas_akhir' => $nilaiTugasAkhir,
            'total_praktikum' => round($totalPrak, 2),
            'total_asistensi' => round($totalAst, 2),
            'total_praktikum_asistensi' => round($totalPrakAst, 2),
            'total_dosen' => round($totalDos, 2),
            'nilai_akhir' => round($nilaiAkhir, 2),
            'nilai_huruf' => $nilaiHuruf,
            'status_kelulusan' => $isGugur ? 'TIDAK LULUS' : $statusKelulusan,
            'is_gugur' => $isGugur,
            'alasan_gugur' => $alasanGugur,
        ];
    }

    /**
     * Synchronize and recalculate final grades for a given registration.
     * If a PenilaianAkhir record already exists in the database, recalculates
     * derived totals using the latest live module scores and silently persists any updates.
     */
    public static function syncRegistration(PendaftaranPraktikum $pendaftaran, $schedules = null): array
    {
        $penilaianAkhir = $pendaftaran->relationLoaded('penilaianAkhir')
            ? $pendaftaran->penilaianAkhir
            : $pendaftaran->penilaianAkhir()->first();

        $presensis = $pendaftaran->relationLoaded('presensis')
            ? $pendaftaran->presensis
            : $pendaftaran->presensis()->with(['jadwal', 'penilaian'])->get();

        // Auto-detect Tugas Akhir score from presensis if available
        $taPresensi = $presensis->first(function ($p) {
            return $p->jadwal && self::isTugasAkhirTitle($p->jadwal->judul_modul);
        });
        $autoTaScore = ($taPresensi && $taPresensi->penilaian) ? $taPresensi->penilaian->nilai : 0;

        if ($penilaianAkhir) {
            $nilaiDosen = $penilaianAkhir->nilai_dosen ?? [];
            $nilaiLaporan = $penilaianAkhir->nilai_laporan ?? 0;
            $nilaiTugasAkhir = (! empty($penilaianAkhir->nilai_tugas_akhir) && $penilaianAkhir->nilai_tugas_akhir > 0)
                ? $penilaianAkhir->nilai_tugas_akhir
                : $autoTaScore;
            $isGugur = (bool) ($penilaianAkhir->is_gugur ?? false);
            $alasanGugur = $penilaianAkhir->alasan_gugur ?? null;

            $calculated = self::calculateGrades(
                $pendaftaran,
                $nilaiDosen,
                $nilaiLaporan,
                $nilaiTugasAkhir,
                $isGugur,
                $alasanGugur,
                $schedules
            );

            // Compare derived fields: if any differ from DB, perform silent self-healing update
            $needsUpdate = false;
            $checkFields = [
                'total_praktikum',
                'total_asistensi',
                'total_praktikum_asistensi',
                'total_dosen',
                'nilai_akhir',
                'nilai_huruf',
                'status_kelulusan',
                'nilai_tugas_akhir',
            ];
            foreach ($checkFields as $field) {
                if ($penilaianAkhir->{$field} != $calculated[$field]) {
                    $needsUpdate = true;
                    break;
                }
            }

            if ($needsUpdate) {
                $penilaianAkhir->update($calculated);
            }

            return [
                'data' => array_merge($penilaianAkhir->toArray(), $calculated),
                'is_db' => true,
            ];
        }

        $calculated = self::calculateGrades(
            $pendaftaran,
            [],
            0,
            $autoTaScore,
            false,
            null,
            $schedules
        );

        return [
            'data' => $calculated,
            'is_db' => false,
        ];
    }
}
