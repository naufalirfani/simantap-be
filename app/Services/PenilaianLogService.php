<?php

namespace App\Services;

use App\Models\DaftarKotak;
use App\Models\Penilaian;
use App\Models\PenilaianLog;
use App\Models\SubIndikator;

class PenilaianLogService
{
    private static ?array $subMetaCache = null;
    private static ?array $kotakListCache = null;

    public static function clearCache(): void
    {
        self::$subMetaCache = null;
        self::$kotakListCache = null;
    }

    /**
     * Load subindikator metadata keyed by subindikator id.
     */
    public function getSubIndikatorMeta(): array
    {
        if (self::$subMetaCache !== null) {
            return self::$subMetaCache;
        }

        $subs = SubIndikator::with('indikator')->get();
        $map = [];

        foreach ($subs as $s) {
            $indikatorPen = strtolower($s->indikator->penilaian ?? '');
            if (strpos($indikatorPen, 'potensial') !== false || strpos($indikatorPen, 'potensi') !== false) {
                $kategori = 'potensial';
            } elseif (strpos($indikatorPen, 'kinerja') !== false) {
                $kategori = 'kinerja';
            } else {
                $kategori = 'tambahan';
            }

            $map[(string) $s->id] = [
                'id' => (string) $s->id,
                'nama' => $s->subindikator ?? $s->sub_indikator ?? $s->nama ?? '-',
                'indikator' => $s->indikator->indikator ?? '-',
                'kategori' => $kategori,
            ];
        }

        self::$subMetaCache = $map;
        return $map;
    }

    /**
     * Load latest DaftarKotak configuration.
     */
    public function getKotakList(): array
    {
        if (self::$kotakListCache !== null) {
            return self::$kotakListCache;
        }

        $record = DaftarKotak::latest()->first();
        self::$kotakListCache = is_array($record?->kotak) ? $record->kotak : [];
        return self::$kotakListCache;
    }

    /**
     * Compute nilai_potensial, nilai_kinerja, and matching kotak (id, kategori, warna) from penilaian JSON.
     */
    public function computeScoresAndKotak(?array $penObj): array
    {
        $subMeta = $this->getSubIndikatorMeta();
        $nilaiPot = 0.0;
        $nilaiKin = 0.0;

        if (is_array($penObj)) {
            foreach ($penObj as $subId => $val) {
                $hasil = null;
                if (is_array($val) && array_key_exists('hasil', $val)) {
                    $hasil = (float) $val['hasil'];
                } elseif (is_numeric($val)) {
                    $hasil = (float) $val;
                }
                if ($hasil === null) {
                    continue;
                }

                $kategori = $subMeta[(string) $subId]['kategori'] ?? 'kinerja';
                if ($kategori === 'potensial') {
                    $nilaiPot += $hasil;
                } elseif ($kategori === 'kinerja') {
                    $nilaiKin += $hasil;
                }
            }
        }

        $nilaiPot = round($nilaiPot, 2);
        $nilaiKin = round($nilaiKin, 2);

        $kotakId = null;
        $kotakKategori = null;
        $kotakWarna = null;

        foreach ($this->getKotakList() as $kotak) {
            $potMin = isset($kotak['potensialRange']['min']) ? (float) $kotak['potensialRange']['min'] : null;
            $potMax = isset($kotak['potensialRange']['max']) ? (float) $kotak['potensialRange']['max'] : null;
            $kinMin = isset($kotak['kinerjaRange']['min']) ? (float) $kotak['kinerjaRange']['min'] : null;
            $kinMax = isset($kotak['kinerjaRange']['max']) ? (float) $kotak['kinerjaRange']['max'] : null;

            $potMatch = ($potMin === null || $nilaiPot >= $potMin) && ($potMax === null || $nilaiPot <= $potMax);
            $kinMatch = ($kinMin === null || $nilaiKin >= $kinMin) && ($kinMax === null || $nilaiKin <= $kinMax);

            if ($potMatch && $kinMatch) {
                $kotakId = isset($kotak['id']) ? (int) $kotak['id'] : null;
                $kotakKategori = $kotak['kategori'] ?? null;
                $kotakWarna = $kotak['warna'] ?? null;
                break;
            }
        }

        return [
            'nilai_potensial' => $nilaiPot,
            'nilai_kinerja' => $nilaiKin,
            'kotak_id' => $kotakId,
            'kotak_kategori' => $kotakKategori,
            'kotak_warna' => $kotakWarna,
        ];
    }

