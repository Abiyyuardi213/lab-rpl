<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PraktikanExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    protected $praktikans;

    protected int $rowNumber = 0;

    public function __construct($praktikans)
    {
        $this->praktikans = $praktikans;
    }

    public function collection()
    {
        return collect($this->praktikans);
    }

    public function headings(): array
    {
        return [
            'No',
            'NPM',
            'Username',
            'Nama Lengkap',
            'Email',
            'Jurusan',
            'Angkatan',
            'No. HP',
            'Status Akun',
            'Jumlah Praktikum',
            'Daftar Praktikum',
            'Tanggal Terdaftar',
        ];
    }

    public function map($user): array
    {
        $pendaftarans = $user->praktikan?->pendaftarans ?? collect();

        $daftarPraktikum = $pendaftarans->isNotEmpty()
            ? $pendaftarans->map(function ($pendaftaran) {
                $nama = $pendaftaran->praktikum?->nama_praktikum ?? '-';
                return "{$nama} ({$pendaftaran->status})";
            })->implode(', ')
            : '-';

        return [
            ++$this->rowNumber,
            $user->praktikan?->npm ?? '-',
            $user->username ?? '-',
            $user->name,
            $user->email,
            $user->praktikan?->jurusan ?: '-',
            $user->praktikan?->angkatan ?: '-',
            $user->praktikan?->no_hp ?: '-',
            $user->status ? 'Aktif' : 'Non-Aktif',
            $pendaftarans->count(),
            $daftarPraktikum,
            $user->created_at ? $user->created_at->format('d/m/Y H:i') : '-',
        ];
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
