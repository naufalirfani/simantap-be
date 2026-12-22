<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Konseling extends Model
{
    use HasUuids;

    protected $table = 'konselings';

    protected $fillable = [
        'pegawai_id',
        'konselor_id',
        'unit_kerja',
        'no_wa',
        'tanggal',
        'jam_mulai',
        'jam_selesai',
        'keperluan',
        'pertanyaan',
        'subindikator_konsultasi',
        'status',
        'catatan_konselor',
        'catatan_attachment_path',
        'catatan_attachment_filename',
        'catatan_attachment_size',
        'catatan_attachment_type',
        'rekaman_type',
        'rekaman_url',
        'rekaman_path',
        'rekaman_filename',
        'formulir_diagnosa',
        'ttd_konselor_path',
        'formulir_diagnosa_updated_at',
        'approved_at',
        'rejected_at',
        'cancelled_at',
        'completed_at',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
        'pertanyaan' => 'array',
        'subindikator_konsultasi' => 'array',
        'formulir_diagnosa' => 'array',
        'formulir_diagnosa_updated_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected $appends = ['has_formulir_diagnosa'];

    public function getHasFormulirDiagnosaAttribute(): bool
    {
        return !empty($this->formulir_diagnosa);
    }

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }

    /**
     * Automatically reject pending ('Diajukan') counseling requests whose scheduled end time has passed.
     */
    public static function autoRejectExpired(): int
    {
        $now = now();
        $today = $now->toDateString();
        $nowTime = $now->format('H:i');

        $expired = static::where('status', 'Diajukan')
            ->where(function ($q) use ($today, $nowTime) {
                $q->where('tanggal', '<', $today)
                    ->orWhere(function ($sub) use ($today, $nowTime) {
                        $sub->where('tanggal', '=', $today)
                            ->where('jam_selesai', '<=', $nowTime);
                    });
            })
            ->get();

        foreach ($expired as $item) {
            $item->status = 'Ditolak';
            $item->rejected_at = $now;
            if (empty(trim((string) $item->catatan_konselor))) {
                $item->catatan_konselor = 'Ditolak otomatis oleh sistem karena melewati batas waktu pelaksanaan konseling tanpa persetujuan konselor.';
            }
            $item->save();
        }

        return $expired->count();
    }

    /**
     * Build readonly Potensi (Bagian II) & Kompetensi (Bagian III) snapshot from a Pegawai's Penilaian & StandarKompetensiMsk.
     */
    public static function buildPegawaiAsesmenSnapshot(?Pegawai $pegawai): array
    {
        $potensiMap = [
            1 => ['atribut' => 'Kemampuan Intelektual', 'sub_id' => 'd9e24abb-4df6-4c7e-92c1-6cb8088ada00'],
            2 => ['atribut' => 'Berpikir Kritis & Strategis', 'sub_id' => '3333b92a-e86f-41c0-b1e4-4700e77e9fa7'],
            3 => ['atribut' => 'Problem Solving', 'sub_id' => '4f0c4231-e86e-4b16-b151-ac11b13eca59'],
            4 => ['atribut' => 'Growth Mindset', 'sub_id' => '35fb0dc8-2d7d-41d3-9085-9abf58134462'],
            5 => ['atribut' => 'Motivasi & Komitmen (Grit)', 'sub_id' => 'ca73aeef-52da-407f-9a0b-177aacd8f584'],
            6 => ['atribut' => 'Kesadaran Diri (Self-Awareness)', 'sub_id' => '60f009e0-79dd-4a23-ab66-4af5bc5ea899'],
            7 => ['atribut' => 'Kecerdasan Emosional (EQ)', 'sub_id' => '4bb1d68c-d382-4b08-aad9-f527a0dc86ab'],
            8 => ['atribut' => 'Kemampuan Interpersonal', 'sub_id' => '6a9957cf-cbed-4e71-984d-4d81c6b7a3b0'],
        ];

        $kompetensiMap = [
            1 => ['domain' => 'Integritas', 'sub_id' => '6f538801-0329-4b42-85a9-3ba076772128'],
            2 => ['domain' => 'Kerjasama', 'sub_id' => 'cc1527c1-c0a5-438c-a512-179c81ff9aaf'],
            3 => ['domain' => 'Komunikasi', 'sub_id' => '39cce353-d016-408b-9242-09385c4df564'],
            4 => ['domain' => 'Orientasi pada Hasil', 'sub_id' => '23f8c574-3dc7-41c8-987a-f313c3c1d220'],
            5 => ['domain' => 'Pelayanan Publik', 'sub_id' => '51020d3b-aa2f-436d-a15c-0aa8493c9323'],
            6 => ['domain' => 'Pengembangan Diri & Orang Lain', 'sub_id' => '51d8719d-d1e3-4cab-bf55-010df05a5ce8'],
            7 => ['domain' => 'Mengelola Perubahan', 'sub_id' => '43669625-7af6-4680-a28b-89a5ca12e8a9'],
            8 => ['domain' => 'Pengambilan Keputusan', 'sub_id' => '09079d11-3c14-4b43-93c2-4d2f659fe7cd'],
            9 => ['domain' => 'Perekat Bangsa (Sosial Kultural)', 'sub_id' => 'fc8e5a7e-a50b-4c3f-b92e-e9d0c867339f'],
        ];

        $penilaianData = [];
        $riwayatData = [];
        $standarBySub = [];
        $standarTargetLabel = '';

        if ($pegawai) {
            $jenisJabatanId = $pegawai->jenis_jabatan_id ?: Pegawai::where('id', $pegawai->id)->value('jenis_jabatan_id');
            $penilaianRecord = $pegawai->penilaian ?: Penilaian::where('pegawai_id', $pegawai->id)->latest('updated_at')->first();
            $penilaianData = $penilaianRecord?->penilaian ?? [];
            $latestRiwayat = RiwayatAsesmen::where('pegawai_id', $pegawai->id)->latest('created_at')->first();
            $riwayatData = is_array($latestRiwayat?->data_asesmen) ? $latestRiwayat->data_asesmen : [];

            if ($jenisJabatanId) {
                $standarBySub = StandarKompetensiMsk::where('jenis_jabatan_id', $jenisJabatanId)
                    ->pluck('standar', 'subindikator_id')
                    ->toArray();
            }

            $maxStd = !empty($standarBySub) ? max(array_map('intval', array_values($standarBySub))) : 0;
            $jabatanLabel = $pegawai->jabatan_name ?: ($jenisJabatanId ? JenisJabatan::where('id', $jenisJabatanId)->value('name') : null);
            if ($maxStd > 0 && $jabatanLabel) {
                $standarTargetLabel = "Level {$maxStd} ({$jabatanLabel})";
            } elseif ($jabatanLabel) {
                $standarTargetLabel = $jabatanLabel;
            }
        }

        $extractSubNilai = static function ($stored): float {
            if ($stored === null) {
                return 0.0;
            }
            if (is_array($stored)) {
                $v = $stored['nilai'] ?? $stored['hasil'] ?? 0;
                return is_numeric($v) ? (float) $v : 0.0;
            }
            return is_numeric($stored) ? (float) $stored : 0.0;
        };

        $potensiScores = [];
        foreach ($potensiMap as $no => $item) {
            $stored = $riwayatData[$item['sub_id']] ?? ($penilaianData[$item['sub_id']] ?? null);
            $potensiScores[] = [
                'no' => $no,
                'atribut' => $item['atribut'],
                'skor' => $extractSubNilai($stored),
            ];
        }

        $kompetensiScores = [];
        foreach ($kompetensiMap as $no => $item) {
            $stored = $riwayatData[$item['sub_id']] ?? ($penilaianData[$item['sub_id']] ?? null);
            $rawStd = $standarBySub[$item['sub_id']] ?? 5;
            $kompetensiScores[] = [
                'no' => $no,
                'domain' => $item['domain'],
                'standar_level' => is_numeric($rawStd) ? (float) $rawStd : 5.0,
                'capaian_aktual' => $extractSubNilai($stored),
            ];
        }

        return [
            'standar_level_target' => $standarTargetLabel,
            'potensi' => $potensiScores,
            'kompetensi' => $kompetensiScores,
        ];
    }
}
