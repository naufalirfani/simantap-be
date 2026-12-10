<?php

namespace App\Console\Commands;

use App\Models\Penilaian;
use App\Models\PenilaianLog;
use App\Services\PenilaianLogService;
use Illuminate\Console\Command;

class BackfillPenilaianLogs extends Command
{
    protected $signature = 'penilaian:backfill-logs';
    protected $description = 'Create initial penilaian_logs entries from existing penilaians rows';

    public function handle(PenilaianLogService $service): int
    {
        $existingPegawaiIds = PenilaianLog::distinct()->pluck('pegawai_id')->flip();
        $created = 0;

        Penilaian::orderBy('id')->chunk(200, function ($rows) use ($service, $existingPegawaiIds, &$created) {
            foreach ($rows as $penilaian) {
                if ($existingPegawaiIds->has($penilaian->pegawai_id)) {
                    continue;
                }
                $service->recordChange($penilaian, null, true);
                $existingPegawaiIds->put($penilaian->pegawai_id, true);
                $created++;
            }
        });

        $this->info("Backfill complete. Created {$created} initial log(s).");
        return self::SUCCESS;
    }
}
