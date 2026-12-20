<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class SyncPetaJabatan extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sync:peta-jabatan';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync peta jabatan data from external API';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Starting peta jabatan synchronization...');

        try {
            // Step 1: Fetch peta jabatan data from OKK API
            $petaJabatanData = $this->fetchPetaJabatan();

            if ($petaJabatanData === null) {
                $this->error('Failed to fetch peta jabatan data');
                return Command::FAILURE;
            }

            $this->info('Fetched ' . count($petaJabatanData) . ' records');

            // Step 2: Sync data to database
            $this->syncToDatabase($petaJabatanData);

            $this->info('Synchronization completed successfully!');
            return Command::SUCCESS;

        } catch (\Exception $e) {
            $this->error('Error during synchronization: ' . $e->getMessage());
            Log::error('Peta Jabatan Sync Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            return Command::FAILURE;
        }
    }

    /**
     * Fetch peta jabatan data from OKK API.
     */
    private function fetchPetaJabatan(): ?array
    {
        $baseUrl = rtrim((string) (config('services.okk.base_url') ?: env('OKK_API_BASE_URL', 'https://okk.dpd.go.id/apps-peta')), '/');
        $token = (string) (config('services.okk.token') ?: env('OKK_API_TOKEN', ''));

        if ($token === '') {
            $this->error('OKK_API_TOKEN not configured in .env');
            Log::error('Peta Jabatan sync: OKK_API_TOKEN not configured');
            return null;
        }

        try {
            /** @var \Illuminate\Http\Client\Response $response */
            $response = Http::withoutVerifying()
                ->withHeaders([
                    'Accept' => 'application/json',
                    'x-api-token' => $token,
                ])
                ->timeout(60)
                ->get("{$baseUrl}/api-peta/v1/peta-jabatan", [
                    'mode' => 'st',
                ]);

            if ($response->successful()) {
                $json = $response->json();
                if (is_array($json) && ($json['success'] ?? false) === true && is_array($json['data'] ?? null)) {
                    return $json['data'];
                }

                $body = $response->body();
                $this->error('Fetch succeeded but response format is invalid');
                Log::warning('Peta Jabatan fetch invalid JSON', [
                    'body' => substr($body, 0, 2000),
                    'headers' => $response->headers(),
                ]);
                $this->line('Response body (logged, truncated): ' . substr($body, 0, 200) . '...');
                return null;
            }

            $this->error('Fetch failed: HTTP ' . $response->status());
            $this->line('Response body: ' . substr($response->body(), 0, 2000));
            Log::error('Peta Jabatan fetch failed', [
                'status' => $response->status(),
                'body' => $response->body(),
                'headers' => $response->headers(),
            ]);
            return null;

        } catch (\Exception $e) {
            $this->error('Fetch request failed: ' . $e->getMessage());
            Log::error('Peta Jabatan fetch exception', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * Sync data to database
     */
    private function syncToDatabase(array $data): void
    {
        DB::transaction(function () use ($data) {
            $synced = 0;
            $updated = 0;
            $inserted = 0;
            $deleted = 0;
            $existingIds = DB::table('peta_jabatan')->pluck('id')->flip();
            $syncedIds = [];

            $position = 0;
            foreach ($data as $item) {
                $position++;
                $id = $this->normalizeUuid($item['id'] ?? null);
                if ($id === null) {
                    continue;
                }
                $exists = $existingIds->has($id);

                $pejabat = $this->extractPejabat($item);
                $bezetting = isset($item['terisi'])
                    ? (int) $item['terisi']
                    : count($pejabat);

                $parentId = $this->normalizeUuid($item['parent_id'] ?? null);
                $slug = trim((string) ($item['slug'] ?? ''));
                $unitKerja = trim((string) ($item['id_unit_organisasi'] ?? $item['unit_kerja'] ?? ''));
                $jenisJabatan = trim((string) ($item['jenis_jabatan'] ?? ''));
                $rawJabatanId = trim((string) ($item['jabatan_id'] ?? ''));
                $jabatanId = ($rawJabatanId !== '' && Str::isUuid($rawJabatanId)) ? $rawJabatanId : null;
                $kelasJabatan = trim((string) ($item['kelas_jabatan'] ?? ''));

                $dataToSync = [
                    'id' => $id,
                    'parent_id' => $parentId,
                    'nama_jabatan' => $item['position_name'] ?? $item['nama_jabatan'] ?? '',
                    'slug' => $slug !== '' ? $slug : null,
                    'unit_kerja' => $unitKerja !== '' ? $unitKerja : null,
                    'level' => (int) ($item['level'] ?? 0),
                    // Set order_index strictly according to response order (1-based)
                    'order_index' => $position,
                    'bezetting' => $bezetting,
                    'kebutuhan_pegawai' => (int) ($item['kebutuhan'] ?? $item['kebutuhan_pegawai'] ?? 0),
                    'is_pusat' => isset($item['source'])
                        ? strtolower(trim((string) $item['source'])) === 'pusat'
                        : (bool) ($item['is_pusat'] ?? false),
                    'jenis_jabatan' => $jenisJabatan !== '' ? $jenisJabatan : null,
                    'jabatan_id' => $jabatanId,
                    'kelas_jabatan' => $kelasJabatan !== '' ? $kelasJabatan : null,
                    'pejabat' => json_encode($pejabat),
                    'updated_at' => now(),
                ];

                if ($exists) {
                    DB::table('peta_jabatan')
                        ->where('id', $id)
                        ->update($dataToSync);
                    $updated++;
                } else {
                    $dataToSync['created_at'] = now();
                    DB::table('peta_jabatan')->insert($dataToSync);
                    $inserted++;
                }

                $syncedIds[$id] = true;
                $synced++;
            }

            if (! empty($syncedIds)) {
                $staleIds = $existingIds->keys()->filter(fn ($existingId) => ! isset($syncedIds[$existingId]))->values()->all();
                foreach (array_chunk($staleIds, 500) as $chunk) {
                    $deleted += DB::table('peta_jabatan')->whereIn('id', $chunk)->delete();
                }
            }

            $this->info("Synced: {$synced} records (Inserted: {$inserted}, Updated: {$updated}, Deleted: {$deleted})");
        });
    }

    /**
     * Extract normalized pejabat array ([['nip' => ..., 'name' => ...]]) from a peta-jabatan item.
     */
    private function extractPejabat(array $item): array
    {
        $pejabat = [];
        $seenNips = [];

        $members = is_array($item['members'] ?? null) ? $item['members'] : [];
        foreach ($members as $member) {
            if (! is_array($member)) {
                continue;
            }
            $nip = trim((string) ($member['nip'] ?? ''));
            $name = trim((string) ($member['nama'] ?? $member['name'] ?? ''));
            if ($nip === '' && $name === '') {
                continue;
            }
            if ($nip !== '') {
                $seenNips[$nip] = true;
            }
            $pejabat[] = [
                'nip' => $nip !== '' ? $nip : null,
                'name' => $name !== '' ? $name : null,
            ];
        }

        $topNip = trim((string) ($item['nip'] ?? ''));
        $topName = trim((string) ($item['nama'] ?? $item['name'] ?? ''));
        if (($topNip !== '' || $topName !== '') && ($topNip === '' || ! isset($seenNips[$topNip]))) {
            $pejabat[] = [
                'nip' => $topNip !== '' ? $topNip : null,
                'name' => $topName !== '' ? $topName : null,
            ];
        }

        return $pejabat;
    }

    /**
     * Ensure an identifier is a valid UUID string; deterministically hash non-UUID strings (e.g. st-pel-...) via UUID v5.
     */
    private function normalizeUuid(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        if (Str::isUuid($trimmed)) {
            return $trimmed;
        }

        return Uuid::uuid5(Uuid::NAMESPACE_OID, $trimmed)->toString();
    }
}