    /**
     * Extract nilai & hasil from a subindikator entry.
     */
    private function extractEntryValues($entry): array
    {
        if (is_array($entry)) {
            return [
                'nilai' => array_key_exists('nilai', $entry) && $entry['nilai'] !== null ? round((float) $entry['nilai'], 4) : null,
                'hasil' => array_key_exists('hasil', $entry) && $entry['hasil'] !== null ? round((float) $entry['hasil'], 4) : null,
            ];
        }
        if (is_numeric($entry)) {
            $v = round((float) $entry, 4);
            return ['nilai' => $v, 'hasil' => $v];
        }
        return ['nilai' => null, 'hasil' => null];
    }

    /**
     * Compute subindikator diffs between old and new penilaian JSON arrays.
     */
    public function computeDiff(?array $oldPen, ?array $newPen): array
    {
        $oldPen = $oldPen ?? [];
        $newPen = $newPen ?? [];
        $subMeta = $this->getSubIndikatorMeta();

        $allKeys = array_unique(array_merge(array_keys($oldPen), array_keys($newPen)));
        $diffs = [];

        foreach ($allKeys as $subId) {
            $oldVals = array_key_exists($subId, $oldPen)
                ? $this->extractEntryValues($oldPen[$subId])
                : ['nilai' => null, 'hasil' => null];
            $newVals = array_key_exists($subId, $newPen)
                ? $this->extractEntryValues($newPen[$subId])
                : ['nilai' => null, 'hasil' => null];

            if ($oldVals['nilai'] === $newVals['nilai'] && $oldVals['hasil'] === $newVals['hasil']) {
                continue;
            }

            $meta = $subMeta[(string) $subId] ?? [
                'nama' => 'Subindikator ' . $subId,
                'indikator' => '-',
                'kategori' => 'kinerja',
            ];

            $diffs[] = [
                'subindikator_id' => (string) $subId,
                'nama' => $meta['nama'],
                'indikator' => $meta['indikator'],
                'kategori' => $meta['kategori'],
                'old_nilai' => $oldVals['nilai'],
                'new_nilai' => $newVals['nilai'],
                'old_hasil' => $oldVals['hasil'],
                'new_hasil' => $newVals['hasil'],
            ];
        }

        return $diffs;
    }

    /**
     * Record a log entry for a Penilaian creation or update.
     */
    public function recordChange(Penilaian $penilaian, ?array $oldPenilaian, bool $isInitial = false): ?PenilaianLog
    {
        $newPenilaian = is_array($penilaian->penilaian) ? $penilaian->penilaian : [];

        if (!$isInitial) {
            $diffs = $this->computeDiff($oldPenilaian, $newPenilaian);
            if (empty($diffs)) {
                return null;
            }
        } else {
            $diffs = [];
        }

        $computed = $this->computeScoresAndKotak($newPenilaian);

        $log = new PenilaianLog([
            'pegawai_id' => $penilaian->pegawai_id,
            'penilaian' => $newPenilaian,
            'nilai_potensial' => $computed['nilai_potensial'],
            'nilai_kinerja' => $computed['nilai_kinerja'],
            'kotak_id' => $computed['kotak_id'],
            'kotak_kategori' => $computed['kotak_kategori'],
            'kotak_warna' => $computed['kotak_warna'],
            'is_initial' => $isInitial,
            'changed_subindikators' => $diffs,
        ]);

        if ($isInitial && ($penilaian->updated_at || $penilaian->created_at)) {
            $ts = $penilaian->updated_at ?? $penilaian->created_at;
            $log->created_at = $ts;
            $log->updated_at = $ts;
        }

        $log->save();
        return $log;
    }
}
