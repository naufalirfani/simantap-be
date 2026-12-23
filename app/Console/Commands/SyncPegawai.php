<?php

namespace App\Console\Commands;

use App\Http\Controllers\StatistikController;
use App\Models\JenisJabatan;
use App\Models\Pegawai;
use App\Models\Penilaian;
use App\Models\PetaJabatan;
use App\Services\KotakTalentaCutoffService;
use App\Services\PenilaianSyncService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SyncPegawai extends Command
{
    private ?string $apiToken = null;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sync:pegawai';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync pegawai data from external API';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Set time limit to 10 minutes and memory limit for long-running sync
        set_time_limit(600);
        ini_set('memory_limit', '512M');

        $this->info('Starting pegawai synchronization...');
        Log::info('Pegawai sync started');

        try {
            $apiBaseUrl = rtrim((string) (config('services.okk.base_url') ?: env('OKK_API_BASE_URL', 'https://okk.dpd.go.id/apps-peta')), '/');
            $apiToken = (string) (config('services.okk.token') ?: env('OKK_API_TOKEN', ''));
            $this->apiToken = $apiToken;

            if (!$apiToken) {
                $this->error('OKK_API_TOKEN not configured in .env');
                Log::error('OKK_API_TOKEN not configured');
                return Command::FAILURE;
            }

            $apiUrl = "{$apiBaseUrl}/api-peta/v1/master/pegawai";

            $this->info("API URL: {$apiUrl}");
            Log::info("Fetching from API: {$apiUrl}");

            // Pre-fetch static lookup maps once across all pages
            $jenisJabatanMap = JenisJabatan::pluck('id', 'name')->toArray();
            $petaJabatanList = PetaJabatan::select(['id', 'nama_jabatan', 'unit_kerja'])->get();
            $petaJabatanMap = [];
            foreach ($petaJabatanList as $pj) {
                $jabKey = mb_strtolower(trim((string) $pj->nama_jabatan));
                $unitKey = mb_strtolower(trim((string) $pj->unit_kerja));
                $petaJabatanMap["{$jabKey}|{$unitKey}"] = $pj->id;
                if (! isset($petaJabatanMap["{$jabKey}|"])) {
                    $petaJabatanMap["{$jabKey}|"] = $pj->id;
                }
            }
            unset($petaJabatanList);

            // Fetch and persist page-by-page to keep memory usage low
            $totals = ['synced' => 0, 'inserted' => 0, 'updated' => 0, 'deleted' => 0, 'errors' => 0];
            $seenApiNips = [];
            $totalRecords = 0;
            $currentPage = 1;
            $lastPage = 1;
            $limit = 100;

            do {
                $this->info("Fetching page {$currentPage}...");
                Log::info("Fetching page {$currentPage}");
                $response = Http::withHeaders([
                    'x-api-token' => $apiToken,
                    'Accept' => 'application/json',
                ])
                    ->withOptions(['verify' => false])
                    ->timeout(180)
                    ->get($apiUrl, [
                        'page' => $currentPage,
                        'limit' => $limit,
                        'include' => 'all',
                        'include_raw' => 'true',
                    ]);
                /** @var \Illuminate\Http\Client\Response $response */
                if (!$response->successful()) {
                    $this->error("Failed to fetch page {$currentPage}: HTTP " . $response->status());
                    Log::error('Pegawai sync failed', [
                        'page' => $currentPage,
                        'status' => $response->status(),
                        'body' => substr($response->body(), 0, 500),
                    ]);
                    return Command::FAILURE;
                }

                $data = $response->json();

                if (!isset($data['data']) || !is_array($data['data'])) {
                    $this->error('Invalid response format');
                    Log::error('Invalid response format', [
                        'page' => $currentPage,
                        'response_keys' => array_keys($data ?? []),
                    ]);
                    return Command::FAILURE;
                }

                $pageItems = $data['data'];
                $pageCount = count($pageItems);
                $totalRecords += $pageCount;
                $this->info("  Retrieved {$pageCount} records");
                Log::info("Page {$currentPage} retrieved {$pageCount} records");

                $total = (int) ($data['total'] ?? 0);
                $respLimit = (int) ($data['limit'] ?? $limit);
                $lastPage = $respLimit > 0 ? max(1, (int) ceil($total / $respLimit)) : 1;

                unset($response, $data);

                foreach ($pageItems as $row) {
                    $rowNip = trim((string) ($row['nip'] ?? ''));
                    if ($rowNip !== '') {
                        $seenApiNips[$rowNip] = true;
                    }
                }

                $this->syncToDatabase($pageItems, $jenisJabatanMap, $petaJabatanMap, $totals);
                $this->syncPagePhotos($pageItems);
                unset($pageItems);
                if (function_exists('gc_collect_cycles')) {
                    gc_collect_cycles();
                }

                $currentPage++;
            } while ($currentPage <= $lastPage);

            // Delete local pegawai records that no longer exist in the API (e.g. retired or mutated)
            // Guard: only delete when all expected records from API were retrieved
            if (! empty($seenApiNips) && $total > 0 && count($seenApiNips) >= $total) {
                Pegawai::select(['id', 'nip', 'name'])->chunkById(200, function ($chunk) use ($seenApiNips, &$totals) {
                    foreach ($chunk as $stale) {
                        $staleNip = trim((string) ($stale->nip ?? ''));
                        if ($staleNip !== '' && isset($seenApiNips[$staleNip])) {
                            continue;
                        }

                        try {
                            DB::transaction(function () use ($stale) {
                                Penilaian::where('pegawai_id', $stale->id)->delete();
                                $stale->delete();
                            });
                            if ($staleNip !== '') {
                                foreach (['webp', 'jpg', 'jpeg', 'png'] as $ext) {
                                    Storage::disk('public')->delete("pegawai-foto/{$staleNip}.{$ext}");
                                }
                            }
                            $totals['deleted']++;
                            Log::info('Deleted stale pegawai not found in OKK API (retired/mutated)', [
                                'id' => $stale->id,
                                'nip' => $stale->nip,
                                'name' => $stale->name,
                            ]);
                        } catch (\Exception $e) {
                            $totals['errors']++;
                            Log::error('Error deleting stale pegawai', [
                                'id' => $stale->id,
                                'nip' => $stale->nip,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });
            } elseif (! empty($seenApiNips)) {
                Log::warning('Skipped deleting stale pegawai because retrieved unique NIPs is less than API total', [
                    'seen_nips' => count($seenApiNips),
                    'api_total' => $total,
                ]);
            }

            $this->info("Fetched {$totalRecords} records total");
            $this->info("Synced: {$totals['synced']} records (Inserted: {$totals['inserted']}, Updated: {$totals['updated']}, Deleted: {$totals['deleted']}, Errors: {$totals['errors']})");
            Log::info('Database sync completed', $totals);

            if (KotakTalentaCutoffService::isCutoffPassed()) {
                $this->info('Cutoff telah terlewati, perhitungan ulang penilaian dilewati.');
                Log::info('Pegawai sync: penilaian recalculation skipped because cutoff has passed');
            } else {
                $this->info('Recalculating penilaian from synced pegawai data...');
                $penilaianResult = app(PenilaianSyncService::class)->syncPenilaian(
                    ! empty($seenApiNips) ? array_keys($seenApiNips) : null,
                    true
                );
                $this->info("Penilaian recalculated (Updated: {$penilaianResult['updated']}, Errors: " . count($penilaianResult['errors']) . ')');
                Log::info('Pegawai sync: penilaian recalculated', [
                    'updated' => $penilaianResult['updated'],
                    'errors_count' => count($penilaianResult['errors']),
                ]);
            }

            (new StatistikController())->sync();
            Pegawai::bumpFotoCacheVersion();
            $this->info('Synchronization completed successfully!');
            Log::info('Pegawai sync completed successfully');
            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->error('Error during synchronization: ' . $e->getMessage());
            Log::error('Pegawai Sync Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            return Command::FAILURE;
        }
    }

    /**
     * Sync a page of data to database
     */
    private function syncToDatabase(array $data, array $jenisJabatanMap, array $petaJabatanMap, array &$totals): void
    {
        $pageNips = array_values(array_filter(array_map(
            static fn($row) => trim((string) ($row['nip'] ?? '')),
            $data
        )));
        $existingPegawaiByNip = ! empty($pageNips)
            ? Pegawai::whereIn('nip', $pageNips)->get()->keyBy('nip')
            : collect();

        DB::transaction(function () use ($data, $jenisJabatanMap, $existingPegawaiByNip, $petaJabatanMap, &$totals) {
            $synced = 0;
            $updated = 0;
            $inserted = 0;
            $deleted = 0;
            $errors = 0;

            foreach ($data as $index => $item) {
                try {
                    $nip = trim((string) ($item['nip'] ?? ''));
                    if ($nip === '') {
                        $this->warn("Record #{$index} missing 'nip' field, skipping");
                        Log::warning("Record missing nip", ['index' => $index]);
                        $errors++;
                        continue;
                    }

                    $pegawai = $existingPegawaiByNip->get($nip);
                    $exists = (bool) $pegawai;

                    // If remote is_active is explicitly false, remove local penilaian and pegawai record
                    if (array_key_exists('is_active', $item) && $item['is_active'] === false) {
                        if ($pegawai) {
                            try {
                                Penilaian::where('pegawai_id', $pegawai->id)->delete();
                                $pegawai->delete();
                                $deleted++;
                                if (($deleted % 50) == 0) {
                                    $this->info("  Deleted {$deleted} inactive records so far...");
                                }
                            } catch (\Exception $e) {
                                Log::error('Error deleting inactive pegawai', ['nip' => $nip, 'error' => $e->getMessage()]);
                                $errors++;
                            }
                        }

                        $synced++;
                        continue;
                    }

                    $extracted = PenilaianSyncService::extractMasterPegawaiData($item);
                    $profileJson = $extracted['json'] ?? [];

                    // Resolve peta_jabatan_id by matching jabatan and unit (fallback to st_unor_induk, then jabatan-only)
                    $jabatanName = $item['sk_jabatan'] ?? ($profileJson['jabatanNama'] ?? null);
                    $unitName = $item['st_unor_nama'] ?? ($profileJson['unorNama'] ?? null);
                    $unitIndukName = $item['st_unor_induk'] ?? ($profileJson['unorIndukNama'] ?? null);
                    $resolvedUnitName = $unitName;
                    $petaJabatanId = null;
                    if ($jabatanName) {
                        $jabKey = mb_strtolower(trim((string) $jabatanName));
                        $unitKey = mb_strtolower(trim((string) $unitName));
                        $unitIndukKey = mb_strtolower(trim((string) $unitIndukName));
                        if ($unitKey !== '' && isset($petaJabatanMap["{$jabKey}|{$unitKey}"])) {
                            $petaJabatanId = $petaJabatanMap["{$jabKey}|{$unitKey}"];
                        } elseif ($unitIndukKey !== '' && isset($petaJabatanMap["{$jabKey}|{$unitIndukKey}"])) {
                            $petaJabatanId = $petaJabatanMap["{$jabKey}|{$unitIndukKey}"];
                            $resolvedUnitName = $unitIndukName;
                        } else {
                            $petaJabatanId = $petaJabatanMap["{$jabKey}|"] ?? null;
                        }
                    }

                    // Resolve jenis_jabatan_id based on eselonLevel and jabatan_name patterns
                    $jenisJabatanId = $this->resolveJenisJabatanId([
                        'json' => $profileJson,
                        'jabatan_name' => $jabatanName,
                        'jenis_jabatan' => $item['jenis_jabatan'] ?? ($profileJson['jenisJabatan'] ?? null),
                    ], $jenisJabatanMap);

                    $emailGov = trim((string) ($item['email_gov'] ?? ($profileJson['emailGov'] ?? '')));
                    $emailPersonal = trim((string) ($item['email'] ?? ($profileJson['email'] ?? '')));
                    $resolvedEmail = $emailGov !== '' ? $emailGov : ($emailPersonal !== '' ? $emailPersonal : null);

                    $resolvedName = trim((string) ($item['nama_gelar'] ?? ''));
                    if ($resolvedName === '') {
                        $resolvedName = trim((string) ($item['nama'] ?? ''));
                    }

                    // Preserve existing NUSA seminar/kegiatan_pegawai records when merging kursus
                    $existingKomp = ($pegawai && is_array($pegawai->riwayat_pengembangan_kompetensi))
                        ? $pegawai->riwayat_pengembangan_kompetensi
                        : [];
                    $nusaOnlyKomp = array_values(array_filter($existingKomp, static function ($rec) {
                        if (! is_array($rec)) {
                            return false;
                        }
                        $path = $rec['path'] ?? null;

                        return is_array($path) && (isset($path['seminar']) || isset($path['kegiatan_pegawai']));
                    }));
                    $mergedKomp = $this->mergeUniqueKompetensi($extracted['kursus'], $nusaOnlyKomp);

                    $rawJenisJabatan = trim((string) ($item['jenis_jabatan'] ?? ($profileJson['jenisJabatan'] ?? '')));
                    $formattedJenisJabatan = $rawJenisJabatan !== ''
                        ? Str::title(str_replace('_', ' ', mb_strtolower($rawJenisJabatan)))
                        : null;
                    if ($formattedJenisJabatan === 'Jabatan Pelaksana') {
                        $formattedJenisJabatan = 'Pelaksana';
                    }

                    if ($formattedJenisJabatan === 'Fungsional Tertentu') {
                        $formattedJenisJabatan = 'Fungsional';
                    }

                    $pegawaiData = [
                        'pegawai_id' => $pegawai?->pegawai_id ?? ($profileJson['id'] ?? (string) Str::uuid()),
                        'nip' => $nip,
                        'name' => $resolvedName,
                        'email' => $resolvedEmail,
                        'unit_organisasi_name' => $resolvedUnitName,
                        'jabatan_name' => $jabatanName,
                        'jenis_jabatan' => $formattedJenisJabatan,
                        'jenis_jabatan_id' => $jenisJabatanId,
                        'peta_jabatan_id' => $petaJabatanId,
                        'golongan' => $item['gol_akhir'] ?? ($profileJson['golRuangAkhir'] ?? null),
                        'role' => $item['status_pegawai'] ?? ($profileJson['statusPegawai'] ?? ($pegawai?->role)),
                        'json' => $profileJson,
                        'avatar' => $item['foto_thumb_url'] ?? null,
                        'riwayat_pendidikan' => $extracted['riwayat_pendidikan'],
                        'riwayat_skp' => $extracted['riwayat_skp'],
                        'riwayat_hukdis' => $extracted['riwayat_hukdis'],
                        'riwayat_jabatan' => $extracted['riwayat_jabatan'],
                        'riwayat_diklat' => $extracted['riwayat_diklat'],
                        'riwayat_sertifikasi' => $extracted['riwayat_sertifikasi'],
                        'riwayat_pengembangan_kompetensi' => $mergedKomp,
                    ];

                    if ($exists) {
                        $pegawai->fill($pegawaiData);
                        $pegawai->save();
                        $updated++;

                        if (($updated % 50) == 0) {
                            $this->info("  Updated {$updated} records so far...");
                        }
                    } else {
                        $created = Pegawai::create($pegawaiData);
                        $existingPegawaiByNip->put($nip, $created);
                        $inserted++;

                        if (($inserted % 50) == 0) {
                            $this->info("  Inserted {$inserted} records so far...");
                        }
                    }

                    $synced++;
                } catch (\Exception $e) {
                    $errors++;
                    $this->error("Error syncing record #{$index}: " . $e->getMessage());
                    Log::error("Error syncing pegawai record", [
                        'index' => $index,
                        'nip' => $item['nip'] ?? 'unknown',
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $totals['synced'] += $synced;
            $totals['inserted'] += $inserted;
            $totals['updated'] += $updated;
            $totals['deleted'] += $deleted;
            $totals['errors'] += $errors;
        });
    }

    /**
     * Merge kursus records from apps-peta with existing NUSA seminar/kegiatan_pegawai records.
     */
    private function mergeUniqueKompetensi(array $primary, array $secondary): array
    {
        $merged = [];
        $seen = [];

        foreach ([$primary, $secondary] as $list) {
            foreach ($list as $rec) {
                if (! is_array($rec)) {
                    continue;
                }
                $noSert = trim((string) ($rec['noSertipikat'] ?? ''));
                $id = trim((string) ($rec['id'] ?? ''));
                $key = $noSert !== '' && $noSert !== '-'
                    ? 'sert:' . mb_strtolower($noSert)
                    : ($id !== '' ? 'id:' . mb_strtolower($id) : 'hash:' . md5(json_encode($rec)));

                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $merged[] = $rec;
            }
        }

        return $merged;
    }

    /**
     * Resolve jenis_jabatan_id based on eselonLevel and jabatan_name patterns
     */
    private function resolveJenisJabatanId(array $item, array $jenisJabatanMap): ?string
    {
        $json = $item['json'] ?? [];
        $eselonLevel = $json['eselonLevel'] ?? null;
        $jabatanName = $item['jabatan_name'] ?? '';
        $jenisJabatan = strtolower($item['jenis_jabatan'] ?? '');

        // Map based on eselonLevel
        if ($eselonLevel === '0') {
            return $jenisJabatanMap['Jabatan Pimpinan Tinggi Utama'] ?? null;
        }
        if ($eselonLevel === '1') {
            return $jenisJabatanMap['Jabatan Pimpinan Tinggi Madya'] ?? null;
        }
        if ($eselonLevel === '2') {
            return $jenisJabatanMap['Jabatan Pimpinan Tinggi Pratama'] ?? null;
        }
        if ($eselonLevel === '3') {
            return $jenisJabatanMap['Jabatan Administrator'] ?? null;
        }
        if ($eselonLevel === '4') {
            return $jenisJabatanMap['Jabatan Pengawas'] ?? null;
        }

        // Map based on jabatan_name patterns (check in order of specificity)
        if (stripos($jabatanName, 'Ahli Utama') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Ahli Utama'] ?? null;
        }
        if (stripos($jabatanName, 'Ahli Madya') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Ahli Madya'] ?? null;
        }
        if (stripos($jabatanName, 'Ahli Muda') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Ahli Muda'] ?? null;
        }
        if (stripos($jabatanName, 'Ahli Pertama') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Ahli Pertama'] ?? null;
        }
        if (stripos($jabatanName, 'Penyelia') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Penyelia'] ?? null;
        }
        if (stripos($jabatanName, 'Mahir') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Mahir'] ?? null;
        }
        if (stripos($jabatanName, 'Terampil') !== false) {
            return $jenisJabatanMap['Jabatan Fungsional Terampil'] ?? null;
        }

        // Map based on jenis_jabatan field
        if ($jenisJabatan === 'pelaksana' || $jenisJabatan === 'fungsional_umum') {
            return $jenisJabatanMap['Jabatan Pelaksana'] ?? null;
        }

        return null;
    }

    /**
     * Download and replace employee photos in local public storage concurrently in batches of 20.
     */
    private function syncPagePhotos(array $pageItems): void
    {
        $targets = [];
        foreach ($pageItems as $item) {
            $nip = trim((string) ($item['nip'] ?? ''));
            $url = trim((string) ($item['foto_thumb_url'] ?? ''));
            if ($nip !== '' && $url !== '' && str_starts_with($url, 'http')) {
                $targets[$nip] = $url;
            }
        }

        if (empty($targets)) {
            return;
        }

        $token = (string) (config('services.okk.token') ?: env('OKK_API_TOKEN', ''));

        foreach (array_chunk($targets, 20, true) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $token) {
                    foreach ($chunk as $nip => $url) {
                        $headers = ['Accept' => 'image/*'];
                        if ($token !== '') {
                            $headers['x-api-token'] = $token;
                        }
                        $pool->as((string) $nip)
                            ->withHeaders($headers)
                            ->withOptions(['verify' => false])
                            ->timeout(15)
                            ->get($url);
                    }
                });

                foreach ($chunk as $nip => $url) {
                    $resp = $responses[(string) $nip] ?? null;
                    if (!$resp || $resp instanceof \Throwable || !$resp->successful()) {
                        continue;
                    }
                    $body = $resp->body();
                    if ($body === '') {
                        continue;
                    }

                    $ct = strtolower((string) $resp->header('Content-Type'));
                    $ext = str_contains($ct, 'png')
                        ? 'png'
                        : (str_contains($ct, 'jpeg') || str_contains($ct, 'jpg') ? 'jpg' : 'webp');

                    foreach (['webp', 'jpg', 'jpeg', 'png'] as $oldExt) {
                        if ($oldExt !== $ext) {
                            Storage::disk('public')->delete("pegawai-foto/{$nip}.{$oldExt}");
                        }
                    }

                    Storage::disk('public')->put("pegawai-foto/{$nip}.{$ext}", $body);
                }
            } catch (\Throwable $e) {
                Log::warning('Batch download foto pegawai gagal: ' . $e->getMessage());
            }
        }
    }
}
