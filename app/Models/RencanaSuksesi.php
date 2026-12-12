<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RencanaSuksesi extends Model
{
    use HasUuids;

    protected $table = 'rencana_suksesis';

    protected $fillable = [
        'peta_jabatan_id',
        'kandidat',
        'selected_pegawai_id',
        'jalur_utama',
        'status',
        'catatan_pengajuan',
        'catatan_rencana',
        'target_pelantikan',
        'catatan_approval',
        'nomor_sk',
        'tanggal_sk',
        'tmt_jabatan',
        'catatan_penetapan',
        'submitted_at',
        'forwarded_at',
        'approved_at',
        'rejected_at',
        'ditetapkan_at',
    ];

    protected $casts = [
        'kandidat' => 'array',
        'target_pelantikan' => 'date:Y-m-d',
        'tanggal_sk' => 'date:Y-m-d',
        'tmt_jabatan' => 'date:Y-m-d',
        'submitted_at' => 'datetime',
        'forwarded_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'ditetapkan_at' => 'datetime',
    ];

    public function petaJabatan()
    {
        return $this->belongsTo(PetaJabatan::class, 'peta_jabatan_id', 'id');
    }

    public function selectedPegawai()
    {
        return $this->belongsTo(Pegawai::class, 'selected_pegawai_id', 'id');
    }
}
