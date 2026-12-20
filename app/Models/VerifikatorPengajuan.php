<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class VerifikatorPengajuan extends Model
{
    use HasUuids;

    protected $table = 'verifikator_pengajuans';

    protected $fillable = [
        'pegawai_id',
        'status',
        'penempatan_menus',
        'catatan',
    ];

    protected $casts = [
        'penempatan_menus' => 'array',
    ];

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }

    public function indikators()
    {
        return $this->hasMany(VerifikatorPengajuanIndikator::class, 'verifikator_pengajuan_id', 'id');
    }
}
