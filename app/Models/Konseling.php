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
        'rekaman_type',
        'rekaman_url',
        'rekaman_path',
        'rekaman_filename',
        'formulir_diagnosa',
        'ttd_konselor_path',
        'formulir_diagnosa_updated_at',
        'approved_at',
        'rejected_at',
        'cancelled_at',
        'completed_at',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
        'pertanyaan' => 'array',
        'formulir_diagnosa' => 'array',
        'formulir_diagnosa_updated_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected $appends = ['has_formulir_diagnosa'];

    public function getHasFormulirDiagnosaAttribute(): bool
    {
        return !empty($this->formulir_diagnosa);
    }

    public function pegawai()
    {
        return $this->belongsTo(Pegawai::class, 'pegawai_id', 'id');
    }

    public function konselor()
    {
        return $this->belongsTo(Konselor::class, 'konselor_id', 'id');
    }

    /**
     * Automatically reject pending ('Diajukan') counseling requests whose scheduled end time has passed.
     */
    public static function autoRejectExpired(): int
    {
        $now = now();
        $today = $now->toDateString();
        $nowTime = $now->format('H:i');

        $expired = static::where('status', 'Diajukan')
            ->where(function ($q) use ($today, $nowTime) {
                $q->where('tanggal', '<', $today)
                    ->orWhere(function ($sub) use ($today, $nowTime) {
                        $sub->where('tanggal', '=', $today)
                            ->where('jam_selesai', '<=', $nowTime);
                    });
            })
            ->get();

        foreach ($expired as $item) {
            $item->status = 'Ditolak';
            $item->rejected_at = $now;
            if (empty(trim((string) $item->catatan_konselor))) {
                $item->catatan_konselor = 'Ditolak otomatis oleh sistem karena melewati batas waktu pelaksanaan konseling tanpa persetujuan konselor.';
            }
            $item->save();
        }

        return $expired->count();
    }
}
