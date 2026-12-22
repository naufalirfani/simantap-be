<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use App\Models\PetaJabatan;
use App\Models\JenisJabatan;
use App\Models\Penilaian;

class Pegawai extends Model
{
    use HasUuids;

    protected $table = 'pegawai';

    private static ?string $fotoVersionCache = null;

    protected $fillable = [
        'pegawai_id',
        'nip',
        'name',
        'email',
        'no_wa',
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

    /**
     * Get current cache-buster version for employee photos (bumped on every sync:pegawai).
     */
    public static function getFotoCacheVersion(): string
    {
        if (self::$fotoVersionCache !== null) {
            return self::$fotoVersionCache;
        }

        self::$fotoVersionCache = (string) Cache::rememberForever(
            'pegawai_foto_sync_version',
            fn () => (string) now()->timestamp
        );

        return self::$fotoVersionCache;
    }

    /**
     * Bump cache-buster version so browsers & photo proxy fetch fresh photos after sync.
     */
    public static function bumpFotoCacheVersion(): string
    {
        $ver = (string) now()->timestamp;
        Cache::forever('pegawai_foto_sync_version', $ver);
        self::$fotoVersionCache = $ver;

        return $ver;
    }

    /**
     * Proxy external OKK photo URLs through our backend so Cross-Origin-Resource-Policy: same-origin
     * on okk.dpd.go.id does not block <img> rendering across origins.
     */
    public function getAvatarAttribute(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        if (
            !empty($this->nip) &&
            (str_contains($value, 'okk.dpd.go.id') || str_contains($value, '/api-peta/foto/'))
        ) {
            return url("/api/pegawai/{$this->nip}/foto?size=thumb&v=" . self::getFotoCacheVersion());
        }

        return $value;
    }
}
