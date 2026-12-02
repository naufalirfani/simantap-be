<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class KonselorJadwal extends Model
{
    use HasUuids;

    protected $table = 'konselor_jadwals';

    protected $fillable = [
        'konselor_id',
        'hari',
        'jam_mulai',
        'jam_selesai',
        'is_active',
    ];

    protected $casts = [
        'hari' => 'integer',
        'is_active' => 'boolean',
    ];

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }
}
