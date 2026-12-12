<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use App\Models\PetaJabatan;
use App\Models\JenisJabatan;
use App\Models\Penilaian;

class Pegawai extends Model
{
    use HasUuids;

    protected $table = 'pegawai';

    protected $fillable = [
        'pegawai_id',
        'nip',
        'name',
        'email',
        'unit_organisasi_name',
        'jabatan_name',
        'jenis_jabatan',
        'jenis_jabatan_id',
        'peta_jabatan_id',
        'golongan',
        'role',
        'json',
        'avatar',
        'riwayat_jabatan',
        'riwayat_skp',
        'riwayat_pengembangan_kompetensi',
        'riwayat_diklat',
        'riwayat_sertifikasi',
        'riwayat_pendidikan',
        'riwayat_umpan_balik',
        'riwayat_hukdis',
        'last_sync_penilaian',
    ];

    protected $casts = [
        'json'                             => 'array',
        'riwayat_jabatan'                  => 'array',
        'riwayat_skp'                      => 'array',
        'riwayat_pengembangan_kompetensi'  => 'array',
        'riwayat_diklat'                   => 'array',
        'riwayat_sertifikasi'              => 'array',
        'riwayat_pendidikan'               => 'array',
        'riwayat_umpan_balik'              => 'array',
        'riwayat_hukdis'                   => 'array',
        'last_sync_penilaian'              => 'datetime',
    ];

    /**
     * Get lokasi_kerja from json field
     */
    public function getLokasiKerjaAttribute()
    {
        return $this->json['lokasiKerja'] ?? null;
    }

    public function petaJabatan()
    {
        return $this->belongsTo(PetaJabatan::class, 'peta_jabatan_id', 'id');
    }

    public function jenisJabatan()
    {
        return $this->belongsTo(JenisJabatan::class, 'jenis_jabatan_id', 'id');
    }

    public function penilaian()
    {
        return $this->hasOne(Penilaian::class, 'pegawai_id', 'id');
    }

    public function suksesor()
    {
        return $this->hasOne(Suksesor::class, 'pegawai_id', 'id');
    }

    public function konselor()
    {
        return $this->hasOne(Konselor::class, 'pegawai_id', 'id');
    }
}
