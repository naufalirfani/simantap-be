<?php

namespace App\Http\Controllers;

use App\Models\Pegawai;
use App\Models\PenilaianLog;
use App\Services\PenilaianLogService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PenilaianLogController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,unit_organisasi_name,jabatan_name,avatar';

    /**
     * Dashboard endpoint: paginated talent box change logs across all employees.
     */
    public function index(Request $request)
    {
        try {
            $perPage = min(max((int) $request->get('per_page', 10), 1), 50);
            $onlyKotakChanged = $request->boolean('only_kotak_changed', false);
            $includeInitial = $request->boolean('include_initial', true);

            // Use PostgreSQL window function to get previous kotak & scores efficiently
            $windowSub = DB::table('penilaian_logs')
                ->selectRaw('
                    id,
                    LAG(kotak_id) OVER (PARTITION BY pegawai_id ORDER BY created_at ASC, id ASC) AS prev_kotak_id,
                    LAG(nilai_potensial) OVER (PARTITION BY pegawai_id ORDER BY created_at ASC, id ASC) AS prev_nilai_potensial,
                    LAG(nilai_kinerja) OVER (PARTITION BY pegawai_id ORDER BY created_at ASC, id ASC) AS prev_nilai_kinerja
                ');

            $query = PenilaianLog::query()
                ->joinSub($windowSub, 'prev_logs', function ($join) {
                    $join->on('penilaian_logs.id', '=', 'prev_logs.id');
                })
                ->with(['pegawai:' . self::PEGAWAI_COLUMNS])
                ->select(
                    'penilaian_logs.id',
                    'penilaian_logs.pegawai_id',
                    'penilaian_logs.nilai_potensial',
                    'penilaian_logs.nilai_kinerja',
                    'penilaian_logs.kotak_id',
                    'penilaian_logs.kotak_kategori',
                    'penilaian_logs.kotak_warna',
                    'penilaian_logs.is_initial',
                    'penilaian_logs.changed_subindikators',
                    'penilaian_logs.created_at',
                    'prev_logs.prev_kotak_id',
                    'prev_logs.prev_nilai_potensial',
                    'prev_logs.prev_nilai_kinerja'
                );

            if (!$includeInitial) {
                $query->where('penilaian_logs.is_initial', false);
            }

            if ($onlyKotakChanged) {
                $query->where('penilaian_logs.is_initial', false)
                    ->whereRaw('COALESCE(penilaian_logs.kotak_id, 0) != COALESCE(prev_logs.prev_kotak_id, 0)');
            }

            if ($request->filled('kotak_id')) {
                $query->where('penilaian_logs.kotak_id', (int) $request->get('kotak_id'));
            }

            if ($request->filled('q')) {
                $k = trim((string) $request->get('q'));
                $query->whereHas('pegawai', function ($pq) use ($k) {
                    $pq->where('name', 'ilike', "%{$k}%")
                        ->orWhere('nip', 'ilike', "%{$k}%")
                        ->orWhere('unit_organisasi_name', 'ilike', "%{$k}%")
                        ->orWhere('jabatan_name', 'ilike', "%{$k}%");
                });
            }

            $paginator = $query->orderByDesc('penilaian_logs.created_at')
                ->orderByDesc('penilaian_logs.id')
                ->paginate($perPage);

            $logService = new PenilaianLogService();
            $subMeta = $logService->getSubIndikatorMeta();

            $items = collect($paginator->items())->map(function ($log) use ($subMeta) {
                $diffs = collect($log->changed_subindikators ?? [])->map(function ($d) use ($subMeta) {
                    $sid = (string) ($d['subindikator_id'] ?? '');
                    if ($sid !== '' && isset($subMeta[$sid])) {
                        $d['nama'] = $subMeta[$sid]['nama'];
                        $d['indikator'] = $subMeta[$sid]['indikator'];
                        $d['kategori'] = $subMeta[$sid]['kategori'];
                    }
                    return $d;
                })->values()->all();

                return [
                    'id' => $log->id,
                    'pegawai_id' => $log->pegawai_id,
                    'pegawai' => $log->pegawai,
                    'kotak_id' => $log->kotak_id,
                    'kotak_kategori' => $log->kotak_kategori,
                    'kotak_warna' => $log->kotak_warna,
                    'nilai_potensial' => (float) $log->nilai_potensial,
                    'nilai_kinerja' => (float) $log->nilai_kinerja,
                    'prev_kotak_id' => $log->prev_kotak_id !== null ? (int) $log->prev_kotak_id : null,
                    'prev_nilai_potensial' => $log->prev_nilai_potensial !== null ? (float) $log->prev_nilai_potensial : null,
                    'prev_nilai_kinerja' => $log->prev_nilai_kinerja !== null ? (float) $log->prev_nilai_kinerja : null,
                    'is_initial' => (bool) $log->is_initial,
                    'changed_subindikators' => $diffs,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => $items,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'per_page' => $paginator->perPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil log perubahan kotak talenta',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * DetailPegawai endpoint: full chronological logs + subaspek breakdown for a specific employee.
     */
    public function byPegawai(string $pegawai_id, PenilaianLogService $logService)
    {
        try {
            $pegawai = Str::isUuid($pegawai_id)
                ? Pegawai::find($pegawai_id)
                : Pegawai::where('nip', $pegawai_id)->first();

            if (!$pegawai) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pegawai tidak ditemukan',
                ], Response::HTTP_NOT_FOUND);
            }

            $logs = PenilaianLog::where('pegawai_id', $pegawai->id)
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();

            $subMeta = $logService->getSubIndikatorMeta();
            $prevLog = null;

            $formatted = $logs->map(function ($log) use (&$prevLog, $subMeta) {
                $penObj = is_array($log->penilaian) ? $log->penilaian : [];
                $snapshot = [];

                foreach ($penObj as $subId => $val) {
                    $meta = $subMeta[(string) $subId] ?? [
                        'nama' => 'Subindikator ' . $subId,
                        'indikator' => '-',
                        'kategori' => 'kinerja',
                    ];
                    $nilai = is_array($val) ? ($val['nilai'] ?? null) : (is_numeric($val) ? (float) $val : null);
                    $hasil = is_array($val) ? ($val['hasil'] ?? null) : (is_numeric($val) ? (float) $val : null);

                    $snapshot[] = [
                        'subindikator_id' => (string) $subId,
                        'nama' => $meta['nama'],
                        'indikator' => $meta['indikator'],
                        'kategori' => $meta['kategori'],
                        'nilai' => $nilai !== null ? round((float) $nilai, 2) : null,
                        'hasil' => $hasil !== null ? round((float) $hasil, 2) : null,
                    ];
                }

                usort($snapshot, function ($a, $b) {
                    return [$a['kategori'], $a['indikator'], $a['nama']] <=> [$b['kategori'], $b['indikator'], $b['nama']];
                });

                $diffs = collect($log->changed_subindikators ?? [])->map(function ($d) use ($subMeta) {
                    $sid = (string) ($d['subindikator_id'] ?? '');
                    if ($sid !== '' && isset($subMeta[$sid])) {
                        $d['nama'] = $subMeta[$sid]['nama'];
                        $d['indikator'] = $subMeta[$sid]['indikator'];
                        $d['kategori'] = $subMeta[$sid]['kategori'];
                    }
                    return $d;
                })->values()->all();

                $item = [
                    'id' => $log->id,
                    'pegawai_id' => $log->pegawai_id,
                    'nilai_potensial' => (float) $log->nilai_potensial,
                    'nilai_kinerja' => (float) $log->nilai_kinerja,
                    'kotak_id' => $log->kotak_id,
                    'kotak_kategori' => $log->kotak_kategori,
                    'kotak_warna' => $log->kotak_warna,
                    'prev_kotak_id' => $prevLog?->kotak_id,
                    'prev_nilai_potensial' => $prevLog ? (float) $prevLog->nilai_potensial : null,
                    'prev_nilai_kinerja' => $prevLog ? (float) $prevLog->nilai_kinerja : null,
                    'is_initial' => (bool) $log->is_initial,
                    'changed_subindikators' => $diffs,
                    'subaspek_snapshot' => $snapshot,
                    'created_at' => $log->created_at?->toIso8601String(),
                ];

                $prevLog = $log;
                return $item;
            })->values();

            return response()->json([
                'success' => true,
                'data' => $formatted,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil riwayat perubahan kotak talenta pegawai',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
