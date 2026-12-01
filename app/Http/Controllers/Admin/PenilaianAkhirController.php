<?php

namespace App\Http\Controllers\Admin;

use App\Exports\PenilaianAkhirExport;
use App\Exports\PenilaianAkhirTemplate;
use App\Http\Controllers\Controller;
use App\Imports\PenilaianAkhirImport;
use App\Models\Aslab;
use App\Models\PendaftaranPraktikum;
use App\Models\PenilaianAkhir;
use App\Models\PenilaianPraktikum;
use App\Models\Praktikum;
use App\Models\Presensi;
use App\Models\TugasAsistensi;
use App\Traits\HasActivityLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class PenilaianAkhirController extends Controller
{
    use HasActivityLog;

    /**
     * Display a listing of the practical courses.
     */
    public function index()
    {
        $praktikums = Praktikum::withCount(['pendaftarans' => function ($q) {
            $q->where('status', 'verified');
        }])->get();

        return view('admin.penilaian_akhir.index', compact('praktikums'));
    }

    /**
     * Show the final grades for a specific practical course.
     */
    public function showPraktikum(Request $request, $praktikum_id)
    {
        $praktikum = Praktikum::with('aslabs.user')->findOrFail($praktikum_id);

        $schedules = $praktikum->jadwals()
            ->orderBy('tanggal', 'asc')
            ->orderBy('waktu_mulai', 'asc')
            ->get();

        $search = trim((string) $request->query('search', ''));
        $aslabFilter = $request->query('aslab_id', '');
        $dosenFilter = $request->query('dosen_pengampu', '');

        $query = PendaftaranPraktikum::with([
            'praktikan.user',
            'aslab.user',
            'penilaianAkhir',
            'presensis.jadwal',
            'presensis.penilaian',
            'tugasAsistensis',
        ])
            ->where('praktikum_id', $praktikum_id)
            ->where('status', 'verified');

        // Apply Search Filter (NPM, Name, or Dosen Pembimbing)
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('praktikan', function ($pq) use ($search) {
                    $pq->where('npm', 'like', '%'.$search.'%')
                        ->orWhereHas('user', function ($u) use ($search) {
                            $u->where('name', 'like', '%'.$search.'%');
                        });
                })->orWhere('dosen_pengampu', 'like', '%'.$search.'%');
            });
        }

        // Apply Aslab Filter
        if ($aslabFilter !== '') {
            if ($aslabFilter === 'none') {
                $query->whereNull('aslab_id');
            } else {
                $query->where('aslab_id', $aslabFilter);
            }
        }

        // Apply Dosen Pembimbing Filter
        if ($dosenFilter !== '') {
            if ($dosenFilter === 'none') {
                $query->where(function ($q) {
                    $q->whereNull('dosen_pengampu')->orWhere('dosen_pengampu', '');
                });
            } else {
                $query->where('dosen_pengampu', $dosenFilter);
            }
        }

        $pendaftarans = $query->get();

        // Get aslabs for filter dropdown
        $aslabs = $praktikum->aslabs;
        if ($aslabs->isEmpty()) {
            $aslabs = Aslab::with('user')->get();
        }

        // Get dosens for filter dropdown
        $dosensList = PendaftaranPraktikum::where('praktikum_id', $praktikum_id)
            ->whereNotNull('dosen_pengampu')
            ->where('dosen_pengampu', '!=', '')
            ->distinct()
            ->pluck('dosen_pengampu')
            ->toArray();

        if (! empty($praktikum->daftar_dosen) && is_array($praktikum->daftar_dosen)) {
            $dosensList = array_values(array_unique(array_merge($praktikum->daftar_dosen, $dosensList)));
        }

        if (empty($dosensList)) {
            $dosensList = \App\Models\Dosen::active()->pluck('nama')->toArray();
        }
        sort($dosensList);

        $meetingSlots = PenilaianAkhir::resolveMeetingSlots($praktikum, $schedules);

        $grades = [];
        foreach ($pendaftarans as $pendaftaran) {
            $slotScores = PenilaianAkhir::extractSlotScores($pendaftaran, $meetingSlots);
            $syncResult = PenilaianAkhir::syncRegistration($pendaftaran, $schedules);

            $grades[] = [
                'pendaftaran' => $pendaftaran,
                'grades' => $syncResult['data'],
                'is_db' => $syncResult['is_db'],
                'prak_scores' => $slotScores['prak'],
                'ast_scores' => $slotScores['ast'],
            ];
        }

        // Sort by user name alphabetically
        usort($grades, function ($a, $b) {
            $nameA = $a['pendaftaran']->praktikan->user->name ?? '';
            $nameB = $b['pendaftaran']->praktikan->user->name ?? '';

            return strcasecmp($nameA, $nameB);
        });

        $importPreview = session("penilaian_akhir_import_{$praktikum_id}");

        return view('admin.penilaian_akhir.show_praktikum', compact('praktikum', 'grades', 'aslabs', 'dosensList', 'meetingSlots', 'importPreview'));
    }

    /**
     * Parse an uploaded Excel file and stage preview data in session without saving yet.
     */
    public function previewImport(Request $request, $praktikum_id)
    {
        $request->validate([
            'file_excel' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        $praktikum = Praktikum::findOrFail($praktikum_id);
        $preview = PenilaianAkhirImport::buildPreview($praktikum->id, $request->file('file_excel')->getRealPath());

        if (empty($preview['nilai_rows']) && empty($preview['gugur_rows'])) {
            return redirect()
                ->route('admin.penilaian-akhir.praktikum', $praktikum_id)
                ->with('error', 'File Excel tidak berisi baris data yang dapat dibaca.');
        }

        session(["penilaian_akhir_import_{$praktikum_id}" => $preview]);

        return redirect()->route('admin.penilaian-akhir.praktikum', $praktikum_id);
    }

    /**
     * Persist validated preview rows from session into PenilaianAkhir.
     */
    public function confirmImport($praktikum_id)
    {
        $praktikum = Praktikum::findOrFail($praktikum_id);
        $sessionKey = "penilaian_akhir_import_{$praktikum_id}";
        $preview = session($sessionKey);

        if (! $preview || ($preview['valid_count'] ?? 0) === 0) {
            return redirect()
                ->route('admin.penilaian-akhir.praktikum', $praktikum_id)
                ->with('error', 'Tidak ada data valid untuk disimpan. Silakan unggah dan preview file terlebih dahulu.');
        }

        $validIds = PendaftaranPraktikum::where('praktikum_id', $praktikum_id)
            ->where('status', 'verified')
            ->pluck('id')
            ->flip();

        $savedCount = 0;

        DB::transaction(function () use ($preview, $validIds, &$savedCount) {
            foreach ($preview['nilai_rows'] ?? [] as $item) {
                if (! ($item['is_valid'] ?? false) || empty($item['pendaftaran_id']) || ! $validIds->has($item['pendaftaran_id'])) {
                    continue;
                }

                PenilaianAkhir::updateOrCreate(
                    ['pendaftaran_id' => $item['pendaftaran_id']],
                    $item['payload']
                );
                $savedCount++;
            }

            foreach ($preview['gugur_rows'] ?? [] as $item) {
                if (! ($item['is_valid'] ?? false) || empty($item['pendaftaran_id']) || ! $validIds->has($item['pendaftaran_id'])) {
                    continue;
                }

                $existing = PenilaianAkhir::where('pendaftaran_id', $item['pendaftaran_id'])->first();
                $payload = $item['payload'];
                if ($existing && ! empty($existing->nilai_dosen)) {
                    $pendaftaran = PendaftaranPraktikum::with(['praktikum', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis'])
                        ->find($item['pendaftaran_id']);
                    if ($pendaftaran) {
                        $payload = PenilaianAkhir::calculateGrades(
                            $pendaftaran,
                            $existing->nilai_dosen,
                            $existing->nilai_laporan ?? 0,
                            $existing->nilai_tugas_akhir ?? 0,
                            true,
                            $item['alasan'] ?? ''
                        );
                    }
                }

                PenilaianAkhir::updateOrCreate(
                    ['pendaftaran_id' => $item['pendaftaran_id']],
                    $payload
                );
                $savedCount++;
            }
        });

        session()->forget($sessionKey);

        $this->logActivity(
            'Import Penilaian Akhir',
            'Admin mengimport nilai akhir praktikum (via preview): '.$praktikum->nama_praktikum,
            ['praktikum_id' => $praktikum_id, 'saved_count' => $savedCount]
        );

        return redirect()
            ->route('admin.penilaian-akhir.praktikum', $praktikum_id)
            ->with('success', "Berhasil menyimpan {$savedCount} data nilai dari template.");
    }

    /**
     * Cancel and clear staged import preview from session.
     */
    public function cancelImport($praktikum_id)
    {
        session()->forget("penilaian_akhir_import_{$praktikum_id}");

        return redirect()
            ->route('admin.penilaian-akhir.praktikum', $praktikum_id)
            ->with('info', 'Preview import nilai dosen dibatalkan.');
    }

    /**
     * Import final grades from an uploaded Excel file.
     */
    public function import(Request $request, $praktikum_id)
    {
        $request->validate([
            'file_excel' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        $praktikum = Praktikum::findOrFail($praktikum_id);

        Excel::import(new PenilaianAkhirImport($praktikum_id, $request->file('file_excel')), $request->file('file_excel'));

        $this->logActivity(
            'Import Penilaian Akhir',
            'Admin mengimport nilai akhir praktikum: '.$praktikum->nama_praktikum,
            ['praktikum_id' => $praktikum_id]
        );

        return back()->with('success', 'Nilai akhir praktikan berhasil diimport.');
    }

    /**
     * Download import template for final grades.
     */
    public function downloadTemplate($praktikum_id)
    {
        $praktikum = Praktikum::findOrFail($praktikum_id);

        return Excel::download(
            new PenilaianAkhirTemplate($praktikum),
            'template-penilaian-akhir-'.$praktikum->kode_praktikum.'.xlsx'
        );
    }

    /**
     * Export final grades matrix to Excel.
     */
    public function export(Request $request, $praktikum_id)
    {
        $praktikum = Praktikum::findOrFail($praktikum_id);

        $search = trim((string) $request->query('search', ''));
        $aslabFilter = $request->query('aslab_id', '');
        $dosenFilter = $request->query('dosen_pengampu', '');

        $schedules = $praktikum->jadwals()
            ->orderBy('tanggal', 'asc')
            ->orderBy('waktu_mulai', 'asc')
            ->get();
        $meetingSlots = PenilaianAkhir::resolveMeetingSlots($praktikum, $schedules);

        $query = PendaftaranPraktikum::with(['praktikan.user', 'aslab.user', 'penilaianAkhir', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis'])
            ->where('praktikum_id', $praktikum_id)
            ->where('status', 'verified');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('praktikan', function ($pq) use ($search) {
                    $pq->where('npm', 'like', '%'.$search.'%')
                        ->orWhereHas('user', function ($u) use ($search) {
                            $u->where('name', 'like', '%'.$search.'%');
                        });
                })->orWhere('dosen_pengampu', 'like', '%'.$search.'%');
            });
        }

        if ($aslabFilter !== '') {
            if ($aslabFilter === 'none') {
                $query->whereNull('aslab_id');
            } else {
                $query->where('aslab_id', $aslabFilter);
            }
        }

        if ($dosenFilter !== '') {
            if ($dosenFilter === 'none') {
                $query->where(function ($q) {
                    $q->whereNull('dosen_pengampu')->orWhere('dosen_pengampu', '');
                });
            } else {
                $query->where('dosen_pengampu', $dosenFilter);
            }
        }

        $pendaftarans = $query->get();

        $grades = [];
        foreach ($pendaftarans as $pendaftaran) {
            $syncResult = PenilaianAkhir::syncRegistration($pendaftaran, $schedules);

            $grades[] = [
                'pendaftaran' => $pendaftaran,
                'grades' => $syncResult['data'],
            ];
        }

        usort($grades, function ($a, $b) {
            $nameA = $a['pendaftaran']->praktikan->user->name ?? '';
            $nameB = $b['pendaftaran']->praktikan->user->name ?? '';

            return strcasecmp($nameA, $nameB);
        });

        $this->logActivity(
            'Export Penilaian Akhir',
            'Admin mengexport matriks penilaian akhir praktikum: '.$praktikum->nama_praktikum,
            ['praktikum_id' => $praktikum_id]
        );

        return Excel::download(
            new PenilaianAkhirExport($praktikum, $grades, $meetingSlots),
            'matriks-penilaian-akhir-'.$praktikum->kode_praktikum.'.xlsx'
        );
    }

    /**
     * Update/override the final grade for a specific student registration.
     */
    public function update(Request $request, $pendaftaran_id)
    {
        $request->validate([
            'nilai_praktikum' => 'nullable|array',
            'nilai_praktikum.*' => 'nullable|integer|between:0,100',
            'nilai_asistensi' => 'nullable|array',
            'nilai_asistensi.*' => 'nullable|integer|between:0,100',
            'nilai_dosen' => 'nullable|array',
            'nilai_dosen.*' => 'nullable|integer|between:0,100',
            'nilai_laporan' => 'nullable|integer|between:0,100',
            'nilai_tugas_akhir' => 'nullable|integer|between:0,100',
            'is_gugur' => 'nullable|boolean',
            'alasan_gugur' => 'nullable|string',
        ]);

        $pendaftaran = PendaftaranPraktikum::with(['praktikan.user', 'praktikum', 'tugasAsistensis'])->findOrFail($pendaftaran_id);
        $praktikum = $pendaftaran->praktikum;

        $schedules = $praktikum->jadwals()
            ->orderBy('tanggal', 'asc')
            ->orderBy('waktu_mulai', 'asc')
            ->get();

        $nilaiPraktikum = $request->input('nilai_praktikum', []);
        $nilaiAsistensi = $request->input('nilai_asistensi', []);
        $nilaiDosenInput = $request->input('nilai_dosen', []);
        $nilaiLaporan = $request->input('nilai_laporan', 0);
        $nilaiTugasAkhir = $request->input('nilai_tugas_akhir', 0);
        $isGugur = (bool) $request->input('is_gugur', false);
        $alasanGugur = $request->input('alasan_gugur');

        $meetingSlots = PenilaianAkhir::resolveMeetingSlots($praktikum, $schedules);
        $slotsByIndex = collect($meetingSlots)->keyBy('index');

        $nilaiDosen = [];
        foreach ($meetingSlots as $slot) {
            $nilaiDosen[$slot['index']] = PenilaianAkhir::resolveDosenScoreForSlot($nilaiDosenInput, $slot);
        }

        $aslabId = $pendaftaran->aslab_id ?? Aslab::first()?->id;

        // 1. Update Presensi & PenilaianPraktikum (Nilai Prak)
        foreach ($nilaiPraktikum as $slotIndex => $val) {
            $idx = (int) $slotIndex;
            $slot = $slotsByIndex->get($idx);
            if (! $slot) {
                continue;
            }

            $jadwalIds = $slot['jadwal_ids'] ?? [];
            $sched = null;

            if (! empty($jadwalIds)) {
                $candidates = $schedules->whereIn('id', $jadwalIds);
                $sched = ($pendaftaran->sesi_id
                    ? $candidates->first(fn ($s) => $s->sesi_id == $pendaftaran->sesi_id && ! $s->is_susulan)
                        ?? $candidates->first(fn ($s) => $s->sesi_id == $pendaftaran->sesi_id)
                    : null)
                    ?? $candidates->first(fn ($s) => ! $s->is_susulan)
                    ?? $candidates->first();
            }

            if ($sched) {
                $jamMasuk = ($sched->tanggal && $sched->waktu_mulai)
                    ? Carbon::parse($sched->tanggal.' '.$sched->waktu_mulai)
                    : now();

                $presensi = Presensi::firstOrCreate(
                    [
                        'pendaftaran_id' => $pendaftaran->id,
                        'jadwal_id' => $sched->id,
                    ],
                    [
                        'status' => 'hadir',
                        'jam_masuk' => $jamMasuk,
                    ]
                );

                PenilaianPraktikum::updateOrCreate(
                    ['presensi_id' => $presensi->id],
                    [
                        'aslab_id' => $aslabId,
                        'nilai' => (int) $val,
                    ]
                );
            }
        }

        // 2. Update TugasAsistensi (Nilai Ast)
        foreach ($nilaiAsistensi as $slotIndex => $val) {
            $idx = (int) $slotIndex;
            $slot = $slotsByIndex->get($idx);
            if (! $slot) {
                continue;
            }

            // Preserve existing legacy title (e.g. "Modul X") if present so scores aren't duplicated
            $existingTugas = PenilaianAkhir::findTugasForSlot($pendaftaran->tugasAsistensis, $slot);
            $judulPertemuan = $existingTugas ? $existingTugas->judul : $slot['label'];

            TugasAsistensi::updateOrCreate(
                [
                    'pendaftaran_id' => $pendaftaran->id,
                    'judul' => $judulPertemuan,
                ],
                [
                    'aslab_id' => $aslabId,
                    'nilai' => (int) $val,
                    'status' => 'reviewed',
                ]
            );
        }

        // 3. Sync Tugas Akhir to Presensi & PenilaianPraktikum if a TA schedule exists
        $taSched = $schedules->first(fn ($s) => PenilaianAkhir::isTugasAkhirTitle($s->judul_modul));
        if ($taSched && $nilaiTugasAkhir !== null) {
            $taJamMasuk = ($taSched->tanggal && $taSched->waktu_mulai)
                ? Carbon::parse($taSched->tanggal.' '.$taSched->waktu_mulai)
                : now();

            $presensiTA = Presensi::firstOrCreate(
                [
                    'pendaftaran_id' => $pendaftaran->id,
                    'jadwal_id' => $taSched->id,
                ],
                [
                    'status' => 'hadir',
                    'jam_masuk' => $taJamMasuk,
                ]
            );

            PenilaianPraktikum::updateOrCreate(
                ['presensi_id' => $presensiTA->id],
                [
                    'aslab_id' => $aslabId,
                    'nilai' => (int) $nilaiTugasAkhir,
                ]
            );
        }

        // Reset loaded relations so calculateGrades reads newly updated scores from DB
        $pendaftaran->unsetRelation('presensis');
        $pendaftaran->unsetRelation('tugasAsistensis');

        $calculated = PenilaianAkhir::calculateGrades(
            $pendaftaran,
            $nilaiDosen,
            $nilaiLaporan,
            $nilaiTugasAkhir,
            $isGugur,
            $alasanGugur,
            $schedules
        );

        $penilaianAkhir = PenilaianAkhir::updateOrCreate(
            ['pendaftaran_id' => $pendaftaran->id],
            $calculated
        );

        $this->logActivity(
            'Update Penilaian Akhir',
            'Admin memperbarui nilai akhir praktikan: '.($pendaftaran->praktikan->user->name ?? ''),
            ['penilaian_akhir_id' => $penilaianAkhir->id]
        );

        return back()->with('success', 'Nilai akhir praktikan berhasil diperbarui.');
    }

    /**
     * Reset/delete the overridden final grade for a specific student registration.
     */
    public function destroy($pendaftaran_id)
    {
        $pendaftaran = PendaftaranPraktikum::with('praktikan.user')->findOrFail($pendaftaran_id);

        PenilaianAkhir::where('pendaftaran_id', $pendaftaran_id)->delete();

        $this->logActivity(
            'Delete/Reset Penilaian Akhir',
            'Admin menghapus/reset override nilai akhir praktikan: '.($pendaftaran->praktikan->user->name ?? ''),
            ['pendaftaran_id' => $pendaftaran_id]
        );

        return back()->with('success', 'Nilai akhir praktikan berhasil dihapus dan di-reset.');
    }
}
