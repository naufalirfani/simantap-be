<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class KonselorUnavailableDate extends Model
{
    use HasUuids;

    protected $table = 'konselor_unavailable_dates';

    protected $fillable = [
        'konselor_id',
        'tanggal',
        'is_all_day',
        'jam_mulai',
        'jam_selesai',
        'alasan',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
        'is_all_day' => 'boolean',
    ];

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }
}
