<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Konselor extends Model
{
    use HasUuids;

    protected $table = 'konselors';

    protected $fillable = [
        'pegawai_id',
        'status',
        'catatan',
    ];

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }

    public function unitKerjas()
    {
        return $this->hasMany(KonselorUnitKerja::class, 'konselor_id', 'id');
    }

    public function jadwals()
    {
        return $this->hasMany(KonselorJadwal::class, 'konselor_id', 'id');
    }

    public function unavailableDates()
    {
        return $this->hasMany(KonselorUnavailableDate::class, 'konselor_id', 'id');
    }

    public function konselings()
    {
        return $this->hasMany(Konseling::class, 'konselor_id', 'id');
    }
}
