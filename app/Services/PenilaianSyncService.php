<?php

namespace App\Services;

use App\Models\Instrumen;
use App\Models\Pegawai;
use App\Models\PengajuanPenilaian;
use App\Models\Penilaian;
use App\Models\RiwayatAsesmen;
use App\Models\StandarKompetensiMsk;
use App\Models\SubIndikator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PenilaianSyncService
{
    public const JENIS_DIKLAT_MAP = [
        2  => 'Diklat Fungsional',
        3  => 'Diklat Teknis',
        4  => 'Workshop',
        5  => 'Pelatihan Manajerial',
        6  => 'Pelatihan Sosial Kultural',
        7  => 'Sosialisasi',
        8  => 'Bimbingan Teknis',
        9  => 'Seminar',
        10 => 'Magang',
        11 => 'Kursus',
        12 => 'Penataran',
        13 => 'Pengembangan Kompetensi Dalam Bentuk Pelatihan klasikal lainnya',
        14 => 'Coaching',
        15 => 'Mentoring',
        16 => 'E-Learning',
        17 => 'Pelatihan Jarak Jauh',
        18 => 'Detasering (Secondment)',
        19 => 'Pembelajaran Alam Terbuka (Outbond)',
        20 => 'Patok Banding (Benchmarking)',
        21 => 'Pertukaran Antara PNS Dengan Pegawai Swasta/Badan Usaha Milik Negara/ Badan Usaha Milik Daerah',
        22 => 'Belajar Mandiri (Self Development)',
        23 => 'Komunitas Belajar (Community Of Practices)',
        24 => 'Bimbingan Di Tempat Kerja',
        25 => 'Pengembangan Kompetensi Dalam Bentuk Pelatihan Nonklasikal Lainnya',
        26 => 'Pelatihan Dasar',
    ];

    /**
     * In-memory per-request cache of master pegawai data fetched from apps-peta API, keyed by NIP.
     *
     * @var array<string, array|null>
     */
    private array $masterPegawaiCache = [];

    private bool $useDbOnly = false;

    public function setUseDbOnly(bool $useDbOnly = true): self
    {
        $this->useDbOnly = $useDbOnly;

        return $this;
    }

    /**
     * Resolve jenisDiklat label from jenisDiklatId or fallback to Camel/Title-cased jenisKursusSertifikat.
     */
    public static function resolveJenisDiklat(array $record): string
    {
        $rawId = $record['jenisDiklatId'] ?? null;
        if ($rawId !== null && trim((string) $rawId) !== '' && is_numeric($rawId)) {
            $id = (int) $rawId;
            if (isset(self::JENIS_DIKLAT_MAP[$id])) {
                return self::JENIS_DIKLAT_MAP[$id];
            }
        }

        $fallback = trim((string) ($record['jenisKursusSertifikat'] ?? $record['jenisKursusNama'] ?? ''));
        if ($fallback === '') {
            return '';
        }

        return ucwords(mb_strtolower($fallback), " \t\r\n\f\v/-");
    }

    /**
     * Extract all normalized profile & riwayat arrays from a single master pegawai item
     * returned by {OKK_API_BASE_URL}/api-peta/v1/master/pegawai.
     */
    public static function extractMasterPegawaiData(array $item): array
    {
        $extractRawList = static function ($entries): array {
            if (! is_array($entries)) {
                return [];
            }
            $result = [];
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $raw = $entry['raw_json'] ?? null;
                if (is_string($raw)) {
                    $raw = json_decode($raw, true);
                }
                if (is_array($raw) && ! empty($raw)) {
                    $result[] = $raw;
                }
            }

            return $result;
        };

        // 1. pegawai.json from raw_json.data.data
        $profileJson = data_get($item, 'raw_json.data.data');
        if (is_string($profileJson)) {
            $profileJson = json_decode($profileJson, true);
        }

        // 2. riwayat_skp
        $skp = $extractRawList(data_get($item, 'riwayat.skp', []));

        // 3. riwayat_hukdis from riwayat.hukdis.data_hukdis_json
        $hukdisRaw = data_get($item, 'riwayat.hukdis.data_hukdis_json');
        if (is_string($hukdisRaw)) {
            $hukdisDecoded = json_decode($hukdisRaw, true);
        } elseif (is_array($hukdisRaw)) {
            $hukdisDecoded = $hukdisRaw;
        } else {
            $hukdisDecoded = null;
        }
        $hukdisData = is_array($hukdisDecoded) ? data_get($hukdisDecoded, 'data.data') : null;
        $hukdis = is_array($hukdisData) ? $hukdisData : [];

        // 4. riwayat_jabatan
        $jabatan = $extractRawList(data_get($item, 'riwayat.jabatan', []));

        // 5 & 6. pelatihan -> kategori 'kursus' vs 'diklat'
        $pelatihanEntries = data_get($item, 'riwayat.pelatihan', []);
        $kursus = [];
        $diklat = [];
        $seenDiklatNomor = [];

        if (is_array($pelatihanEntries)) {
            foreach ($pelatihanEntries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $kategori = strtolower(trim((string) ($entry['kategori'] ?? '')));
                $raw = $entry['raw_json'] ?? null;
                if (is_string($raw)) {
                    $raw = json_decode($raw, true);
                }
                if (! is_array($raw) || empty($raw)) {
                    continue;
                }

                if ($kategori === 'kursus') {
                    $raw['jenisDiklat'] = self::resolveJenisDiklat($raw);
                    if (self::isDiklatFungsionalRecord($raw)) {
                        $diklat[] = $raw;
                    } else {
                        $kursus[] = $raw;
                    }
                } elseif ($kategori === 'diklat') {
                    if (trim((string) ($raw['latihanStrukturalId'] ?? '')) !== '2' && trim((string) ($raw['latihanStrukturalId'] ?? '')) !== '3' && trim((string) ($raw['latihanStrukturalId'] ?? '')) !== '4' && trim((string) ($raw['latihanStrukturalId'] ?? '')) !== '5') {
                        continue;
                    }
                    $nomor = trim((string) ($raw['nomor'] ?? ''));
                    if ($nomor !== '') {
                        if (isset($seenDiklatNomor[$nomor])) {
                            continue;
                        }
                        $seenDiklatNomor[$nomor] = true;
                    }
                    $diklat[] = $raw;
                }
            }
        }

        // 7. riwayat_sertifikasi (deduplicated by noSertifikat)
        $sertifikasiRaw = $extractRawList(data_get($item, 'riwayat.sertifikasi', []));
        $sertifikasi = [];
        $seenNoSert = [];
        foreach ($sertifikasiRaw as $raw) {
            $noSert = trim((string) ($raw['noSertifikat'] ?? ''));
            if ($noSert !== '') {
                if (isset($seenNoSert[$noSert])) {
                    continue;
                }
                $seenNoSert[$noSert] = true;
            }
            $sertifikasi[] = $raw;
        }

        // 8. riwayat_pendidikan
        $pendidikan = $extractRawList(data_get($item, 'riwayat.pendidikan', []));

        return [
            'json' => is_array($profileJson) ? $profileJson : null,
            'riwayat_skp' => $skp,
            'riwayat_hukdis' => $hukdis,
            'riwayat_jabatan' => $jabatan,
            'kursus' => $kursus,
            'riwayat_diklat' => $diklat,
            'riwayat_sertifikasi' => $sertifikasi,
            'riwayat_pendidikan' => $pendidikan,
        ];
    }

    /**
     * Fetch master pegawai data (including raw_json & all riwayat) from apps-peta API for a single NIP.
     * Persists json, riwayat_skp, riwayat_hukdis, riwayat_jabatan, riwayat_diklat,
     * riwayat_sertifikasi, and riwayat_pendidikan onto Pegawai as DB cache.
     */
    public function fetchMasterPegawaiFromOkk(string $nip, Pegawai $pegawai, bool $forceRefresh = false): ?array
    {
        $nip = trim($nip);
        if (! $forceRefresh && array_key_exists($nip, $this->masterPegawaiCache)) {
            return $this->masterPegawaiCache[$nip];
        }

        if ($this->useDbOnly && ! $forceRefresh) {
            $decodeJsonField = static function ($val): array {
                if (is_array($val)) {
                    return $val;
                }
                if (is_string($val) && $val !== '') {
                    $decoded = json_decode($val, true);

                    return is_array($decoded) ? $decoded : [];
                }

                return [];
            };

            $profileJson = $pegawai->json;
            if (is_string($profileJson) && $profileJson !== '') {
                $profileJson = json_decode($profileJson, true);
            }

            $extracted = [
                'json' => is_array($profileJson) ? $profileJson : null, 
                'riwayat_skp' => $decodeJsonField($pegawai->riwayat_skp),
                'riwayat_hukdis' => $decodeJsonField($pegawai->riwayat_hukdis),
                'riwayat_jabatan' => $decodeJsonField($pegawai->riwayat_jabatan),
                'kursus' => $decodeJsonField($pegawai->riwayat_pengembangan_kompetensi),
                'riwayat_diklat' => $decodeJsonField($pegawai->riwayat_diklat),
                'riwayat_sertifikasi' => $decodeJsonField($pegawai->riwayat_sertifikasi),
                'riwayat_pendidikan' => $decodeJsonField($pegawai->riwayat_pendidikan),
            ];

            $this->masterPegawaiCache[$nip] = $extracted;
            $this->recordApiHitProgress('Database Cache', $nip);

            return $extracted;
        }

        $baseUrl = rtrim((string) (config('services.okk.base_url') ?: env('OKK_API_BASE_URL', 'https://okk.dpd.go.id/apps-peta')), '/');
        $token = (string) (config('services.okk.token') ?: env('OKK_API_TOKEN', ''));

        try {
            $endpoint = "{$baseUrl}/api-peta/v1/master/pegawai";
            $response = Http::withHeaders([
                'x-api-token' => $token,
                'Accept' => 'application/json',
            ])->withOptions([
                'verify' => false,
            ])->timeout(30)->get($endpoint, [
                'q' => $nip,
                'include' => 'all',
                'include_raw' => 'true',
            ]);

            if (! $response->successful()) {
                Log::warning("Master Pegawai OKK API non-success for NIP {$nip}", [
                    'url' => $endpoint,
                    'status' => $response->status(),
                ]);
                $this->masterPegawaiCache[$nip] = null;

                return null;
            }

            $body = $response->json();
            $items = data_get($body, 'data');

            if (! is_array($items) || empty($items)) {
                Log::warning("Master Pegawai OKK API: empty data for NIP {$nip}", [
                    'url' => $endpoint,
                    'q' => $nip,
                    'status' => $response->status(),
                    'total' => data_get($body, 'total'),
                    'success' => data_get($body, 'success'),
                ]);
                $this->masterPegawaiCache[$nip] = null;

                return null;
            }

            // Pick exact NIP match if multiple returned, otherwise first item
            $matchedItem = null;
            foreach ($items as $candidate) {
                if (is_array($candidate) && trim((string) ($candidate['nip'] ?? '')) === $nip) {
                    $matchedItem = $candidate;
                    break;
                }
            }
            if ($matchedItem === null) {
                $matchedItem = is_array($items[0]) ? $items[0] : null;
            }

            if ($matchedItem === null) {
                $this->masterPegawaiCache[$nip] = null;

                return null;
            }

            $extracted = self::extractMasterPegawaiData($matchedItem);
            unset($response, $body, $items, $matchedItem);

            // Persist DB caches on pegawai
            $dirty = false;
            if (! empty($extracted['json'])) {
                $pegawai->json = $extracted['json'];
                $dirty = true;
            }
            if (! empty($extracted['riwayat_skp'])) {
                $pegawai->riwayat_skp = $extracted['riwayat_skp'];
                $dirty = true;
            }
            $pegawai->riwayat_hukdis = $extracted['riwayat_hukdis'];
            $dirty = true;
            if (! empty($extracted['riwayat_jabatan'])) {
                $pegawai->riwayat_jabatan = $extracted['riwayat_jabatan'];
                $dirty = true;
            }
            $pegawai->riwayat_diklat = $extracted['riwayat_diklat'];
            $dirty = true;
            if (! empty($extracted['riwayat_sertifikasi'])) {
                $pegawai->riwayat_sertifikasi = $extracted['riwayat_sertifikasi'];
                $dirty = true;
            }
            if (! empty($extracted['riwayat_pendidikan'])) {
                $pegawai->riwayat_pendidikan = $extracted['riwayat_pendidikan'];
                $dirty = true;
            }

            if ($dirty) {
                $pegawai->saveQuietly();
            }

            $this->masterPegawaiCache[$nip] = $extracted;

            return $extracted;
        } catch (\Exception $e) {
            Log::error("Master Pegawai OKK API error for NIP {$nip}: ".$e->getMessage());
            $this->masterPegawaiCache[$nip] = null;

            return null;
        } finally {
            $this->recordApiHitProgress('Master Pegawai OKK API', $nip);
        }
    }
    // ─────────────────────────────────────────────────────────────
    // String helpers
    // ─────────────────────────────────────────────────────────────

    public function normalizeName(?string $s): string
    {
        if ($s === null) {
            return '';
        }
        $s = trim(mb_strtolower($s));
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
        if ($trans !== false) {
            $s = $trans;
        }
        $s = preg_replace('/[^a-z0-9]+/i', ' ', $s);
        $s = preg_replace('/\s+/', ' ', $s);

        return trim($s);
    }

    // ─────────────────────────────────────────────────────────────
    // Hasil computation
    // ─────────────────────────────────────────────────────────────

    /**
     * Compute the weighted "hasil" score for a subindikator.
     *
     * @param  float  $bobot  percentage weight (0-100)
     * @param  bool  $usesStandarMsk  divide by standar before weighting
     * @param  bool  $usesStandarPotensi  divide by 5 before weighting
     * @param  float|null  $standar  required when $usesStandarMsk is true
     */
    public function computeHasil(
        float $nilai,
        float $bobot,
        bool $usesStandarMsk,
        bool $usesStandarPotensi,
        ?float $standar = null
    ): float {
        if ($usesStandarMsk) {
            $standar = $standar ?? 0.0;

            return $standar > 0 ? ((($nilai < $standar) ? $nilai : $standar) / $standar) * 100.0 * ($bobot / 100.0) : 0.0;
        }

        if ($usesStandarPotensi) {
            return ($nilai / 5) * 100.0 * ($bobot / 100.0);
        }

        return $nilai * ($bobot / 100.0);
    }

    // ─────────────────────────────────────────────────────────────
    // Tingkat Pendidikan Formal
    // ─────────────────────────────────────────────────────────────

    /**
     * Derive the nilai for "Tingkat Pendidikan Formal" from pegawai JSON
     * by matching the employee's education level against instrumen scoring rules.
     *
     * @param  mixed  $pegawaiJson  raw value from Pegawai::$json
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiTingkatPendidikanFormal($pegawaiJson, $instrumens): ?float
    {
        $edu = data_get($pegawaiJson, 'tkPendidikanTerakhir')
            ?? data_get($pegawaiJson, 'tk_pendidikan_terakhir');

        $normEdu = '';
        if (! empty($edu)) {
            $normEdu = strtolower(trim((string) $edu));
            $normEdu = preg_replace('/[\.\-\s]+/', '', $normEdu);
        }

        // Detect canonical education level
        $level = null;
        if ($normEdu !== '') {
            if (preg_match('/s3|strata3|strataiii/', $normEdu)) {
                $level = 'S3';
            } elseif (preg_match('/s2|strata2|strataii/', $normEdu)) {
                $level = 'S2';
            } elseif (preg_match('/s1|d4|div|d\.4|strata1|diplomaiv|stratai/', $normEdu)) {
                $level = 'S1/D4';
            } elseif (preg_match('/d3|diii|d\.3|diplomaiii/', $normEdu)) {
                $level = 'D3';
            } elseif (preg_match('/slta|sma|smk|ma|sekolahlanjutantingkatatas/', $normEdu)) {
                $level = 'SLTA';
            } else {
                // digit fallback
                if (strpos($normEdu, '3') !== false) {
                    $level = 'S3';
                } elseif (strpos($normEdu, '2') !== false) {
                    $level = 'S2';
                } elseif (strpos($normEdu, '1') !== false || strpos($normEdu, 'd4') !== false) {
                    $level = 'S1/D4';
                }
            }
        }

        // Map instrumen texts to skor values
        $mapping = [];
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            $skor = (float) $ins->skor;
            $t = preg_replace('/[\.\-\s]+/', '', $text);

            if (stripos($t, 's3') !== false || stripos($text, 'strata3') !== false) {
                $mapping['S3'] = $skor;
            } elseif (stripos($t, 's2') !== false || stripos($text, 'strata2') !== false) {
                $mapping['S2'] = $skor;
            } elseif (stripos($t, 's1') !== false || stripos($t, 'd4') !== false || stripos($text, 'strata1') !== false || stripos($text, 'diplomaiv') !== false) {
                $mapping['S1/D4'] = $skor;
            } elseif (stripos($t, 'd3') !== false || stripos($text, 'diplomaiii') !== false) {
                $mapping['D3'] = $skor;
            } elseif (stripos($t, 'slta') !== false || stripos($text, 'sekolahlanjutan') !== false || stripos($text, 'sma') !== false) {
                $mapping['SLTA'] = $skor;
            }
        }

        if ($level && array_key_exists($level, $mapping)) {
            return $mapping[$level];
        }

        // Direct text-match fallback
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            if ($normEdu !== '' && stripos(preg_replace('/[\.\-\s]+/', '', $text), $normEdu) !== false) {
                return (float) $ins->skor;
            }
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // SKP (Penilaian Kerja) – external API
    // ─────────────────────────────────────────────────────────────

    /**
     * Fetch the kuadranKinerja string for the latest SKP year for a single NIP.
     *
     * Endpoint:  GET {SKP_API_BASE_URL}/{nip}
     * Env vars:  SKP_API_BASE_URL, SKP_API_TOKEN
     *
     * Expected response shape:
     * {
     *   "data": {
     *     "data": [
     *       { "kuadranKinerja": "BAIK", "tahun": "2024", ... },
     *       { "kuadranKinerja": "BAIK", "tahun": "2023", ... }
     *     ]
     *   }
     * }
     *
     * Strategy: pick the record with the highest "tahun", return its "kuadranKinerja".
     * Raw records are cached to pegawai.riwayat_skp; on API failure the cached value is used.
     * Returns null when the API call fails, the cache is empty, or the field is absent.
     *
     * @param  Pegawai  $pegawai  used to read/write the DB cache
     */
    public function resolveKuadranFromRecords(?array $records): ?string
    {
        if (empty($records)) {
            return null;
        }
        usort($records, fn ($a, $b) => (int) ($b['tahun'] ?? 0) - (int) ($a['tahun'] ?? 0));
        $latest = $records[0];

        return ! empty($latest['kuadranKinerja']) ? (string) $latest['kuadranKinerja'] : null;
    }

    public function fetchKuadranKinerjaSKP(string $nip, Pegawai $pegawai): ?string
    {
        $master = $this->fetchMasterPegawaiFromOkk($nip, $pegawai);
        $records = ($master !== null && ! empty($master['riwayat_skp']))
            ? $master['riwayat_skp']
            : (is_array($pegawai->riwayat_skp) ? $pegawai->riwayat_skp : []);

        $kuadran = $this->resolveKuadranFromRecords($records);
        if ($kuadran === null) {
            Log::warning("SKP API: kuadranKinerja not found for NIP {$nip}");
        }

        return $kuadran;
    }

    /**
     * Derive the nilai for a "Penilaian Kerja (SKP)" subindikator by matching
     * the kuadranKinerja string against the subindikator's instrumen entries.
     *
     * Instrumen entries look like:
     *   "a. Sangat Baik", "b. Baik", "c. Butuh Perbaikan", "d. Kurang", "e. Sangat Kurang"
     *
     * The API field kuadranKinerja contains values like:
     *   "SANGAT BAIK", "BAIK", "BUTUH PERBAIKAN", "KURANG", "SANGAT KURANG"
     *
     * Matching is done case-insensitively by checking if the instrumen text contains
     * the normalised kuadranKinerja (or vice-versa).
     *
     * @param  string|null  $kuadranKinerja  value from fetchKuadranKinerjaSKP()
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiSKPFromKuadran(?string $kuadranKinerja, $instrumens): ?float
    {
        if ($kuadranKinerja === null || $instrumens->isEmpty()) {
            return null;
        }

        // Normalize: lower-case, strip punctuation/extra spaces
        $normKuadran = strtolower(trim($kuadranKinerja));
        $normKuadran = preg_replace('/[^a-z0-9\s]+/', '', $normKuadran);
        $normKuadran = preg_replace('/\s+/', ' ', $normKuadran);

        // Pre-normalise all instrumen entries once
        $normalized = $instrumens->map(function ($ins) {
            $instrText = strtolower($ins->instrumen ?? '');
            $instrNorm = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]+/', '', $instrText)));
            // Strip leading "a. ", "b. " etc.
            $instrCore = preg_replace('/^[a-z]\s+/', '', $instrNorm);

            return ['ins' => $ins, 'norm' => $instrNorm, 'core' => $instrCore];
        });

        // Pass 1: exact match (prevents "baik" hitting "sangat baik")
        foreach ($normalized as $item) {
            if ($item['core'] === $normKuadran) {
                return (float) $item['ins']->skor;
            }
        }

        // Pass 2: substring fallback
        foreach ($normalized as $item) {
            if (str_contains($item['norm'], $normKuadran)) {
                return (float) $item['ins']->skor;
            }
        }

        Log::warning("SKP getNilaiSKPFromKuadran: no instrumen match for kuadranKinerja='{$kuadranKinerja}'");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Integritas / Moralitas – external API (hukdis)
    // ─────────────────────────────────────────────────────────────

    /**
     * Fetch riwayat hukuman disiplin for a single NIP.
     *
     * Endpoint:  GET {HUKDIS_API_BASE_URL}/rw-hukdis/{nip}
     * Env vars:  HUKDIS_API_BASE_URL  (defaults to same base as SKP)
     *            HUKDIS_API_TOKEN     (falls back to SKP_API_TOKEN)
     *
     * Returns the raw array of hukuman records, or null on failure.
     */
    public function fetchHukumanDisiplin(string $nip, ?Pegawai $pegawai = null): ?array
    {
        $targetPegawai = $pegawai ?? Pegawai::where('nip', $nip)->first();
        if ($targetPegawai) {
            $master = $this->fetchMasterPegawaiFromOkk($nip, $targetPegawai);
            if ($master !== null) {
                return $master['riwayat_hukdis'];
            }

            return is_array($targetPegawai->riwayat_hukdis) ? $targetPegawai->riwayat_hukdis : null;
        }

        return null;
    }

    /**
     * Derive the nilai for an "Integritas/Moralitas" subindikator by analysing
     * the riwayat hukuman disiplin records against instrumen scoring rules.
     *
     * Decision logic (priority: highest severity wins):
     *  e – Sedang menjalani hukuman disiplin      → today < akhirHukumTanggal
     *  d – Pernah dijatuhi hukuman disiplin berat  → jenisTingkatHukumanId = 'B', akhir within 5 yrs
     *  c – Pernah dijatuhi hukuman disiplin sedang → jenisTingkatHukumanId = 'S', akhir within 5 yrs
     *  b – Pernah dijatuhi hukuman disiplin ringan → jenisTingkatHukumanId = 'R', akhir within 5 yrs
     *  a – Tidak pernah dijatuhi hukuman disiplin  → none of the above
     *
     * Date format from API: "DD-MM-YYYY". When akhirHukumTanggal is absent it is
     * derived from hukumanTanggal + masaTahun (years) + masaBulan (months).
     *
     * @param  array|null  $hukumanRecords  raw records from fetchHukumanDisiplin()
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiIntegritasMoralitas(?array $hukumanRecords, $instrumens): ?float
    {
        if ($instrumens->isEmpty()) {
            return null;
        }

        $today = now()->startOfDay();
        $fiveYrsAgo = now()->subYears(5)->startOfDay();

        /** Parse "DD-MM-YYYY" → Carbon or null */
        $parseDate = static function (?string $d): ?\Carbon\Carbon {
            if (! $d) {
                return null;
            }
            try {
                return \Carbon\Carbon::createFromFormat('d-m-Y', trim($d))->startOfDay();
            } catch (\Exception $e) {
                return null;
            }
        };

        $sedangMenjalani = false;
        $hasBerat = false;
        $hasSedang = false;
        $hasRingan = false;

        if (is_array($hukumanRecords)) {
            foreach ($hukumanRecords as $record) {
                // Resolve akhir date; fall back to hukumanTanggal + masa
                $akhirDate = $parseDate($record['akhirHukumTanggal'] ?? null);
                if ($akhirDate === null) {
                    $mulaiDate = $parseDate($record['hukumanTanggal'] ?? null);
                    if ($mulaiDate !== null) {
                        $tahun = (int) ($record['masaTahun'] ?? 0);
                        $bulan = (int) ($record['masaBulan'] ?? 0);
                        $akhirDate = $mulaiDate->copy()->addYears($tahun)->addMonths($bulan);
                    }
                }

                if ($akhirDate === null) {
                    continue;
                }

                // Still undergoing? (akhir >= today)
                if ($akhirDate->greaterThanOrEqualTo($today)) {
                    $sedangMenjalani = true;
                }

                // Within 5-year window? (akhir > 5 years ago)
                if ($akhirDate->greaterThan($fiveYrsAgo)) {
                    $tingkat = strtoupper(trim((string) ($record['jenisTingkatHukumanId'] ?? '')));
                    if ($tingkat === 'B') {
                        $hasBerat = true;
                    } elseif ($tingkat === 'S') {
                        $hasSedang = true;
                    } elseif ($tingkat === 'R') {
                        $hasRingan = true;
                    }
                }
            }
        }

        // Determine category by severity (highest priority wins)
        if ($sedangMenjalani) {
            $category = 'sedang menjalani';
        } elseif ($hasBerat) {
            $category = 'berat';
        } elseif ($hasSedang) {
            $category = 'sedang';
        } elseif ($hasRingan) {
            $category = 'ringan';
        } else {
            $category = 'tidak pernah';
        }

        // Match against instrumen text (strip leading "a. " prefix before checking)
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            // Remove leading bullet like "a. ", "b. ", etc.
            $core = trim(preg_replace('/^[a-z][.\)]\s*/', '', $text));

            $matched = match ($category) {
                'sedang menjalani' => str_contains($core, 'sedang menjalani'),
                'berat' => str_contains($core, 'berat') && ! str_contains($core, 'menjalani'),
                'sedang' => str_contains($core, 'sedang') && ! str_contains($core, 'menjalani') && str_contains($core, 'disiplin'),
                'ringan' => str_contains($core, 'ringan'),
                'tidak pernah' => str_contains($core, 'tidak pernah'),
                default => false,
            };

            if ($matched) {
                return (float) $ins->skor;
            }
        }

        Log::warning("IntegritasMoralitas: no instrumen match for category='{$category}'");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Riwayat Jabatan – external API + DB cache
    // ─────────────────────────────────────────────────────────────

    /**
     * Fetch riwayat jabatan for a single NIP from the OKK API.
     * On success, the result is persisted to pegawai.riwayat_jabatan as cache.
     * On failure, the cached value from the DB is returned instead.
     *
     * Endpoint: GET {OKK_API_BASE_URL}/rw-jabatan/{nip}
     *
     * @param  Pegawai  $pegawai  used to read/write the DB cache
     * @return array|null raw records array, or null if both API and cache are unavailable
     */
    public function fetchRiwayatJabatan(string $nip, Pegawai $pegawai): ?array
    {
        $master = $this->fetchMasterPegawaiFromOkk($nip, $pegawai);
        if ($master !== null && ! empty($master['riwayat_jabatan'])) {
            return $master['riwayat_jabatan'];
        }

        return is_array($pegawai->riwayat_jabatan) ? $pegawai->riwayat_jabatan : null;
    }

    // ─────────────────────────────────────────────────────────────
    // Lama Jabatan – derived from riwayat jabatan
    // ─────────────────────────────────────────────────────────────

    /**
     * Derive the nilai for "Lama Jabatan" by calculating how long the employee
     * has been in the current jenjang jabatan.
     *
     * Logic:
     *  1. Find the latest record (by createdAt).
     *  2. Based on its jenisJabatan:
     *     "1" → group by eselon level (e.g. "III.a"), pick earliest tmtJabatan in group.
     *     "2" → group by jabatan fungsional jenjang keyword (Ahli Utama/Madya/Muda/Pertama,
     *            Penyelia, Mahir, Terampil, Pemula), pick earliest tmtJabatan in group.
     *     "4" → group all jenisJabatan="4" records, pick earliest tmtJabatan.
     *  3. Calculate duration from that tmtJabatan to today.
     *  4. Match against instrumen scoring rules.
     *
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiLamaJabatan(?array $riwayatJabatan, $instrumens): ?float
    {
        if (empty($riwayatJabatan) || $instrumens->isEmpty()) {
            return null;
        }

        // Find the latest record by createdAt (with tmtJabatan fallback)
        $sorted = $riwayatJabatan;
        usort($sorted, function ($a, $b) {
            $ca = $this->parseRiwayatDate($a['createdAt'] ?? null) ?? $this->parseRiwayatDate($a['tmtJabatan'] ?? null);
            $cb = $this->parseRiwayatDate($b['createdAt'] ?? null) ?? $this->parseRiwayatDate($b['tmtJabatan'] ?? null);
            if (! $ca && ! $cb) {
                return 0;
            }
            if (! $ca) {
                return 1;
            }
            if (! $cb) {
                return -1;
            }

            return $cb->gt($ca) ? 1 : ($cb->lt($ca) ? -1 : 0);
        });

        $latest = $sorted[0];
        $jenisJabatan = (string) ($latest['jenisJabatan'] ?? '');

        /**
         * Extract fungsional jenjang keyword from jabatanFungsionalNama.
         * Priority: specific multi-word phrases first, then single words.
         */
        $extractFungsionalJenjang = static function (string $nama): ?string {
            $lower = mb_strtolower($nama);
            $keywords = [
                'ahli utama',
                'ahli madya',
                'ahli muda',
                'ahli pertama',
                'penyelia',
                'mahir',
                'terampil',
                'pemula',
            ];
            foreach ($keywords as $kw) {
                if (str_contains($lower, $kw)) {
                    return $kw;
                }
            }

            return null;
        };

        // Determine the earliest tmtJabatan within the relevant group
        $earliestTmt = null;

        if ($jenisJabatan === '1') {
            // Structural: group by eselon
            $eselon = trim((string) ($latest['eselon'] ?? ''));
            if ($eselon === '') {
                // fallback: use only the latest record's tmtJabatan
                $earliestTmt = $this->parseRiwayatDate($latest['tmtJabatan'] ?? null);
            } else {
                foreach ($riwayatJabatan as $record) {
                    if ((string) ($record['jenisJabatan'] ?? '') !== '1') {
                        continue;
                    }

                    $recordEselon = strtolower(trim((string) ($record['eselon'] ?? '')));
                    $targetEselon = strtolower(trim($eselon));
                    $namaJabatan = strtolower(trim((string) ($record['namaJabatan'] ?? '')));

                    $isSpecialMatch = false;

                    if (
                        $targetEselon === 'ii.a' &&
                        (
                            str_contains($namaJabatan, 'kepala biro') ||
                            str_contains($namaJabatan, 'kepala pusat')
                        )
                    ) {
                        $isSpecialMatch = true;
                    }

                    if (
                        $targetEselon === 'iii.a' &&
                        (
                            str_contains($namaJabatan, 'kepala bagian') ||
                            str_contains($namaJabatan, 'kepala bidang')
                        )
                    ) {
                        $isSpecialMatch = true;
                    }

                    if (
                        $targetEselon === 'iv.a' &&
                        (
                            str_contains($namaJabatan, 'kepala subbidang') ||
                            str_contains($namaJabatan, 'kepala subbagian')
                        )
                    ) {
                        $isSpecialMatch = true;
                    }

                    // Jika eselon tidak cocok dan bukan jabatan khusus, skip
                    if ($recordEselon !== $targetEselon && ! $isSpecialMatch) {
                        continue;
                    }

                    $tmt = $this->parseRiwayatDate($record['tmtJabatan'] ?? null);

                    if ($tmt && ($earliestTmt === null || $tmt->lt($earliestTmt))) {
                        $earliestTmt = $tmt;
                    }
                }
            }
        } elseif ($jenisJabatan === '2') {
            // Fungsional: group by jenjang keyword
            $jenjang = $extractFungsionalJenjang((string) ($latest['jabatanFungsionalNama'] ?? ''));
            if ($jenjang === null) {
                $earliestTmt = $this->parseRiwayatDate($latest['tmtJabatan'] ?? null);
            } else {
                foreach ($riwayatJabatan as $record) {
                    if ((string) ($record['jenisJabatan'] ?? '') !== '2') {
                        continue;
                    }
                    $recordJenjang = $extractFungsionalJenjang((string) ($record['jabatanFungsionalNama'] ?? ''));
                    if ($recordJenjang !== $jenjang) {
                        continue;
                    }
                    $tmt = $this->parseRiwayatDate($record['tmtJabatan'] ?? null);
                    if ($tmt && ($earliestTmt === null || $tmt->lt($earliestTmt))) {
                        $earliestTmt = $tmt;
                    }
                }
            }
        } elseif ($jenisJabatan === '4') {
            // Pimpinan Tinggi: group all jenisJabatan=4 records
            foreach ($riwayatJabatan as $record) {
                if ((string) ($record['jenisJabatan'] ?? '') !== '4') {
                    continue;
                }
                $tmt = $this->parseRiwayatDate($record['tmtJabatan'] ?? null);
                if ($tmt && ($earliestTmt === null || $tmt->lt($earliestTmt))) {
                    $earliestTmt = $tmt;
                }
            }
        } else {
            // Unknown jenis: use latest record's own tmtJabatan
            $earliestTmt = $this->parseRiwayatDate($latest['tmtJabatan'] ?? null);
        }

        if ($earliestTmt === null) {
            Log::warning('LamaJabatan: could not determine tmtJabatan from riwayat');

            return null;
        }

        // Calculate whole completed years considering full date (day, month, year) against current date
        $today = now()->startOfDay();
        $yearsInPosition = (int) $earliestTmt->diffInYears($today);

        // Match against instrumens by checking year thresholds mentioned in the text
        // e.g. "5 tahun keatas", "3 s.d 4 tahun", "0 s.d 2 tahun"
        // Strategy: find the highest threshold the employee meets.
        // First, build a list of (minYears, maxYears|null, skor) from instrumens.
        $tiers = [];
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            $skor = (float) $ins->skor;

            // "5 tahun ke atas" / "5 tahun keatas" pattern
            if (preg_match('/(\d+)\s*tahun\s*ke\s*atas/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => PHP_INT_MAX, 'skor' => $skor];

                continue;
            }
            // "X s.d Y tahun" / "X sd Y tahun" / "X - Y tahun" pattern
            if (preg_match('/(\d+)\s*(?:s\.?\s*d\.?|sd|sampai|hingga|-)\s*(\d+)\s*tahun/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'skor' => $skor];

                continue;
            }
            // "X tahun" generic (treat as >= X)
            if (preg_match('/(\d+)\s*tahun/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => PHP_INT_MAX, 'skor' => $skor];
            }
        }

        // Sort tiers descending by min so the highest qualifying tier wins
        usort($tiers, fn ($a, $b) => $b['min'] - $a['min']);

        foreach ($tiers as $tier) {
            if ($yearsInPosition >= $tier['min'] && $yearsInPosition <= $tier['max']) {
                return $tier['skor'];
            }
        }

        Log::warning("LamaJabatan: no instrumen tier matched for yearsInPosition={$yearsInPosition}");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Keragaman Riwayat Jabatan – derived from riwayat jabatan
    // ─────────────────────────────────────────────────────────────

    /**
     * Derive the nilai for "Keragaman Riwayat Jabatan" by checking
     * whether the employee has worked across instansi, across unit kerja,
     * or only within one unit kerja.
     *
     * Logic:
     *  1. Lintas instansi  → multiple distinct satuanKerjaNama values exist.
     *  2. Lintas unit kerja → multiple distinct unorNama values exist (single instansi).
     *  3. 1 unit kerja      → all records share the same satuanKerjaNama and unorNama.
     *
     * Priority: lintas instansi > lintas unit kerja > satu unit kerja.
     *
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiKeragamanRiwayatJabatan(?array $riwayatJabatan, $instrumens): ?float
    {
        if (empty($riwayatJabatan) || $instrumens->isEmpty()) {
            return null;
        }

        $satuanKerjas = array_unique(array_filter(array_map(
            fn ($r) => strtolower(trim((string) ($r['satuanKerjaNama'] ?? ''))),
            $riwayatJabatan
        )));

        $unorNamas = array_unique(array_filter(array_map(
            fn ($r) => strtolower(trim((string) ($r['unorNama'] ?? ''))),
            $riwayatJabatan
        )));

        $lintasInstansi = count($satuanKerjas) > 1;
        $lintasUnitKerja = count($unorNamas) > 1;

        if ($lintasInstansi) {
            $category = 'instansi';
        } elseif ($lintasUnitKerja) {
            $category = 'unit kerja';
        } else {
            $category = '1 unit kerja';
        }

        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            $core = trim(preg_replace('/^[a-z][.\)]\s*/u', '', $text));

            $matched = match ($category) {
                'instansi' => str_contains($core, 'instansi'),
                'unit kerja' => str_contains($core, 'unit kerja') && ! str_contains($core, 'instansi') && ! str_contains($core, '1 unit'),
                '1 unit kerja' => str_contains($core, '1 unit') || (str_contains($core, 'unit kerja') && str_contains($core, 'hanya')),
                default => false,
            };

            if ($matched) {
                return (float) $ins->skor;
            }
        }

        Log::warning("KeragamanRiwayatJabatan: no instrumen match for category='{$category}'");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Penugasan dalam Tim Kerja / Penugasan Dalam Jabatan Nondefinitif
    // ─────────────────────────────────────────────────────────────

    private function getLatestAcceptedPengajuanScore(
        string $pegawaiId,
        string $subindikatorId,
        ?\Carbon\Carbon $minTanggalSk = null
    ): ?float {
        $query = \App\Models\PengajuanPenilaian::with('instrumen')
            ->where('pegawai_id', $pegawaiId)
            ->where('subindikator_id', $subindikatorId)
            ->where('status', 'Diterima')
            ->orderByDesc('created_at');

        if ($minTanggalSk !== null) {
            $minDateStr = $minTanggalSk->toDateString();
            $query->where(function ($q) use ($minDateStr) {
                $q->where(function ($sub) use ($minDateStr) {
                    $sub->whereNotNull('masa_berlaku_selesai')
                        ->whereDate('masa_berlaku_selesai', '>=', $minDateStr);
                })->orWhere(function ($sub) use ($minDateStr) {
                    $sub->whereNull('masa_berlaku_mulai')
                        ->whereNull('masa_berlaku_selesai')
                        ->whereDate('tanggal_sk', '>=', $minDateStr);
                });
            });
        }

        $pengajuan = $query->first();
        if (! $pengajuan || ! $pengajuan->instrumen) {
            return 0.0;
        }

        return (float) $pengajuan->instrumen->skor;
    }

    /**
     * Build sertifikasi records from accepted PengajuanPenilaian entries for a subindikator.
     * Sertifikasi pulled from external API is stored for display only and must be
     * submitted & approved by admin via PengajuanPenilaian before counting toward score.
     */
    private function getApprovedSertifikasiRecords(string $pegawaiId, string $subindikatorId): array
    {
        $approved = PengajuanPenilaian::where('pegawai_id', $pegawaiId)
            ->where('subindikator_id', $subindikatorId)
            ->where('status', 'Diterima')
            ->get();

        $records = [];
        foreach ($approved as $item) {
            $tglSertifikat = $item->tanggal_sk instanceof \Carbon\CarbonInterface
                ? $item->tanggal_sk->format('d-m-Y')
                : ($item->tanggal_sk ? date('d-m-Y', strtotime((string) $item->tanggal_sk)) : null);

            $tglSelesai = $item->masa_berlaku_selesai instanceof \Carbon\CarbonInterface
                ? $item->masa_berlaku_selesai->format('d-m-Y')
                : ($item->masa_berlaku_selesai ? date('d-m-Y', strtotime((string) $item->masa_berlaku_selesai)) : null);

            $records[] = [
                'jenisKursusSertifikat' => 'Sertifikasi',
                'tanggalSertifikat' => $tglSertifikat,
                'masaBerlakuSertSelesai' => $tglSelesai,
            ];
        }

        return $records;
    }

    /**
     * Immediately recalculate and persist the "Diklat Kepemimpinan/Keahlian/Penjenjangan"
     * score in penilaians for a single pegawai (e.g., right after Admin approves a sertifikasi submission).
     */
    public function recalculateDiklatKepemimpinanForPegawai(Pegawai $pegawai, SubIndikator $subindikator): ?array
    {
        if (KotakTalentaCutoffService::isCutoffPassed()) {
            return null;
        }

        $subindikator->loadMissing('instrumens');
        $instrumens = $subindikator->instrumens ?? collect();
        if ($instrumens->isEmpty()) {
            return null;
        }

        $approvedSertifikasi = $this->getApprovedSertifikasiRecords((string) $pegawai->id, (string) $subindikator->id);
        $nilai = $this->getNilaiDiklatKepemimpinan(
            is_array($pegawai->riwayat_diklat) ? $pegawai->riwayat_diklat : [],
            $approvedSertifikasi,
            $instrumens,
            is_array($pegawai->riwayat_pengembangan_kompetensi) ? $pegawai->riwayat_pengembangan_kompetensi : []
        );

        if ($nilai === null) {
            return null;
        }

        $bobot = (float) ($subindikator->bobot ?? 0);
        $hasil = $this->computeHasil($nilai, $bobot, false, false, null);

        $penRec = Penilaian::where('pegawai_id', $pegawai->id)->first();
        if (! $penRec) {
            $penRec = new Penilaian;
            $penRec->pegawai_id = $pegawai->id;
            $penData = [];
        } else {
            $penData = is_array($penRec->penilaian) ? $penRec->penilaian : [];
        }

        $scoreEntry = [
            'nilai' => round($nilai, 2),
            'hasil' => round($hasil, 2),
        ];
        $penData[$subindikator->id] = $scoreEntry;
        $penRec->penilaian = $penData;
        $penRec->save();

        return $scoreEntry;
    }

    /**
     * Derive the nilai for "Penugasan dalam Tim Kerja" from latest accepted
     * pengajuan_penilaian within the last 2 years, then map to instrumen skor.
     */
    public function getNilaiPenugasanTimKerja(string $pegawaiId, string $subindikatorId): ?float
    {
        return $this->getLatestAcceptedPengajuanScore(
            $pegawaiId,
            $subindikatorId,
            now()->subYears(2)->startOfDay()
        );
    }

    /**
     * Derive the nilai for "Penugasan Dalam Jabatan Nondefinitif" from the
     * latest accepted pengajuan_penilaian and its instrumen score.
     */
    public function getNilaiPenugasanJabatanNondefinitif(string $pegawaiId, string $subindikatorId): ?float
    {
        return $this->getLatestAcceptedPengajuanScore($pegawaiId, $subindikatorId);
    }

    /**
     * Derive the nilai for "Penghargaan atas Capaian Kinerja" from accepted
     * pengajuan_penilaian.
     * Durasi tahun ditentukan secara dinamis berdasarkan teks instrumen
     * (misalnya: "dalam 5 tahun terakhir", regex /(\d+)\s*tahun/i), bukan di-hardcode.
     * Mengambil pengajuan berstatus 'Diterima' yang tanggal_sk masih dalam kurun waktu berlaku
     * dan memilih skor instrumen tertinggi (atau 0.0 jika tidak ada).
     */
    public function getNilaiPenghargaanCapaianKinerja(string $pegawaiId, string $subindikatorId): ?float
    {
        $todayStr = now()->endOfDay()->toDateString();

        $pengajuans = \App\Models\PengajuanPenilaian::with('instrumen')
            ->where('pegawai_id', $pegawaiId)
            ->where('subindikator_id', $subindikatorId)
            ->where('status', 'Diterima')
            ->whereNotNull('tanggal_sk')
            ->whereDate('tanggal_sk', '<=', $todayStr)
            ->orderByDesc('tanggal_sk')
            ->orderByDesc('created_at')
            ->get();

        $highestSkor = null;

        foreach ($pengajuans as $pengajuan) {
            if (! $pengajuan->instrumen) {
                continue;
            }

            $instrumenText = $pengajuan->instrumen->instrumen ?? $pengajuan->instrumen->nama ?? '';
            $years = null;
            if (preg_match('/(\d+)\s*tahun/i', $instrumenText, $matches)) {
                $years = (int) $matches[1];
            }

            $tanggalSkStr = $pengajuan->tanggal_sk instanceof \Carbon\CarbonInterface
                ? $pengajuan->tanggal_sk->toDateString()
                : date('Y-m-d', strtotime((string) $pengajuan->tanggal_sk));

            // Jika instrumen menentukan batasan tahun (misalnya: "dalam 5 tahun terakhir")
            if ($years !== null && $years > 0) {
                $minDate = now()->subYears($years)->startOfDay()->toDateString();
                if ($tanggalSkStr < $minDate) {
                    continue; // Lewati karena sudah kedaluwarsa sesuai ketentuan tahun instrumen
                }
            }

            $skor = (float) $pengajuan->instrumen->skor;
            if ($highestSkor === null || $skor > $highestSkor) {
                $highestSkor = $skor;
            }
        }

        return $highestSkor ?? 0.0;
    }

    /**
     * Derive the nilai for "Umpan Balik 360 Derajat" from pegawai's riwayat_umpan_balik
     * and its instrumen score tiers (via UmpanBalik360Service).
     */
    public function getNilaiUmpanBalik360(?array $riwayat, $instrumens): ?float
    {
        if (empty($riwayat)) {
            return null;
        }

        $sorted = $riwayat;
        usort($sorted, fn ($a, $b) => strcmp($b['periode'] ?? '', $a['periode'] ?? ''));
        $latest = $sorted[0] ?? null;

        if (! $latest || ! isset($latest['nilai_akhir'])) {
            return null;
        }

        $nilai360 = (float) $latest['nilai_akhir'];
        $hasInstrumen = $instrumens && ($instrumens instanceof \Illuminate\Support\Collection ? $instrumens->isNotEmpty() : ! empty($instrumens));

        if (! $hasInstrumen) {
            return $nilai360;
        }

        return (new UmpanBalik360Service)->resolveNilaiFromInstrumen($nilai360, $instrumens) ?? $nilai360;
    }

    // ─────────────────────────────────────────────────────────────
    // Pengembangan Kompetensi – external API (rw-kursus) + DB cache
    // ─────────────────────────────────────────────────────────────

    private function parseRiwayatDate(?string $value): ?\Carbon\Carbon
    {
        if (! $value) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        foreach (['d-m-Y', 'Y-m-d H:i:s', 'Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = \Carbon\Carbon::createFromFormat($format, $value);
                if ($date !== false) {
                    return $date->startOfDay();
                }
            } catch (\Exception $e) {
                // Try the next format.
            }
        }

        try {
            return \Carbon\Carbon::parse($value)->startOfDay();
        } catch (\Exception $e) {
            return null;
        }
    }

    private function formatRiwayatDate(?string $value): ?string
    {
        $date = $this->parseRiwayatDate($value);

        return $date ? $date->format('d-m-Y') : null;
    }

    private function fetchRiwayatPengembanganKompetensiSeminar(string $nip): ?array
    {
        $baseUrl = rtrim(env('CMB_API_URL', 'http://localhost:8000/api'), '/');
        $token = env('CMB_API_TOKEN', '');

        try {
            $headers = $this->buildHeaders($token);
            $headers['Accept'] = 'application/json';
            $response = Http::withHeaders($headers)
                ->withOptions([
                    'verify' => false,
                ])
                ->get("{$baseUrl}/seminar/nip/{$nip}");

            if (! $response->successful()) {
                Log::warning("Seminar API non-success for NIP {$nip}", ['status' => $response->status()]);

                return null;
            }

            $body = $response->json();
            $records = data_get($body, 'data') ?? [];

            if (! is_array($records)) {
                Log::warning("Seminar API: unexpected payload for NIP {$nip}", ['body' => $body]);

                return null;
            }

            $formatted = [];
            foreach ($records as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $sertifikatUrl = trim((string) ($record['sertifikat'] ?? ''));
                $path = [];
                if ($sertifikatUrl !== '') {
                    $path['seminar'] = [
                        'slug' => 'seminar',
                        'dok_id' => (string) ($record['id'] ?? ''),
                        'object' => $sertifikatUrl,
                        'dok_uri' => $sertifikatUrl,
                        'dok_nama' => 'Dok Sertifikat Seminar',
                    ];
                }

                $tanggalMulai = $this->formatRiwayatDate($record['tanggal_mulai'] ?? null);
                $tanggalSelesai = $this->formatRiwayatDate($record['tanggal_selesai'] ?? null);
                $approvedAt = $this->formatRiwayatDate($record['approved_at'] ?? null);
                $tahunKursus = $this->parseRiwayatDate($record['tanggal_selesai'] ?? $record['tanggal_mulai'] ?? null)?->format('Y');

                $formatted[] = [
                    'id' => $record['id'] ?? null,
                    'path' => $path,
                    'idPns' => null,
                    'nipBaru' => (string) ($record['nip'] ?? ''),
                    'nipLama' => '',
                    'createdAt' => $approvedAt,
                    'jumlahJam' => (float) ($record['jumlah_jp'] ?? 0),
                    'updatedAt' => $approvedAt,
                    'namaKursus' => (string) ($record['nama_kegiatan'] ?? ''),
                    'tahunKursus' => $tahunKursus,
                    'noSertipikat' => (string) ($record['nomor_sertifikat'] ?? ''),
                    'jenisDiklatId' => null,
                    'jenisKursusId' => null,
                    'tanggalKursus' => $tanggalMulai,
                    'jenisKursusNama' => 'Seminar',
                    'tanggalSelesaiKursus' => $tanggalSelesai,
                    'jenisKursusSertifikat' => 'Seminar',
                    'institusiPenyelenggara' => (string) ($record['penyelenggara'] ?? ''),
                    'seminarLokasi' => $record['lokasi'] ?? null,
                    'seminarDeskripsi' => $record['deskripsi'] ?? null,
                    'seminarRumpunJabatan' => $record['rumpun_jabatan'] ?? null,
                    'seminarSertifikat' => $record['sertifikat'] ?? null,
                ];
            }

            return $formatted;
        } catch (\Exception $e) {
            Log::error("Seminar API error for NIP {$nip}: ".$e->getMessage());

            return null;
        }
    }

    private function fetchRiwayatPengembanganKompetensiKegiatanPegawai(string $nip): ?array
    {
        $baseUrl = rtrim(env('NUSA_API_URL', 'https://nusa-be.dpd.go.id/api'), '/');
        $token = env('NUSA_API_TOKEN', '');

        try {
            $headers = $this->buildHeaders($token);
            $headers['Accept'] = 'application/json';
            $response = Http::withHeaders($headers)
                ->withOptions([
                    'verify' => false,
                ])
                ->get("{$baseUrl}/kegiatan-pegawai", [
                    'nip' => $nip,
                    'with_pagination' => 'false',
                    'with_isi_form' => 'false',
                ]);

            if (! $response->successful()) {
                Log::warning("KegiatanPegawai API non-success for NIP {$nip}", ['status' => $response->status()]);

                return null;
            }

            $body = $response->json();
            $records = data_get($body, 'data') ?? [];

            if (! is_array($records)) {
                Log::warning("KegiatanPegawai API: unexpected payload for NIP {$nip}", ['body' => $body]);

                return null;
            }

            $formatted = [];
            foreach ($records as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $sertifikatUrl = trim((string) ($record['link_sertifikat'] ?? ''));
                $path = [];
                if ($sertifikatUrl !== '') {
                    $path['kegiatan_pegawai'] = [
                        'slug' => 'kegiatan_pegawai',
                        'dok_id' => (string) ($record['id'] ?? ''),
                        'object' => $sertifikatUrl,
                        'dok_uri' => $sertifikatUrl,
                        'dok_nama' => 'Dok Sertifikat Kegiatan Pegawai',
                    ];
                }

                $tanggalMulai = $this->formatRiwayatDate(data_get($record, 'kegiatan.tanggal'));
                $tanggalSelesai = $this->formatRiwayatDate(data_get($record, 'kegiatan.tanggal'));
                $approvedAt = $this->formatRiwayatDate($record['signed_at'] ?? $record['created_at'] ?? null);
                $tahunKursus = $this->parseRiwayatDate(data_get($record, 'kegiatan.tanggal'))?->format('Y');

                $formatted[] = [
                    'id' => $record['id'] ?? null,
                    'path' => $path,
                    'idPns' => null,
                    'nipBaru' => (string) ($record['nip'] ?? ''),
                    'nipLama' => '',
                    'createdAt' => $approvedAt,
                    'jumlahJam' => $this->resolveKegiatanPegawaiJumlahJp($record),
                    'updatedAt' => $approvedAt,
                    'namaKursus' => (string) (data_get($record, 'kegiatan.nama_kegiatan').': '.data_get($record, 'kegiatan.judul_tema') ?? ''),
                    'tahunKursus' => $tahunKursus,
                    'noSertipikat' => (string) ($record['nomor_sertifikat'] ?? ''),
                    'jenisDiklatId' => null,
                    'jenisKursusId' => null,
                    'tanggalKursus' => $tanggalMulai,
                    'jenisKursusNama' => (string) (data_get($record, 'kegiatan.jenis_kegiatan') ?? 'Webinar'),
                    'tanggalSelesaiKursus' => $tanggalSelesai,
                    'jenisKursusSertifikat' => (string) (data_get($record, 'kegiatan.jenis_kegiatan') ?? 'Webinar'),
                    'institusiPenyelenggara' => (string) (data_get($record, 'kegiatan.penyelenggara') ?? 'Sekretariat Jenderal DPD RI'),
                    'seminarLokasi' => data_get($record, 'kegiatan.tempat'),
                    'seminarDeskripsi' => data_get($record, 'kegiatan.deskripsi'),
                    'seminarRumpunJabatan' => null,
                    'seminarSertifikat' => $sertifikatUrl,
                ];
            }

            return $formatted;
        } catch (\Exception $e) {
            Log::error("KegiatanPegawai API error for NIP {$nip}: ".$e->getMessage());

            return null;
        }
    }

    /**
     * Resolve JP (jumlahJam) for a kegiatan-pegawai record.
     * Falls back to calculating duration from jam_mulai and jam_selesai (1 JP = 90 minutes)
     * when jumlah_jp is null, empty, or 0.
     */
    private function resolveKegiatanPegawaiJumlahJp(array $record): float
    {
        $rawJp = $record['jumlah_jp'] ?? data_get($record, 'kegiatan.jumlah_jp');
        if ($rawJp !== null && $rawJp !== '' && is_numeric($rawJp) && (float) $rawJp > 0) {
            return (float) $rawJp;
        }

        $jamMulai = $record['jam_mulai'] ?? data_get($record, 'kegiatan.jam_mulai');
        $jamSelesai = $record['jam_selesai'] ?? data_get($record, 'kegiatan.jam_selesai');

        if (empty($jamMulai) || empty($jamSelesai)) {
            return 0.0;
        }

        try {
            $mulaiStr = str_replace('.', ':', trim((string) $jamMulai));
            $selesaiStr = str_replace('.', ':', trim((string) $jamSelesai));

            $mulai = \Carbon\Carbon::parse($mulaiStr);
            $selesai = \Carbon\Carbon::parse($selesaiStr);

            if ($selesai->lessThanOrEqualTo($mulai)) {
                return 0.0;
            }

            $minutes = $mulai->diffInMinutes($selesai);

            return round($minutes / 90, 2);
        } catch (\Exception $e) {
            return 0.0;
        }
    }

    private function getRiwayatPengembanganKompetensiRecordKey(array $record): string
    {
        $noSertipikat = trim((string) ($record['noSertipikat'] ?? ''));
        if ($noSertipikat !== '' && $noSertipikat !== '-') {
            return 'sertifikat:'.mb_strtolower($noSertipikat);
        }

        $id = trim((string) ($record['seminarId'] ?? $record['id'] ?? ''));
        if ($id !== '') {
            return 'id:'.mb_strtolower($id);
        }

        $nama = trim((string) ($record['namaKursus'] ?? ''));
        $tanggal = trim((string) ($record['tanggalSelesaiKursus'] ?? $record['tanggalKursus'] ?? ''));
        $institusi = trim((string) ($record['institusiPenyelenggara'] ?? ''));

        return 'hash:'.md5(mb_strtolower($nama.'|'.$tanggal.'|'.$institusi));
    }

    private function mergeRiwayatPengembanganKompetensiRecords(array ...$recordSets): array
    {
        $merged = [];
        $seen = [];

        foreach ($recordSets as $records) {
            foreach ($records as $record) {
                if (! is_array($record)) {
                    continue;
                }

                $key = $this->getRiwayatPengembanganKompetensiRecordKey($record);
                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $merged[] = $record;
            }
        }

        return $merged;
    }

    private function recordApiHitProgress(string $apiName, string $nip): void
    {
        try {
            $latest = DB::table('penilaian_sync_sessions')->latest('id')->first();
            if ($latest) {
                DB::table('penilaian_sync_sessions')
                    ->where('id', $latest->id)
                    ->update([
                        'completed_api_calls' => DB::raw('completed_api_calls + 1'),
                        'last_api_name' => "{$apiName} (NIP {$nip})",
                        'updated_at' => now(),
                    ]);
            }
        } catch (\Throwable $e) {
            // Silently ignore tracking errors
        }
    }

    public static function isDiklatFungsionalRecord(array $record): bool
    {
        $rawId = $record['jenisDiklatId'] ?? null;
        if ($rawId !== null && trim((string) $rawId) !== '' && is_numeric($rawId) && (int) $rawId === 2) {
            return true;
        }

        if (strtoupper(trim((string) ($record['jenisDiklat'] ?? ''))) === 'DIKLAT FUNGSIONAL') {
            return true;
        }

        return strtoupper(trim((string) ($record['jenisKursusSertifikat'] ?? ''))) === 'DIKLAT FUNGSIONAL';
    }

    private function persistRiwayatPengembanganKompetensiCache(Pegawai $pegawai, array $records): array
    {
        $existingDiklatRecords = is_array($pegawai->riwayat_diklat)
            ? $pegawai->riwayat_diklat
            : [];

        $diklatFungsionalRecords = [];
        $pengembanganRecords = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            if ($this->isDiklatFungsionalRecord($record)) {
                $diklatFungsionalRecords[] = $record;

                continue;
            }

            $pengembanganRecords[] = $record;
        }

        $pegawai->riwayat_pengembangan_kompetensi = $pengembanganRecords;
        if (! empty($diklatFungsionalRecords)) {
            $pegawai->riwayat_diklat = $this->mergeRiwayatPengembanganKompetensiRecords(
                $existingDiklatRecords,
                $diklatFungsionalRecords
            );
        }
        $pegawai->saveQuietly();

        return $pengembanganRecords;
    }

    /**
     * Fetch riwayat kursus / pengembangan kompetensi for a single NIP.
     *
     * Endpoint:  GET {OKK_API_BASE_URL}/rw-kursus/{nip}
     * Env vars:  OKK_API_BASE_URL, OKK_API_TOKEN
     *
     * On success the raw records array is persisted to
     * pegawai.riwayat_pengembangan_kompetensi as a DB cache.
     * On failure the cached value is returned instead.
     *
     * @param  Pegawai  $pegawai  used to read/write the DB cache
     * @return array|null raw records array, or null if both API and cache are unavailable
     */
    public function fetchRiwayatPengembanganKompetensi(string $nip, Pegawai $pegawai): ?array
    {
        $master = $this->fetchMasterPegawaiFromOkk($nip, $pegawai);
        $kursusRecords = $master !== null ? $master['kursus'] : null;

        $seminarRecords = $this->fetchRiwayatPengembanganKompetensiSeminar($nip);
        $kegiatanPegawaiRecords = $this->fetchRiwayatPengembanganKompetensiKegiatanPegawai($nip);

        if ($kursusRecords === null && $seminarRecords === null && $kegiatanPegawaiRecords === null) {
            if (! is_array($pegawai->riwayat_pengembangan_kompetensi)) {
                return null;
            }

            return $this->persistRiwayatPengembanganKompetensiCache(
                $pegawai,
                $pegawai->riwayat_pengembangan_kompetensi
            );
        }

        $cachedRecords = is_array($pegawai->riwayat_pengembangan_kompetensi)
            ? $pegawai->riwayat_pengembangan_kompetensi
            : [];

        $recordSets = [
            $kursusRecords ?? [],
            $seminarRecords ?? [],
            $kegiatanPegawaiRecords ?? [],
        ];

        if ($kursusRecords === null || $seminarRecords === null || $kegiatanPegawaiRecords === null) {
            $recordSets[] = $cachedRecords;
        }

        $mergedRecords = $this->mergeRiwayatPengembanganKompetensiRecords(...$recordSets);

        if (empty($mergedRecords) && is_array($pegawai->riwayat_pengembangan_kompetensi) && ! empty($pegawai->riwayat_pengembangan_kompetensi)) {
            return $pegawai->riwayat_pengembangan_kompetensi;
        }

        return $this->persistRiwayatPengembanganKompetensiCache($pegawai, $mergedRecords);
    }

    /**
     * Derive the nilai for "Pengembangan Kompetensi" by counting training records
     * completed within the last 3 years and matching the count against instrumen
     * scoring tiers.
     *
     * Instrumen tiers expected (example):
     *   a. ...8 kali atau lebih     → count >= 8
     *   b. ...6-8 kali              → 6 <= count <= 7
     *   c. ...4-6 kali              → 4 <= count <= 5
     *   d. ...1-3 kali              → 1 <= count <= 3
     *   e. ...0 kali                → count == 0
     *
     * A record is counted when its tanggalSelesaiKursus (falling back to
     * tanggalKursus) can be parsed and falls within the last 3 years.
     *
     * @param  array|null  $riwayat  raw records from fetchRiwayatPengembanganKompetensi()
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiPengembanganKompetensi(?array $riwayat, $instrumens): ?float
    {
        if ($instrumens->isEmpty()) {
            return null;
        }

        /** Parse "DD-MM-YYYY" → Carbon or null */
        $parseDate = static function (?string $d): ?\Carbon\Carbon {
            if (! $d) {
                return null;
            }
            try {
                return \Carbon\Carbon::createFromFormat('d-m-Y', trim($d))->startOfDay();
            } catch (\Exception $e) {
                return null;
            }
        };

        $threeYearsAgo = now()->subYears(3)->startOfDay();
        $count = 0;

        if (is_array($riwayat)) {
            // Deduplicate by noSertipikat: if multiple records share the same
            // non-empty noSertipikat value, only the first occurrence is kept.
            $seen = [];
            $dedupedRiwayat = [];
            foreach ($riwayat as $record) {
                $noSert = trim((string) ($record['noSertipikat'] ?? ''));
                if ($noSert !== '' && $noSert !== '-') {
                    if (isset($seen[$noSert])) {
                        continue; // duplicate certificate number – skip
                    }
                    $seen[$noSert] = true;
                }
                $dedupedRiwayat[] = $record;
            }

            foreach ($dedupedRiwayat as $record) {
                // Exclude DIKLAT FUNGSIONAL – counted separately under Diklat scoring
                if (self::isDiklatFungsionalRecord($record)) {
                    continue;
                }

                // Prefer tanggalSelesaiKursus, fall back to tanggalKursus
                $dateStr = $record['tanggalSelesaiKursus'] ?? null;
                if (empty($dateStr)) {
                    $dateStr = $record['tanggalKursus'] ?? null;
                }

                $date = $parseDate($dateStr);

                // Count if date is within the last 3 years (inclusive of boundary)
                if ($date !== null && $date->greaterThanOrEqualTo($threeYearsAgo)) {
                    $count++;
                }
            }
        }

        // Parse instrumens into tiers: [min, max, skor]
        // Patterns handled:
        //   "N kali atau lebih"  → min=N, max=INF
        //   "N-M kali" or "N s.d M kali" → min=N, max=M
        //   "0 kali"            → min=0, max=0
        $tiers = [];
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            $skor = (float) $ins->skor;

            // "N atau lebih" pattern
            if (preg_match('/(\d+)\s*kali\s*atau\s*lebih/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => PHP_INT_MAX, 'skor' => $skor];

                continue;
            }

            // "N-M kali" or "N s.d M kali" or "N sd M kali"
            if (preg_match('/(\d+)\s*[-–]\s*(\d+)\s*kali/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'skor' => $skor];

                continue;
            }
            if (preg_match('/(\d+)\s*(?:s\.?\s*d\.?|sd|sampai)\s*(\d+)\s*kali/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'skor' => $skor];

                continue;
            }

            // "0 kali" exact zero
            if (preg_match('/\b0\s*kali\b/u', $text)) {
                $tiers[] = ['min' => 0, 'max' => 0, 'skor' => $skor];
            }
        }

        // Sort descending by min so the highest-threshold tier is checked first.
        // This ensures "8 atau lebih" wins over "6-8" when count == 8.
        usort($tiers, fn ($a, $b) => $b['min'] - $a['min']);

        foreach ($tiers as $tier) {
            if ($count >= $tier['min'] && $count <= $tier['max']) {
                return $tier['skor'];
            }
        }

        Log::warning("PengembanganKompetensi: no instrumen tier matched for count={$count}");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Diklat Kepemimpinan/Keahlian/Penjenjangan – API rw-diklat + rw-sertifikasi
    // ─────────────────────────────────────────────────────────────

    /**
     * Fetch riwayat diklat struktural for a single NIP from the OKK API.
     * On success the raw (de-duplicated) records are persisted to
     * pegawai.riwayat_diklat as a DB cache.
     * On failure the cached value is returned instead.
     *
     * Endpoint:  GET {OKK_API_BASE_URL}/rw-diklat/{nip}
     * De-duplication: records sharing the same non-empty `nomor` are collapsed
     * to a single entry.
     *
     * @param  Pegawai  $pegawai  used to read/write the DB cache
     * @return array|null de-duplicated records, or null if both API and cache are unavailable
     */
    public function fetchRiwayatDiklatStruktural(string $nip, Pegawai $pegawai): ?array
    {
        $master = $this->fetchMasterPegawaiFromOkk($nip, $pegawai);
        if ($master !== null && ! empty($master['riwayat_diklat'])) {
            return $master['riwayat_diklat'];
        }

        return is_array($pegawai->riwayat_diklat) ? $pegawai->riwayat_diklat : null;
    }

    /**
     * Fetch riwayat sertifikasi for a single NIP from the OKK apps-peta master API.
     * On success the raw (de-duplicated) records are persisted to
     * pegawai.riwayat_sertifikasi as a DB cache.
     * On failure the cached value is returned instead.
     *
     * @param  Pegawai  $pegawai  used to read/write the DB cache
     * @return array|null de-duplicated records, or null if both API and cache are unavailable
     */
    public function fetchRiwayatSertifikasi(string $nip, Pegawai $pegawai): ?array
    {
        $master = $this->fetchMasterPegawaiFromOkk($nip, $pegawai);
        if ($master !== null && ! empty($master['riwayat_sertifikasi'])) {
            return $master['riwayat_sertifikasi'];
        }

        return is_array($pegawai->riwayat_sertifikasi) ? $pegawai->riwayat_sertifikasi : null;
    }

    /**
     * Derive the nilai for "Diklat Kepemimpinan/Keahlian/Penjenjangan" by
     * combining:
     * 1) non-fungsional diklat records (all records, no year filter),
     * 2) non-fungsional sertifikasi records (records whose tanggalSertifikat or masaBerlakuSertSelesai falls within the last 3 years / not more than 3 years ago),
     * 3) diklat fungsional records from kursus/diklat/sertifikasi (all records, no date filter since validity is lifetime),
     * then matching the combined total against instrumen scoring tiers.
     *
     * Counting rules:
     *  - Diklat non-fungsional: count all de-duplicated records regardless of year.
     *  - Sertifikasi non-fungsional: count records where tanggalSertifikat >= 3 years ago OR masaBerlakuSertSelesai >= 3 years ago.
     *  - Diklat Fungsional: count all records without checking tanggalSertifikat (lifetime validity).
     *  - Total = count(diklat non-fungsional) + count(sertifikasi non-fungsional within 3 years) + count(diklat fungsional).
     *
     * Instrumen tier examples:
     *   "a. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 3 kali atau lebih"
     *   "b. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 1-2 kali"
     *   "c. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 0 kali"
     *
     * @param  array|null  $riwayatDiklat  de-duplicated records from fetchRiwayatDiklatStruktural()
     * @param  array|null  $riwayatSertifikasi  de-duplicated records from fetchRiwayatSertifikasi()
     * @param  \Illuminate\Support\Collection  $instrumens
     */
    public function getNilaiDiklatKepemimpinan(
        ?array $riwayatDiklat,
        ?array $riwayatSertifikasi,
        $instrumens,
        ?array $riwayatKursus = null
    ): ?float {
        if ($instrumens->isEmpty()) {
            return null;
        }

        /** Parse "DD-MM-YYYY" → Carbon or null */
        $parseDate = static function (?string $d): ?\Carbon\Carbon {
            if (! $d) {
                return null;
            }
            try {
                return \Carbon\Carbon::createFromFormat('d-m-Y', trim($d))->startOfDay();
            } catch (\Exception $e) {
                try {
                    return \Carbon\Carbon::parse(trim($d))->startOfDay();
                } catch (\Exception $e2) {
                    return null;
                }
            }
        };

        // Count only non-fungsional diklat records (no year restriction)
        $diklatCount = 0;
        if (is_array($riwayatDiklat)) {
            foreach ($riwayatDiklat as $record) {
                if (! is_array($record) || $this->isDiklatFungsionalRecord($record)) {
                    continue;
                }
                $diklatCount++;
            }
        }

        // Count sertifikasi records within the last 3 years (excluding diklat fungsional)
        // Also considers masaBerlakuSertSelesai: if masaBerlakuSertSelesai is not older than 3 years, it is still counted
        $threeYearsAgo = now()->subYears(3)->startOfDay();
        $sertifikasiCount = 0;

        if (is_array($riwayatSertifikasi)) {
            foreach ($riwayatSertifikasi as $record) {
                if (! is_array($record) || $this->isDiklatFungsionalRecord($record)) {
                    continue;
                }
                $tglSertifikat = $parseDate($record['tanggalSertifikat'] ?? $record['tanggal_sertifikat'] ?? null);
                $tglSelesai = $parseDate($record['masaBerlakuSertSelesai'] ?? $record['masa_berlaku_sert_selesai'] ?? null);

                $isTanggalValid = ($tglSertifikat !== null && $tglSertifikat->greaterThanOrEqualTo($threeYearsAgo));
                $isMasaBerlakuValid = ($tglSelesai !== null && $tglSelesai->greaterThanOrEqualTo($threeYearsAgo));

                if ($isTanggalValid || $isMasaBerlakuValid) {
                    $sertifikasiCount++;
                }
            }
        }

        // Count riwayat diklat fungsional records (all records, lifetime validity / no tanggalSertifikat filter)
        $diklatFungsionalCount = 0;
        $riwayatFungsional = [];
        $seenFungsional = [];

        $appendFungsionalRecord = static function (array $record) use (&$riwayatFungsional, &$seenFungsional): void {
            if (empty($record)) {
                return;
            }

            $key = md5((string) $record['__fungsional_key']);
            if (isset($seenFungsional[$key])) {
                return;
            }

            $seenFungsional[$key] = true;
            $riwayatFungsional[] = $record;
        };

        if (is_array($riwayatKursus)) {
            foreach ($riwayatKursus as $record) {
                if (! is_array($record) || ! $this->isDiklatFungsionalRecord($record)) {
                    continue;
                }

                $record['__fungsional_key'] = $this->getRiwayatPengembanganKompetensiRecordKey($record);
                $appendFungsionalRecord($record);
            }
        }

        if (is_array($riwayatDiklat)) {
            foreach ($riwayatDiklat as $record) {
                if (! is_array($record) || ! $this->isDiklatFungsionalRecord($record)) {
                    continue;
                }

                $record['__fungsional_key'] = $this->getRiwayatPengembanganKompetensiRecordKey($record);
                $appendFungsionalRecord($record);
            }
        }

        if (is_array($riwayatSertifikasi)) {
            foreach ($riwayatSertifikasi as $record) {
                if (! is_array($record) || ! $this->isDiklatFungsionalRecord($record)) {
                    continue;
                }

                $record['__fungsional_key'] = $this->getRiwayatPengembanganKompetensiRecordKey($record);
                $appendFungsionalRecord($record);
            }
        }

        foreach ($riwayatFungsional as $record) {
            $diklatFungsionalCount++;
        }

        $totalCount = $diklatCount + $sertifikasiCount + $diklatFungsionalCount;

        // Parse instrumens into tiers: [min, max, skor]
        // Patterns handled:
        //   "N kali atau lebih"  → min=N, max=INF
        //   "N-M kali" or "N s.d M kali" → min=N, max=M
        //   "0 kali"            → min=0, max=0
        $tiers = [];
        foreach ($instrumens as $ins) {
            $text = strtolower($ins->instrumen ?? '');
            $skor = (float) $ins->skor;

            // "N kali atau lebih" or "N atau lebih kali"
            if (preg_match('/(\d+)\s*kali\s*atau\s*lebih/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => PHP_INT_MAX, 'skor' => $skor];

                continue;
            }
            if (preg_match('/(\d+)\s*atau\s*lebih\s*kali/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => PHP_INT_MAX, 'skor' => $skor];

                continue;
            }

            // "N-M kali" or "N s.d M kali"
            if (preg_match('/(\d+)\s*[-–]\s*(\d+)\s*kali/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'skor' => $skor];

                continue;
            }
            if (preg_match('/(\d+)\s*(?:s\.?\s*d\.?|sd|sampai)\s*(\d+)\s*kali/u', $text, $m)) {
                $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'skor' => $skor];

                continue;
            }

            // "0 kali" exact zero
            if (preg_match('/\b0\s*kali\b/u', $text)) {
                $tiers[] = ['min' => 0, 'max' => 0, 'skor' => $skor];
            }
        }

        // Sort descending by min so highest-threshold tier is checked first
        usort($tiers, fn ($a, $b) => $b['min'] - $a['min']);

        foreach ($tiers as $tier) {
            if ($totalCount >= $tier['min'] && $totalCount <= $tier['max']) {
                return $tier['skor'];
            }
        }

        Log::warning("DiklatKepemimpinan: no instrumen tier matched for totalCount={$totalCount}");

        return null;
    }

    // ─────────────────────────────────────────────────────────────
    // Main sync
    // ─────────────────────────────────────────────────────────────

    /**
     * Recalculate and upsert penilaian records for all (or specific) pegawai.
     *
     * @param  array|null  $filterNips  When provided, only pegawai with these NIPs are processed.
     * @param  bool  $fromLocalCache  When true, score directly from locally cached pegawai riwayat_* fields without external API calls.
     * @return array{updated: int, errors: array}
     */
    public function syncPenilaian(?array $filterNips = null, bool $fromLocalCache = false): array
    {
        set_time_limit(600);
        ini_set('memory_limit', '512M');

        $allSub = SubIndikator::with('indikator')->get()->keyBy('id');
        $instrBySub = Instrumen::all()->groupBy('subindikator_id');

        // Build standar map [jenis_jabatan_id][subindikator_id] => standar
        $standarMap = [];
        foreach (StandarKompetensiMsk::all() as $st) {
            $standarMap[$st->jenis_jabatan_id][$st->subindikator_id] = (float) $st->standar;
        }

        // Classify subindikator ids
        $masaIds = [];
        $skpIds = [];
        $kualifikasiIds = [];
        $integritasIds = [];
        $lamaJabatanIds = [];
        $keragamanIds = [];
        $pengembanganKompetensiIds = [];
        $diklatIds = [];
        $kesesuaianPendidikanIds = [];
        $penugasanTimKerjaIds = [];
        $penugasanNondefinitifIds = [];
        $penghargaanCapaianKinerjaIds = [];

        foreach ($allSub as $id => $s) {
            $name = $s->subindikator ?? '';

            if (stripos($name, 'masa kerja') !== false) {
                $masaIds[] = $id;

                continue;
            }

            // SKP: auto_sync flag AND name contains "Penilaian Kerja"
            if ($s->auto_sync && stripos($name, 'Penilaian Kerja') !== false) {
                $skpIds[] = $id;

                continue;
            }

            // Tingkat Pendidikan Formal: flag preferred, name-match fallback
            if (
                stripos($name, 'Tingkat Pendidikan Formal') !== false ||
                stripos($name, 'kualifikasi pendidikan') !== false
            ) {
                $kualifikasiIds[] = $id;

                continue;
            }

            // Integritas / Moralitas: auto_sync flag AND name matches
            if (
                $s->auto_sync && (
                    stripos($name, 'integritas') !== false ||
                    stripos($name, 'moralitas') !== false
                )
            ) {
                $integritasIds[] = $id;

                continue;
            }

            // Lama Jabatan: auto_sync flag AND name matches
            if ($s->auto_sync && stripos($name, 'Lama Jabatan') !== false) {
                $lamaJabatanIds[] = $id;

                continue;
            }

            // Keragaman Riwayat Jabatan: auto_sync flag AND name matches
            if ($s->auto_sync && stripos($name, 'Keragaman Riwayat Jabatan') !== false) {
                $keragamanIds[] = $id;

                continue;
            }

            // Pengembangan Kompetensi: auto_sync flag AND name matches
            if ($s->auto_sync && stripos($name, 'Pengembangan Kompetensi') !== false) {
                $pengembanganKompetensiIds[] = $id;

                continue;
            }

            // Diklat Kepemimpinan/Keahlian/Penjenjangan: auto_sync flag AND name matches
            if (
                $s->auto_sync && (
                    stripos($name, 'Diklat Kepemimpinan') !== false ||
                    stripos($name, 'Diklat Keahlian') !== false ||
                    stripos($name, 'Diklat Penjenjangan') !== false
                )
            ) {
                $diklatIds[] = $id;

                continue;
            }

            // Kesesuaian Bidang Ilmu / Kesesuaian Pendidikan dengan Jabatan Target: default value 100
            if (
                stripos($name, 'Kesesuaian Bidang Ilmu') !== false ||
                stripos($name, 'Kesesuaian Pendidikan') !== false
            ) {
                $kesesuaianPendidikanIds[] = $id;

                continue;
            }

            if (stripos($name, 'Penugasan dalam Tim Kerja') !== false) {
                $penugasanTimKerjaIds[] = $id;

                continue;
            }

            if (stripos($name, 'Penugasan Dalam Jabatan Nondefinitif') !== false) {
                $penugasanNondefinitifIds[] = $id;

                continue;
            }

            if (
                stripos($name, 'Penghargaan atas Capaian Kinerja') !== false ||
                (stripos($name, 'Penghargaan') !== false && stripos($name, 'Capaian Kinerja') !== false)
            ) {
                $penghargaanCapaianKinerjaIds[] = $id;

                continue;
            }

            if (
                stripos($name, 'umpan balik 360') !== false ||
                (stripos($name, 'umpan balik') !== false && stripos($name, '360') !== false)
            ) {
                $umpanBalik360Ids[] = $id;

                continue;
            }
        }

        // Convert to hash sets for O(1) lookup
        $masaSet = array_flip($masaIds);
        $skpSet = array_flip($skpIds);
        $kualifikasiSet = array_flip($kualifikasiIds);
        $integritasSet = array_flip($integritasIds);
        $lamaJabatanSet = array_flip($lamaJabatanIds);
        $keragamanSet = array_flip($keragamanIds);
        $pengembanganKompetensiSet = array_flip($pengembanganKompetensiIds);
        $diklatSet = array_flip($diklatIds);
        $kesesuaianPendidikanSet = array_flip($kesesuaianPendidikanIds);
        $penugasanTimKerjaSet = array_flip($penugasanTimKerjaIds);
        $penugasanNondefinitifSet = array_flip($penugasanNondefinitifIds);
        $penghargaanCapaianKinerjaSet = array_flip($penghargaanCapaianKinerjaIds);
        $umpanBalik360Set = array_flip($umpanBalik360Ids ?? []);

        $query = Pegawai::with('penilaian');
        if ($filterNips !== null) {
            $query->whereIn('nip', $filterNips);
        }

        $updated = 0;
        $errors = [];

        $query->chunk(25, function ($pegawais) use (
            &$updated,
            &$errors,
            $fromLocalCache,
            $allSub,
            $instrBySub,
            $standarMap,
            $masaSet,
            $skpSet,
            $kualifikasiSet,
            $integritasSet,
            $lamaJabatanSet,
            $keragamanSet,
            $pengembanganKompetensiSet,
            $diklatSet,
            $kesesuaianPendidikanSet,
            $penugasanTimKerjaSet,
            $penugasanNondefinitifSet,
            $penghargaanCapaianKinerjaSet,
            $umpanBalik360Set,
            $skpIds,
            $integritasIds,
            $lamaJabatanIds,
            $keragamanIds,
            $pengembanganKompetensiIds,
            $diklatIds
        ) {
            foreach ($pegawais as $pegawai) {
                $this->masterPegawaiCache = [];
                try {
                $jid = $pegawai->jenis_jabatan_id ?? null;
                $nipStr = (string) ($pegawai->nip ?? '');

                $rec = $pegawai->penilaian;
                $oldPen = ($rec && is_array($rec->penilaian)) ? $rec->penilaian : [];
                $newPen = [];

                // Closure: resolve stored nilai for a subId from $oldPen
                $oldNilai = static function ($id) use ($oldPen): float {
                    if (! array_key_exists($id, $oldPen)) {
                        return 0.0;
                    }
                    $e = $oldPen[$id];

                    return is_array($e)
                        ? (float) ($e['nilai'] ?? $e['hasil'] ?? 0)
                        : (is_numeric($e) ? (float) $e : 0.0);
                };

                // Resolve SKP kuadranKinerja string once per pegawai
                $skpKuadran = null;
                if (count($skpIds) > 0 && $nipStr !== '') {
                    $skpKuadran = $fromLocalCache
                        ? $this->resolveKuadranFromRecords(is_array($pegawai->riwayat_skp) ? $pegawai->riwayat_skp : [])
                        : $this->fetchKuadranKinerjaSKP($nipStr, $pegawai);
                }

                // Resolve hukuman disiplin records once per pegawai
                $hukumanRecords = null;
                if (count($integritasIds) > 0 && $nipStr !== '') {
                    $hukumanRecords = $fromLocalCache
                        ? (is_array($pegawai->riwayat_hukdis) ? $pegawai->riwayat_hukdis : null)
                        : $this->fetchHukumanDisiplin($nipStr, $pegawai);
                }

                // Resolve riwayat jabatan records once per pegawai (Lama Jabatan & Keragaman)
                $riwayatJabatan = null;
                if ((count($lamaJabatanIds) > 0 || count($keragamanIds) > 0) && $nipStr !== '') {
                    $riwayatJabatan = $fromLocalCache
                        ? (is_array($pegawai->riwayat_jabatan) ? $pegawai->riwayat_jabatan : null)
                        : $this->fetchRiwayatJabatan($nipStr, $pegawai);
                }

                // Resolve riwayat kursus once per pegawai (Pengembangan Kompetensi + Diklat Fungsional)
                $riwayatPengembanganKompetensi = null;
                if ((count($pengembanganKompetensiIds) > 0 || count($diklatIds) > 0) && $nipStr !== '') {
                    $riwayatPengembanganKompetensi = $fromLocalCache
                        ? (is_array($pegawai->riwayat_pengembangan_kompetensi) ? $pegawai->riwayat_pengembangan_kompetensi : null)
                        : $this->fetchRiwayatPengembanganKompetensi($nipStr, $pegawai);
                }

                // Resolve riwayat diklat struktural and sertifikasi once per pegawai
                // Note: riwayat_sertifikasi is only pulled/saved to DB here; scoring uses approved PengajuanPenilaian.
                $riwayatDiklat = null;
                if (count($diklatIds) > 0 && $nipStr !== '') {
                    if ($fromLocalCache) {
                        $riwayatDiklat = is_array($pegawai->riwayat_diklat) ? $pegawai->riwayat_diklat : null;
                    } else {
                        $riwayatDiklat = $this->fetchRiwayatDiklatStruktural($nipStr, $pegawai);
                        $this->fetchRiwayatSertifikasi($nipStr, $pegawai);
                    }
                }

                $pegawaiId = (string) ($pegawai->id ?? '');

                // Fetch latest RiwayatAsesmen for fallback of MSK values
                $latestRiwayatAsesmen = null;
                if ($pegawaiId !== '') {
                    $latestRiwayatAsesmen = RiwayatAsesmen::where('pegawai_id', $pegawaiId)
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->first();
                }
                $latestDataAsesmen = ($latestRiwayatAsesmen && is_array($latestRiwayatAsesmen->data_asesmen))
                    ? $latestRiwayatAsesmen->data_asesmen
                    : [];

                $getAsesmenNilai = static function ($id) use ($latestDataAsesmen): ?float {
                    if (! array_key_exists($id, $latestDataAsesmen)) {
                        return null;
                    }
                    $e = $latestDataAsesmen[$id];
                    if (is_array($e)) {
                        if (isset($e['nilai']) && is_numeric($e['nilai'])) {
                            return (float) $e['nilai'];
                        }
                        if (isset($e['hasil']) && is_numeric($e['hasil'])) {
                            return (float) $e['hasil'];
                        }

                        return null;
                    }

                    return is_numeric($e) ? (float) $e : null;
                };

                foreach ($allSub as $subId => $sub) {
                    $bobot = (float) ($sub->bobot ?? 0);
                    $usesStandarMsk = $sub->indikator->indikator === 'Penilaian Kompetensi Manajerial dan Sosial Kultural';
                    $usesStandarPotensi = $sub->indikator->indikator === 'Penilaian Potensi Talenta';
                    $nilai = 0.0;

                    if (isset($masaSet[$subId])) {
                        // Masa Kerja: not yet auto-synced; preserve existing value
                        $nilai = $oldNilai($subId);
                    } elseif (isset($skpSet[$subId])) {
                        $nilai = $this->getNilaiSKPFromKuadran($skpKuadran, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($kualifikasiSet[$subId])) {
                        $nilai = $this->getNilaiTingkatPendidikanFormal($pegawai->json, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($integritasSet[$subId])) {
                        $nilai = $this->getNilaiIntegritasMoralitas($hukumanRecords, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($lamaJabatanSet[$subId])) {
                        $nilai = $this->getNilaiLamaJabatan($riwayatJabatan, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($keragamanSet[$subId])) {
                        $nilai = $this->getNilaiKeragamanRiwayatJabatan($riwayatJabatan, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($pengembanganKompetensiSet[$subId])) {
                        $nilai = $this->getNilaiPengembanganKompetensi($riwayatPengembanganKompetensi, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } elseif (isset($diklatSet[$subId])) {
                        $approvedSertifikasi = $pegawaiId !== ''
                            ? $this->getApprovedSertifikasiRecords($pegawaiId, $subId)
                            : [];
                        $nilai = $this->getNilaiDiklatKepemimpinan($riwayatDiklat, $approvedSertifikasi, $instrBySub[$subId] ?? collect(), $riwayatPengembanganKompetensi)
                            ?? $oldNilai($subId);
                    } elseif (isset($kesesuaianPendidikanSet[$subId])) {
                        // Kesesuaian Bidang Ilmu: default value 100
                        $nilai = 100.0;
                    } elseif (isset($penugasanTimKerjaSet[$subId])) {
                        $nilai = $this->getNilaiPenugasanTimKerja($pegawaiId, $subId)
                            ?? $oldNilai($subId);
                    } elseif (isset($penugasanNondefinitifSet[$subId])) {
                        $nilai = $this->getNilaiPenugasanJabatanNondefinitif($pegawaiId, $subId)
                            ?? $oldNilai($subId);
                    } elseif (isset($penghargaanCapaianKinerjaSet[$subId])) {
                        $nilai = $this->getNilaiPenghargaanCapaianKinerja($pegawaiId, $subId)
                            ?? $oldNilai($subId);
                    } elseif (isset($umpanBalik360Set[$subId])) {
                        $nilai = $this->getNilaiUmpanBalik360($pegawai->riwayat_umpan_balik, $instrBySub[$subId] ?? collect())
                            ?? $oldNilai($subId);
                    } else {
                        $nilai = $oldNilai($subId);
                    }

                    if ($usesStandarMsk && ($nilai <= 0 || $nilai === null)) {
                        $asesmenNilai = $getAsesmenNilai($subId);
                        if ($asesmenNilai !== null && $asesmenNilai > 0) {
                            $nilai = $asesmenNilai;
                        }
                    }

                    $standar = ($usesStandarMsk && $jid && isset($standarMap[$jid][$subId]))
                        ? (float) $standarMap[$jid][$subId]
                        : null;

                    $hasil = $this->computeHasil($nilai, $bobot, $usesStandarMsk, $usesStandarPotensi, $standar);

                    $newPen[$subId] = ['nilai' => round($nilai, 2), 'hasil' => round($hasil, 2)];
                }

                // Upsert Penilaian only if cut-off has not passed
                if (! KotakTalentaCutoffService::isCutoffPassed()) {
                    if ($rec) {
                        if ($newPen !== $oldPen) {
                            $rec->penilaian = $newPen;
                            $rec->save();
                            $updated++;
                        }
                    } else {
                        $nr = new Penilaian;
                        $nr->pegawai_id = $pegawai->id;
                        $nr->penilaian = $newPen;
                        $nr->save();
                        $updated++;
                    }
                }

                // Stamp last_sync_penilaian on every successful sync (regardless of whether data changed)
                $pegawai->last_sync_penilaian = now();
                $pegawai->saveQuietly();
            } catch (\Exception $e) {
                $errors[] = ['pegawai_nip' => $pegawai->nip ?? null, 'error' => $e->getMessage()];
            }
        }
            $this->masterPegawaiCache = [];
        });

        return ['updated' => $updated, 'errors' => $errors];
    }

    private function buildHeaders($token): array
    {
        $headers = [];

        if (! empty($token)) {
            $encryptedToken = TokenEncryptionService::encryptTokenForHeader(
                $token,
                ['salt' => $token]
            );
            $headers['X-Api-Token'] = $encryptedToken;
            $headers['origin'] = 'https://nusa.dpd.go.id';
            // $headers['origin'] = config('app.url', 'http://localhost');
        }

        return $headers;
    }
}
