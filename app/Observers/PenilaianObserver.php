<?php

namespace App\Observers;

use App\Models\Penilaian;
use App\Models\PenilaianLog;
use App\Services\PenilaianLogService;

class PenilaianObserver
{
    public function created(Penilaian $penilaian): void
    {
        $service = new PenilaianLogService();
        $hasExistingLog = PenilaianLog::where('pegawai_id', $penilaian->pegawai_id)->exists();
        $service->recordChange($penilaian, null, !$hasExistingLog);
    }

    public function updated(Penilaian $penilaian): void
    {
        $rawOriginal = $penilaian->getRawOriginal('penilaian');
        if (is_string($rawOriginal)) {
            $oldPen = json_decode($rawOriginal, true) ?: [];
        } elseif (is_array($rawOriginal)) {
            $oldPen = $rawOriginal;
        } else {
            $oldPen = [];
        }

        $service = new PenilaianLogService();
        $service->recordChange($penilaian, $oldPen, false);
    }
}
