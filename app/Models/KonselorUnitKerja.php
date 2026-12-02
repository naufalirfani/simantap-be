<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class KonselorUnitKerja extends Model
{
    use HasUuids;

    protected $table = 'konselor_unit_kerja';

    protected $fillable = [
        'konselor_id',
        'peta_jabatan_id',
        'unit_kerja',
        'kategori',
    ];

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }

    public function petaJabatan()
    {
        return $this->belongsTo(PetaJabatan::class, 'peta_jabatan_id', 'id');
    }
}
