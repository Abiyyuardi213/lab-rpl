<?php

namespace Tests\Feature;

use App\Exports\PenilaianAkhirExport;
use App\Exports\PerKelasTemplateSheet;
use App\Imports\NilaiSheetImport;
use App\Models\Aslab;
use App\Models\JadwalPraktikum;
use App\Models\PendaftaranPraktikum;
use App\Models\PenilaianAkhir;
use App\Models\PenilaianPraktikum;
use App\Models\Praktikan;
use App\Models\Praktikum;
use App\Models\Presensi;
use App\Models\Role;
use App\Models\SesiPraktikum;
use App\Models\TugasAsistensi;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class PenilaianAkhirDynamicPertemuanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $this->createMinimalSchema();
    }

    private function createMinimalSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('role_id')->nullable();
            $table->string('username')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('plain_password')->nullable();
            $table->string('profile_picture')->nullable();
            $table->boolean('status')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('aslabs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id');
            $table->string('npm')->nullable();
            $table->string('jabatan')->nullable();
            $table->timestamps();
        });

        Schema::create('praktikans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id');
            $table->string('npm')->nullable();
            $table->string('nama')->nullable();
            $table->string('nomor_telepon')->nullable();
            $table->string('status')->default('aktif');
            $table->timestamps();
        });

        Schema::create('praktikums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kode_praktikum')->unique();
            $table->string('nama_praktikum');
            $table->json('daftar_dosen')->nullable();
            $table->json('daftar_kelas_mk')->nullable();
            $table->string('periode_praktikum');
            $table->integer('kuota_praktikan')->default(50);
            $table->integer('jumlah_modul')->default(0);
            $table->boolean('ada_tugas_akhir')->default(false);
            $table->string('status_praktikum')->default('on_progress');
            $table->string('nomor_surat_prefix')->nullable();
            $table->string('bg_sertifikat_template')->nullable();
            $table->timestamps();
        });

        Schema::create('aslab_praktikums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('praktikum_id');
            $table->foreignUuid('aslab_id');
            $table->integer('kuota')->default(0);
            $table->timestamps();
        });

        Schema::create('sesi_praktikums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('praktikum_id');
            $table->string('nama_sesi');
            $table->string('hari');
            $table->string('jam_mulai');
            $table->string('jam_selesai');
            $table->integer('kuota')->default(30);
            $table->timestamps();
        });

        Schema::create('pendaftaran_praktikums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('praktikan_id');
            $table->foreignUuid('praktikum_id');
            $table->foreignUuid('sesi_id')->nullable();
            $table->foreignUuid('aslab_id')->nullable();
            $table->string('no_hp')->nullable();
            $table->string('dosen_pengampu')->nullable();
            $table->string('kelas')->nullable();
            $table->string('asal_kelas_mata_kuliah')->nullable();
            $table->string('status_lembar_kuning')->default('verified');
            $table->string('status_berkas')->default('verified');
            $table->string('status')->default('verified');
            $table->boolean('is_mengulang')->default(false);
            $table->boolean('is_google_form')->default(false);
            $table->timestamps();
        });

        Schema::create('jadwal_praktikums', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('praktikum_id');
            $table->foreignUuid('sesi_id')->nullable();
            $table->string('judul_modul');
            $table->date('tanggal');
            $table->string('waktu_mulai');
            $table->string('waktu_selesai');
            $table->string('ruangan')->nullable();
            $table->string('token')->nullable();
            $table->boolean('is_susulan')->default(false);
            $table->timestamps();
        });

        Schema::create('presensis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('jadwal_id');
            $table->foreignUuid('pendaftaran_id');
            $table->timestamp('jam_masuk')->nullable();
            $table->string('status');
            $table->boolean('is_susulan')->default(false);
            $table->timestamps();
        });

        Schema::create('penilaian_praktikums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('presensi_id');
            $table->foreignUuid('aslab_id')->nullable();
            $table->integer('nilai');
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('tugas_asistensis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('pendaftaran_id');
            $table->foreignUuid('aslab_id')->nullable();
            $table->string('judul');
            $table->text('deskripsi')->nullable();
            $table->string('file_tugas')->nullable();
            $table->timestamp('due_date')->nullable();
            $table->string('status')->default('pending');
            $table->string('file_mahasiswa')->nullable();
            $table->integer('nilai')->nullable();
            $table->text('catatan_aslab')->nullable();
            $table->timestamps();
        });

        Schema::create('penilaian_akhirs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('pendaftaran_id')->unique();
            $table->json('nilai_dosen')->nullable();
            $table->integer('nilai_laporan')->nullable();
            $table->integer('nilai_tugas_akhir')->nullable();
            $table->decimal('total_praktikum', 5, 2)->nullable();
            $table->decimal('total_asistensi', 5, 2)->nullable();
            $table->decimal('total_praktikum_asistensi', 5, 2)->nullable();
            $table->decimal('total_dosen', 5, 2)->nullable();
            $table->decimal('nilai_akhir', 5, 2)->nullable();
            $table->string('nilai_huruf', 3)->nullable();
            $table->string('status_kelulusan', 20)->nullable();
            $table->boolean('is_gugur')->default(false);
            $table->text('alasan_gugur')->nullable();
            $table->timestamps();
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->nullable();
            $table->string('activity');
            $table->text('description')->nullable();
            $table->json('data')->nullable();
            $table->string('role')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });

        Schema::create('dosens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('nama');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    private function seedPraktikumWithMeetings(int $jumlahModul, int $totalMeetings, bool $withSecondSession = false): array
    {
        $adminRole = Role::create(['name' => 'Admin']);
        $admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'username' => 'admin_'.Str::random(6),
        ]);

        $aslabRole = Role::create(['name' => 'Aslab']);
        $aslabUser = User::factory()->create([
            'role_id' => $aslabRole->id,
            'username' => 'aslab_'.Str::random(6),
            'name' => 'Aslab Tester',
        ]);
        $aslab = Aslab::create(['user_id' => $aslabUser->id, 'npm' => '06.2022.1.00001']);

        $praktikum = Praktikum::create([
            'kode_praktikum' => 'PRK-'.strtoupper(Str::random(5)),
            'nama_praktikum' => 'Pemrograman Terstruktur',
            'periode_praktikum' => '2026/2027 Ganjil',
            'kuota_praktikan' => 50,
            'jumlah_modul' => $jumlahModul,
            'ada_tugas_akhir' => false,
            'status_praktikum' => 'on_progress',
            'daftar_dosen' => ['Dosen A'],
            'daftar_kelas_mk' => ['P'],
        ]);

        $sesi1 = SesiPraktikum::create([
            'praktikum_id' => $praktikum->id,
            'nama_sesi' => 'Sesi Pagi',
            'hari' => 'Senin',
            'jam_mulai' => '08:00',
            'jam_selesai' => '10:00',
        ]);

        $sesi2 = $withSecondSession ? SesiPraktikum::create([
            'praktikum_id' => $praktikum->id,
            'nama_sesi' => 'Sesi Siang',
            'hari' => 'Selasa',
            'jam_mulai' => '13:00',
            'jam_selesai' => '15:00',
        ]) : null;

        $praktikanRole = Role::create(['name' => 'Praktikan']);
        $studentUser = User::factory()->create([
            'role_id' => $praktikanRole->id,
            'username' => 'mhs_'.Str::random(6),
            'name' => 'Budi Santoso',
        ]);
        $praktikan = Praktikan::create([
            'user_id' => $studentUser->id,
            'npm' => '06.2025.1.07777',
            'nama' => 'Budi Santoso',
        ]);

        $pendaftaran = PendaftaranPraktikum::create([
            'praktikan_id' => $praktikan->id,
            'praktikum_id' => $praktikum->id,
            'sesi_id' => $sesi1->id,
            'aslab_id' => $aslab->id,
            'dosen_pengampu' => 'Dosen A',
            'asal_kelas_mata_kuliah' => 'P',
            'status' => 'verified',
        ]);

        $jadwals = [];
        for ($i = 1; $i <= $totalMeetings; $i++) {
            $date = now()->subDays(20 - $i)->toDateString();
            $jadwals[$i] = JadwalPraktikum::create([
                'praktikum_id' => $praktikum->id,
                'sesi_id' => $sesi1->id,
                'judul_modul' => "Pertemuan {$i}",
                'tanggal' => $date,
                'waktu_mulai' => '08:00',
                'waktu_selesai' => '10:00',
                'ruangan' => 'Lab RPL',
                'is_susulan' => false,
            ]);

            if ($sesi2) {
                JadwalPraktikum::create([
                    'praktikum_id' => $praktikum->id,
                    'sesi_id' => $sesi2->id,
                    'judul_modul' => "pertemuan {$i} ",
                    'tanggal' => $date,
                    'waktu_mulai' => '13:00',
                    'waktu_selesai' => '15:00',
                    'ruangan' => 'Lab RPL',
                    'is_susulan' => false,
                ]);
            }
        }

        return compact('admin', 'aslab', 'praktikum', 'sesi1', 'sesi2', 'pendaftaran', 'jadwals');
    }

    public function test_resolves_dynamic_meetings_across_sessions_and_preserves_legacy_modul_and_susulan_scores(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 4, totalMeetings: 6, withSecondSession: true);
        /** @var Praktikum $praktikum */
        $praktikum = $ctx['praktikum'];
        /** @var PendaftaranPraktikum $pendaftaran */
        $pendaftaran = $ctx['pendaftaran'];
        $jadwals = $ctx['jadwals'];
        $aslab = $ctx['aslab'];

        // Add a susulan schedule for Pertemuan 2 and a Tugas Akhir schedule (must NOT expand meeting count past 6)
        $susulan2 = JadwalPraktikum::create([
            'praktikum_id' => $praktikum->id,
            'sesi_id' => null,
            'judul_modul' => 'Pertemuan 2',
            'tanggal' => now()->subDays(10)->toDateString(),
            'waktu_mulai' => '15:00',
            'waktu_selesai' => '17:00',
            'ruangan' => 'Lab RPL',
            'is_susulan' => true,
        ]);

        JadwalPraktikum::create([
            'praktikum_id' => $praktikum->id,
            'sesi_id' => $ctx['sesi1']->id,
            'judul_modul' => 'Tugas Akhir',
            'tanggal' => now()->subDays(1)->toDateString(),
            'waktu_mulai' => '08:00',
            'waktu_selesai' => '10:00',
            'ruangan' => 'Lab RPL',
        ]);

        // Pertemuan 1 practical score = 90
        $p1 = Presensi::create([
            'jadwal_id' => $jadwals[1]->id,
            'pendaftaran_id' => $pendaftaran->id,
            'status' => 'hadir',
        ]);
        PenilaianPraktikum::create(['presensi_id' => $p1->id, 'aslab_id' => $aslab->id, 'nilai' => 90]);

        // Pertemuan 2 regular = alfa (no grade), susulan = hadir with score 78
        Presensi::create([
            'jadwal_id' => $jadwals[2]->id,
            'pendaftaran_id' => $pendaftaran->id,
            'status' => 'alfa',
        ]);
        $p2Susulan = Presensi::create([
            'jadwal_id' => $susulan2->id,
            'pendaftaran_id' => $pendaftaran->id,
            'status' => 'hadir',
            'is_susulan' => true,
        ]);
        PenilaianPraktikum::create(['presensi_id' => $p2Susulan->id, 'aslab_id' => $aslab->id, 'nilai' => 78]);

        // Legacy asistensi scores entered by aslab as "Modul 1" & "Modul 2", plus new "Pertemuan 6"
        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Modul 1',
            'nilai' => 84,
            'status' => 'reviewed',
        ]);
        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Modul 2',
            'nilai' => 72,
            'status' => 'reviewed',
        ]);
        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Pertemuan 6',
            'nilai' => 96,
            'status' => 'reviewed',
        ]);

        // Existing PenilaianAkhir with 6 lecturer scores (persisted previously)
        PenilaianAkhir::create([
            'pendaftaran_id' => $pendaftaran->id,
            'nilai_dosen' => [1 => 80, 2 => 80, 3 => 80, 4 => 80, 5 => 80, 6 => 80],
            'nilai_laporan' => 90,
            'nilai_tugas_akhir' => 88,
            'total_praktikum' => 0,
            'total_asistensi' => 0,
            'total_praktikum_asistensi' => 0,
            'total_dosen' => 0,
            'nilai_akhir' => 0,
            'nilai_huruf' => 'E',
            'status_kelulusan' => 'TIDAK LULUS',
        ]);

        $slots = PenilaianAkhir::resolveMeetingSlots($praktikum);
        $this->assertCount(6, $slots);

        $scores = PenilaianAkhir::extractSlotScores($pendaftaran->fresh(['presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis']), $slots);
        $this->assertSame(90, $scores['prak'][1]);
        $this->assertSame(78, $scores['prak'][2]);
        $this->assertSame(84, $scores['ast'][1]);
        $this->assertSame(72, $scores['ast'][2]);
        $this->assertSame(96, $scores['ast'][6]);

        $sync = PenilaianAkhir::syncRegistration($pendaftaran->fresh());
        $data = $sync['data'];

        // total_praktikum = (90 + 78 + 0 + 0 + 0 + 0 + 88 [TA]) / (6 + 1) = 256 / 7 = 36.57
        $this->assertEquals(36.57, $data['total_praktikum']);
        // total_asistensi = (84 + 72 + 0 + 0 + 0 + 96) / 6 = 252 / 6 = 42.00
        $this->assertEquals(42.00, $data['total_asistensi']);
        // total_dosen = 480 / 6 = 80.00 (preserved!)
        $this->assertEquals(80.00, $data['total_dosen']);
        $this->assertSame([1 => 80, 2 => 80, 3 => 80, 4 => 80, 5 => 80, 6 => 80], $data['nilai_dosen']);
    }

    public function test_divides_by_actual_meetings_when_fewer_than_jumlah_modul(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 5, totalMeetings: 3);
        $pendaftaran = $ctx['pendaftaran'];
        $jadwals = $ctx['jadwals'];
        $aslab = $ctx['aslab'];

        foreach ([1 => 90, 2 => 80, 3 => 70] as $i => $nilai) {
            $pres = Presensi::create(['jadwal_id' => $jadwals[$i]->id, 'pendaftaran_id' => $pendaftaran->id, 'status' => 'hadir']);
            PenilaianPraktikum::create(['presensi_id' => $pres->id, 'aslab_id' => $aslab->id, 'nilai' => $nilai]);
        }

        $calculated = PenilaianAkhir::calculateGrades(
            $pendaftaran->fresh(),
            [1 => 80, 2 => 90, 3 => 100],
            80,
            0
        );

        // (90+80+70)/3 = 80.00 ; (80+90+100)/3 = 90.00
        $this->assertEquals(80.00, $calculated['total_praktikum']);
        $this->assertEquals(90.00, $calculated['total_dosen']);
        $this->assertCount(3, $calculated['nilai_dosen']);
    }

    public function test_modul_1_does_not_falsely_match_modul_10(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 4, totalMeetings: 10);
        $pendaftaran = $ctx['pendaftaran'];
        $aslab = $ctx['aslab'];

        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Modul 10',
            'nilai' => 95,
            'status' => 'reviewed',
        ]);

        $slots = PenilaianAkhir::resolveMeetingSlots($ctx['praktikum']);
        $scores = PenilaianAkhir::extractSlotScores($pendaftaran->fresh(['tugasAsistensis']), $slots);

        $this->assertSame(0, $scores['ast'][1]);
        $this->assertSame(95, $scores['ast'][10]);
    }

    public function test_admin_can_view_and_override_beyond_jumlah_modul_without_losing_legacy_scores(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 3, totalMeetings: 5);
        $admin = $ctx['admin'];
        $praktikum = $ctx['praktikum'];
        $pendaftaran = $ctx['pendaftaran'];
        $aslab = $ctx['aslab'];

        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Modul 1',
            'nilai' => 88,
            'status' => 'reviewed',
        ]);

        $viewRes = $this->actingAs($admin)->get("/administrator/penilaian-akhir/praktikum/{$praktikum->id}");
        $viewRes->assertOk();
        $viewRes->assertSee('5 Pertemuan');
        $viewRes->assertSee('P5 Prak');
        $viewRes->assertSee('P5 Dos');

        // Override pertemuan 4 and 5 (greater than jumlah_modul=3)
        $putRes = $this->actingAs($admin)->put("/administrator/penilaian-akhir/{$pendaftaran->id}", [
            'nilai_praktikum' => [1 => 80, 2 => 80, 3 => 80, 4 => 90, 5 => 95],
            'nilai_asistensi' => [1 => 88, 2 => 80, 3 => 80, 4 => 85, 5 => 92],
            'nilai_dosen' => [1 => 75, 2 => 75, 3 => 75, 4 => 85, 5 => 90],
            'nilai_laporan' => 85,
        ]);

        $putRes->assertSessionHasNoErrors();

        $record = PenilaianAkhir::where('pendaftaran_id', $pendaftaran->id)->firstOrFail();
        // (80+80+80+90+95)/5 = 85.00
        $this->assertEquals(85.00, $record->total_praktikum);
        // (88+80+80+85+92)/5 = 85.00
        $this->assertEquals(85.00, $record->total_asistensi);
        // (75+75+75+85+90)/5 = 80.00
        $this->assertEquals(80.00, $record->total_dosen);
        $this->assertCount(5, $record->nilai_dosen);

        // Existing "Modul 1" record should have been updated in place, not duplicated
        $this->assertSame(1, TugasAsistensi::where('pendaftaran_id', $pendaftaran->id)->where('judul', 'Modul 1')->count());
    }

    public function test_excel_export_template_and_import_support_dynamic_pertemuan_and_legacy_modul(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 3, totalMeetings: 5);
        $praktikum = $ctx['praktikum'];
        $pendaftaran = $ctx['pendaftaran'];
        $aslab = $ctx['aslab'];

        TugasAsistensi::create([
            'pendaftaran_id' => $pendaftaran->id,
            'aslab_id' => $aslab->id,
            'judul' => 'Modul 1',
            'nilai' => 87,
            'status' => 'reviewed',
        ]);

        // Template headings should have 5 pertemuan columns
        $sheet = new PerKelasTemplateSheet($praktikum, collect([$pendaftaran]), 'P', ['Dosen A']);
        $templateHeadings = $sheet->headings();
        $this->assertCount(7, $templateHeadings); // NPM, Nama + 5 Pertemuan

        // Export headings & mapped row should have 5 pertemuan blocks & preserve Modul 1 score in P1 Ast
        $sync = PenilaianAkhir::syncRegistration($pendaftaran->fresh());
        $export = new PenilaianAkhirExport($praktikum, [
            ['pendaftaran' => $pendaftaran->fresh(['praktikan.user', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis']), 'grades' => $sync['data']],
        ]);
        $exportHeadings = $export->headings();
        $this->assertContains('P5 Dos', $exportHeadings);
        $mapped = $export->map(['pendaftaran' => $pendaftaran->fresh(['praktikan.user', 'presensis.jadwal', 'presensis.penilaian', 'tugasAsistensis']), 'grades' => $sync['data']]);
        // Index 0=NPM, 1=Nama, 2=P1 Prak, 3=P1 Ast
        $this->assertSame(87, $mapped[3]);

        // Import using Pertemuan headers + partial blank cell preserving existing nilai_dosen[2]
        PenilaianAkhir::create([
            'pendaftaran_id' => $pendaftaran->id,
            'nilai_dosen' => [1 => 60, 2 => 77, 3 => 60, 4 => 60, 5 => 60],
            'nilai_laporan' => 80,
        ]);

        $import = new NilaiSheetImport($praktikum->id);
        $import->collection(new Collection([
            new Collection(['Info Praktikum']),
            new Collection(['NPM', 'Nama', 'Nilai Dosen Pertemuan 1', 'Nilai Dosen Pertemuan 2', 'Nilai Dosen Pertemuan 3', 'Nilai Dosen Pertemuan 4', 'Nilai Dosen Pertemuan 5']),
            new Collection(['06.2025.1.07777', 'Budi Santoso', 85, null, 90, 88, 92]),
        ]));

        $updated = PenilaianAkhir::where('pendaftaran_id', $pendaftaran->id)->firstOrFail();
        $this->assertSame([1 => 85, 2 => 77, 3 => 90, 4 => 88, 5 => 92], $updated->nilai_dosen);
    }

    private function createExcelUpload(array $sheetsData, string $filename = 'rekap-dosen.xlsx'): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        foreach ($sheetsData as $sheetName => $rows) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($sheetName);
            $sheet->fromArray($rows, null, 'A1');
        }

        $tmpPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test_'.Str::random(8).'_'.$filename;
        $writer = new Xlsx($spreadsheet);
        $writer->save($tmpPath);

        return new UploadedFile(
            $tmpPath,
            $filename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );
    }

    public function test_import_preview_stages_changes_without_mutating_database_until_confirmed(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 3, totalMeetings: 4);
        $admin = $ctx['admin'];
        $praktikum = $ctx['praktikum'];
        $pendaftaran = $ctx['pendaftaran'];

        PenilaianAkhir::create([
            'pendaftaran_id' => $pendaftaran->id,
            'nilai_dosen' => [1 => 60, 2 => 60, 3 => 60, 4 => 60],
            'nilai_laporan' => 80,
        ]);

        $file = $this->createExcelUpload([
            'Kelas P' => [
                ['Info Praktikum'],
                ['NPM', 'Nama', 'Nilai Dosen Pertemuan 1', 'Nilai Dosen Pertemuan 2', 'Nilai Dosen Pertemuan 3', 'Nilai Dosen Pertemuan 4'],
                ['06.2025.1.07777', 'Budi Santoso', 90, 85, 88, 92],
                ['06.2025.1.99999', 'Mahasiswa Asing', 75, 75, 75, 75],
                ['06.2025.1.07777', 'Budi Santoso', 120, 80, 80, 80], // out of range score
            ],
        ]);

        $previewRes = $this->actingAs($admin)->post("/administrator/penilaian-akhir/praktikum/{$praktikum->id}/import/preview", [
            'file_excel' => $file,
        ]);

        $previewRes->assertRedirect("/administrator/penilaian-akhir/praktikum/{$praktikum->id}");
        $previewRes->assertSessionHas("penilaian_akhir_import_{$praktikum->id}");

        // Database MUST NOT be mutated during preview
        $unchanged = PenilaianAkhir::where('pendaftaran_id', $pendaftaran->id)->firstOrFail();
        $this->assertSame([1 => 60, 2 => 60, 3 => 60, 4 => 60], $unchanged->nilai_dosen);

        // Visiting showPraktikum renders preview summary, valid row, and invalid rows
        $pageRes = $this->actingAs($admin)->get("/administrator/penilaian-akhir/praktikum/{$praktikum->id}");
        $pageRes->assertOk();
        $pageRes->assertSee('Review Import Nilai Dosen');
        $pageRes->assertSee('06.2025.1.99999');
        $pageRes->assertSee('NPM tidak terdaftar');

        // Confirm saves only valid rows and clears session
        $confirmRes = $this->actingAs($admin)->post("/administrator/penilaian-akhir/praktikum/{$praktikum->id}/import/confirm");
        $confirmRes->assertRedirect("/administrator/penilaian-akhir/praktikum/{$praktikum->id}");
        $confirmRes->assertSessionMissing("penilaian_akhir_import_{$praktikum->id}");

        $updated = PenilaianAkhir::where('pendaftaran_id', $pendaftaran->id)->firstOrFail();
        $this->assertSame([1 => 90, 2 => 85, 3 => 88, 4 => 92], $updated->nilai_dosen);
    }

    public function test_import_cancel_clears_staged_preview_without_saving(): void
    {
        $ctx = $this->seedPraktikumWithMeetings(jumlahModul: 2, totalMeetings: 3);
        $admin = $ctx['admin'];
        $praktikum = $ctx['praktikum'];
        $pendaftaran = $ctx['pendaftaran'];

        $file = $this->createExcelUpload([
            'NILAI' => [
                ['NPM', 'Nama', 'Nilai Dosen Pertemuan 1', 'Nilai Dosen Pertemuan 2', 'Nilai Dosen Pertemuan 3'],
                ['06.2025.1.07777', 'Budi Santoso', 85, 85, 85],
            ],
        ]);

        $this->actingAs($admin)->post("/administrator/penilaian-akhir/praktikum/{$praktikum->id}/import/preview", [
            'file_excel' => $file,
        ])->assertSessionHas("penilaian_akhir_import_{$praktikum->id}");

        $cancelRes = $this->actingAs($admin)->post("/administrator/penilaian-akhir/praktikum/{$praktikum->id}/import/cancel");
        $cancelRes->assertRedirect("/administrator/penilaian-akhir/praktikum/{$praktikum->id}");
        $cancelRes->assertSessionMissing("penilaian_akhir_import_{$praktikum->id}");

        $this->assertNull(PenilaianAkhir::where('pendaftaran_id', $pendaftaran->id)->first());
    }
}
