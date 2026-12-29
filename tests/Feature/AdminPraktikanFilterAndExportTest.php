<?php

namespace Tests\Feature;

use App\Exports\PraktikanExport;
use App\Models\PendaftaranPraktikum;
use App\Models\Praktikan;
use App\Models\Praktikum;
use App\Models\Role;
use App\Models\SesiPraktikum;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class AdminPraktikanFilterAndExportTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as traitBeginDatabaseTransaction;
    }

    protected $connectionsToTransact = ['mysql'];

    public function beginDatabaseTransaction()
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'lab_rpl',
        ]);

        $this->traitBeginDatabaseTransaction();
    }

    private function createAdminUser(): User
    {
        $role = Role::firstOrCreate(['name' => 'Admin']);
        $unique = uniqid();

        return User::factory()->create([
            'role_id' => $role->id,
            'username' => 'admin_'.$unique,
            'email' => 'admin_'.$unique.'@example.com',
            'name' => 'Admin Test '.$unique,
            'status' => true,
        ]);
    }

    private function createPraktikanUser(array $overrides = []): array
    {
        $role = Role::firstOrCreate(['name' => 'Praktikan']);
        $unique = rand(10000, 99999).'_'.substr(uniqid(), -4);
        $npm = $overrides['npm'] ?? '06.2024.1.'.rand(10000, 99999);

        $user = User::factory()->create([
            'role_id' => $role->id,
            'username' => $npm,
            'email' => 'praktikan_'.$unique.'@example.com',
            'name' => $overrides['name'] ?? 'Praktikan '.$unique,
            'status' => $overrides['status'] ?? true,
        ]);

        $praktikan = Praktikan::create([
            'user_id' => $user->id,
            'npm' => $npm,
            'jurusan' => $overrides['jurusan'] ?? 'Teknik Informatika',
            'angkatan' => $overrides['angkatan'] ?? '2024',
            'no_hp' => $overrides['no_hp'] ?? '081234567890',
        ]);

        return [$user, $praktikan];
    }

    public function test_admin_can_filter_praktikan_by_attributes_and_praktikum(): void
    {
        $admin = $this->createAdminUser();

        [$userA, $praktikanA] = $this->createPraktikanUser([
            'name' => 'Alpha Filter Uji',
            'jurusan' => 'Teknik Informatika',
            'angkatan' => '2023',
            'status' => true,
        ]);

        [$userB, $praktikanB] = $this->createPraktikanUser([
            'name' => 'Beta Filter Uji',
            'jurusan' => 'Sistem Informasi',
            'angkatan' => '2024',
            'status' => false,
        ]);

        $praktikum = Praktikum::create([
            'kode_praktikum' => 'TST-'.rand(100, 999),
            'nama_praktikum' => 'Praktikum Filter Test',
            'periode_praktikum' => '2026/2027',
            'kuota_praktikan' => 50,
            'status_praktikum' => 'open_registration',
            'jumlah_modul' => 4,
        ]);

        $sesi = SesiPraktikum::create([
            'praktikum_id' => $praktikum->id,
            'nama_sesi' => 'Sesi 1',
            'hari' => 'Senin',
            'jam_mulai' => '08:00',
            'jam_selesai' => '10:00',
            'kuota' => 25,
        ]);

        PendaftaranPraktikum::create([
            'praktikan_id' => $praktikanA->id,
            'praktikum_id' => $praktikum->id,
            'sesi_id' => $sesi->id,
            'no_hp' => '081234567890',
            'dosen_pengampu' => 'Dosen Uji',
            'asal_kelas_mata_kuliah' => 'A',
            'status_lembar_kuning' => 'verified',
            'status_berkas' => 'verified',
            'status' => 'verified',
        ]);

        // Filter by status aktif
        $this->actingAs($admin)
            ->get(route('admin.praktikan.index', ['status' => '1', 'search' => 'Filter Uji']))
            ->assertOk()
            ->assertSee('Alpha Filter Uji')
            ->assertDontSee('Beta Filter Uji');

        // Filter by angkatan & jurusan
        $this->actingAs($admin)
            ->get(route('admin.praktikan.index', ['angkatan' => '2024', 'jurusan' => 'Sistem Informasi', 'search' => 'Filter Uji']))
            ->assertOk()
            ->assertSee('Beta Filter Uji')
            ->assertDontSee('Alpha Filter Uji');

        // Filter by praktikum & pendaftaran_status
        $this->actingAs($admin)
            ->get(route('admin.praktikan.index', ['praktikum_id' => $praktikum->id, 'pendaftaran_status' => 'verified']))
            ->assertOk()
            ->assertSee('Alpha Filter Uji')
            ->assertDontSee('Beta Filter Uji');

        // Filter belum daftar praktikum
        $this->actingAs($admin)
            ->get(route('admin.praktikan.index', ['praktikum_id' => 'none', 'search' => 'Filter Uji']))
            ->assertOk()
            ->assertSee('Beta Filter Uji')
            ->assertDontSee('Alpha Filter Uji');
    }

    public function test_admin_can_export_praktikan_to_excel_with_filters(): void
    {
        Excel::fake();

        $admin = $this->createAdminUser();

        [$userA] = $this->createPraktikanUser([
            'name' => 'Export Praktikan Satu',
            'angkatan' => '2023',
            'jurusan' => 'Teknik Informatika',
            'status' => true,
        ]);

        [$userB] = $this->createPraktikanUser([
            'name' => 'Export Praktikan Dua',
            'angkatan' => '2024',
            'jurusan' => 'Sistem Informasi',
            'status' => false,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.praktikan.export', [
            'status' => '1',
            'search' => 'Export Praktikan',
        ]));

        $response->assertOk();

        Excel::matchByRegex();
        Excel::assertDownloaded('/data-praktikan-\d{4}-\d{2}-\d{2}_\d{6}\.xlsx/', function (PraktikanExport $export) use ($userA, $userB) {
            $collection = $export->collection();

            return $collection->contains('id', $userA->id)
                && ! $collection->contains('id', $userB->id);
        });
    }

    public function test_admin_can_download_actual_xlsx_file(): void
    {
        $admin = $this->createAdminUser();
        $this->createPraktikanUser(['name' => 'Download Real Excel']);

        $response = $this->actingAs($admin)->get(route('admin.praktikan.export', [
            'search' => 'Download Real Excel',
        ]));

        $response->assertOk();
        $this->assertStringContainsString(
            '.xlsx',
            (string) $response->headers->get('content-disposition')
        );
    }
}
