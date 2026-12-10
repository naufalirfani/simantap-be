<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PenilaianLog extends Model
{
    protected $table = 'penilaian_logs';

    protected $fillable = [
        'pegawai_id',
        'penilaian',
        'nilai_potensial',
        'nilai_kinerja',
        'kotak_id',
        'kotak_kategori',
        'kotak_warna',
        'is_initial',
        'changed_subindikators',
    ];

    protected $casts = [
        'penilaian' => 'array',
        'nilai_potensial' => 'float',
        'nilai_kinerja' => 'float',
        'kotak_id' => 'integer',
        'is_initial' => 'boolean',
        'changed_subindikators' => 'array',
    ];

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }
}
