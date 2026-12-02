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
        'tanggal',
        'jam_mulai',
        'jam_selesai',
        'keperluan',
        'pertanyaan',
        'status',
        'catatan_konselor',
        'approved_at',
        'rejected_at',
        'cancelled_at',
        'completed_at',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
        'pertanyaan' => 'array',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }
}
