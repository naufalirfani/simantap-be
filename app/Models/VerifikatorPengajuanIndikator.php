<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class VerifikatorPengajuanIndikator extends Model
{
    use HasUuids;

    protected $table = 'verifikator_pengajuan_indikators';

    protected $fillable = [
        'verifikator_pengajuan_id',
        'indikator_id',
        'subindikator_id',
    ];

    public function verifikatorPengajuan()
    {
        return $this->belongsTo(VerifikatorPengajuan::class, 'verifikator_pengajuan_id', 'id');
    }

    public function indikator()
    {
        return $this->belongsTo(Indikator::class, 'indikator_id', 'id');
    }

    public function subindikator()
    {
        return $this->belongsTo(SubIndikator::class, 'subindikator_id', 'id');
    }
}
