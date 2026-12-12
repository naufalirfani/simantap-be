<?php

namespace App\Http\Controllers;

use App\Models\RencanaSuksesi;
use App\Models\Suksesor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RencanaSuksesiController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,unit_organisasi_name,jabatan_name,golongan,avatar';
    private const PETA_JABATAN_COLUMNS = 'id,nama_jabatan,unit_kerja,jenis_jabatan,kelas_jabatan,level,is_pusat';

    /**
     * Pipeline counts for Sidebar badges & summary strips.
     */
    public function counts()
    {
        $raw = RencanaSuksesi::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $rencana = (int) ($raw['Diajukan'] ?? 0);
        $approval = (int) ($raw['Menunggu Approval'] ?? 0);
        $penetapan = (int) ($raw['Disetujui'] ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'rencana_suksesi' => $rencana,
                'approval_suksesor' => $approval,
                'penetapan_talenta' => $penetapan,
                'total_penempatan' => $rencana + $approval + $penetapan,
                'ditetapkan' => (int) ($raw['Ditetapkan'] ?? 0),
                'ditolak' => (int) ($raw['Ditolak'] ?? 0),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * List succession plans with optional stage/status/search filters.
     */
    public function index(Request $request)
    {
        try {
            $query = RencanaSuksesi::with([
                'petaJabatan:' . self::PETA_JABATAN_COLUMNS,
                'selectedPegawai:' . self::PEGAWAI_COLUMNS,
            ]);

            if ($request->filled('peta_jabatan_id')) {
                $query->where('peta_jabatan_id', $request->get('peta_jabatan_id'));
            }

            if ($request->filled('status')) {
                $statuses = array_filter(array_map('trim', explode(',', (string) $request->get('status'))));
                if (!empty($statuses)) {
                    $query->whereIn('status', $statuses);
                }
            } elseif ($request->filled('stage')) {
                $stage = $request->get('stage');
                if ($stage === 'rencana') {
                    $query->whereIn('status', ['Diajukan', 'Menunggu Approval', 'Disetujui', 'Ditetapkan', 'Ditolak']);
                } elseif ($stage === 'approval') {
                    $query->whereIn('status', ['Menunggu Approval', 'Disetujui', 'Ditolak', 'Ditetapkan']);
                } elseif ($stage === 'penetapan') {
                    $query->whereIn('status', ['Disetujui', 'Ditetapkan']);
                }
            }

            if ($request->filled('q')) {
                $k = trim((string) $request->get('q'));
                $query->where(function ($sub) use ($k) {
                    $sub->where('nomor_sk', 'ilike', "%{$k}%")
                        ->orWhere('catatan_pengajuan', 'ilike', "%{$k}%")
                        ->orWhereHas('petaJabatan', function ($pq) use ($k) {
                            $pq->where('nama_jabatan', 'ilike', "%{$k}%")
                                ->orWhere('unit_kerja', 'ilike', "%{$k}%");
                        })
                        ->orWhereHas('selectedPegawai', function ($sq) use ($k) {
                            $sq->where('name', 'ilike', "%{$k}%")
                                ->orWhere('nip', 'ilike', "%{$k}%");
                        })
                        ->orWhereRaw("kandidat::text ILIKE ?", ["%{$k}%"]);
                });
            }

            $list = $query->orderByRaw("CASE status WHEN 'Diajukan' THEN 1 WHEN 'Menunggu Approval' THEN 2 WHEN 'Disetujui' THEN 3 WHEN 'Ditetapkan' THEN 4 WHEN 'Ditolak' THEN 5 ELSE 6 END")
                ->orderByDesc('updated_at')
                ->get();

            $rawCounts = RencanaSuksesi::select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status');

            return response()->json([
                'success' => true,
                'data' => $list,
                'counts' => [
                    'all' => $rawCounts->sum(),
                    'Diajukan' => (int) ($rawCounts['Diajukan'] ?? 0),
                    'Menunggu Approval' => (int) ($rawCounts['Menunggu Approval'] ?? 0),
                    'Disetujui' => (int) ($rawCounts['Disetujui'] ?? 0),
                    'Ditetapkan' => (int) ($rawCounts['Ditetapkan'] ?? 0),
                    'Ditolak' => (int) ($rawCounts['Ditolak'] ?? 0),
                ],
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data rencana suksesi',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Submit a new succession plan from Kelompok Rencana Suksesi.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'peta_jabatan_id' => 'required|uuid|exists:peta_jabatan,id',
                'jalur_utama' => 'nullable|in:promosi,mutasi',
                'kandidat' => 'required|array|min:1',
                'selected_pegawai_id' => 'nullable|uuid|exists:pegawai,id',
                'catatan_pengajuan' => 'nullable|string|max:2000',
            ]);

            foreach ($validated['kandidat'] as $cand) {
                $kotak = isset($cand['kotak_rank']) ? (int) $cand['kotak_rank'] : 0;
                if (!in_array($kotak, [7, 8, 9], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Hanya kandidat yang berada di Kotak 7, 8, atau 9 yang dapat dipilih.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $activeExists = RencanaSuksesi::where('peta_jabatan_id', $validated['peta_jabatan_id'])
                ->whereIn('status', ['Diajukan', 'Menunggu Approval', 'Disetujui'])
                ->first();

            if ($activeExists) {
                return response()->json([
                    'success' => false,
                    'message' => "Jabatan ini sudah memiliki pengajuan rencana suksesi yang sedang berjalan (status: {$activeExists->status}).",
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $rencana = RencanaSuksesi::create([
                'peta_jabatan_id' => $validated['peta_jabatan_id'],
                'jalur_utama' => $validated['jalur_utama'] ?? 'promosi',
                'kandidat' => $validated['kandidat'],
                'selected_pegawai_id' => $validated['selected_pegawai_id'] ?? ($validated['kandidat'][0]['pegawai_id'] ?? null),
                'status' => 'Diajukan',
                'catatan_pengajuan' => $validated['catatan_pengajuan'] ?? null,
                'submitted_at' => now(),
            ]);

            $rencana->load([
                'petaJabatan:' . self::PETA_JABATAN_COLUMNS,
                'selectedPegawai:' . self::PEGAWAI_COLUMNS,
            ]);

            return response()->json([
                'success' => true,
                'data' => $rencana,
                'message' => 'Rencana suksesi berhasil diajukan ke Penempatan Talenta',
            ], Response::HTTP_CREATED);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengajukan rencana suksesi',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Forward from Rencana Suksesi stage to Approval Suksesor stage.
     */
    public function forwardToApproval(Request $request, string $id)
    {
        $rencana = RencanaSuksesi::find($id);
        if (!$rencana) {
            return response()->json(['success' => false, 'message' => 'Rencana suksesi tidak ditemukan'], Response::HTTP_NOT_FOUND);
        }
        if ($rencana->status !== 'Diajukan') {
            return response()->json([
                'success' => false,
                'message' => "Hanya rencana berstatus Diajukan yang dapat diteruskan ke Approval Suksesor.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $validated = $request->validate([
                'selected_pegawai_id' => 'nullable|uuid|exists:pegawai,id',
                'selected_pegawai_ids' => 'nullable|array|min:1',
                'selected_pegawai_ids.*' => 'required|uuid|exists:pegawai,id',
                'target_pelantikan' => 'nullable|date',
                'catatan_rencana' => 'nullable|string|max:2000',
            ]);

            $kandidatList = $rencana->kandidat ?? [];
            if (!empty($validated['selected_pegawai_ids'])) {
                $selectedSet = array_flip($validated['selected_pegawai_ids']);
                $filtered = array_values(array_filter($kandidatList, function ($c) use ($selectedSet) {
                    return isset($c['pegawai_id']) && isset($selectedSet[$c['pegawai_id']]);
                }));

                if (empty($filtered)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pilih minimal satu kandidat yang valid.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                foreach ($filtered as $cand) {
                    $kotak = isset($cand['kotak_rank']) ? (int) $cand['kotak_rank'] : 0;
                    if (!in_array($kotak, [7, 8, 9], true)) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Hanya kandidat yang berada di Kotak 7, 8, atau 9 yang dapat dipilih.',
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }

                $kandidatList = $filtered;
            }

            $rencana->update([
                'kandidat' => $kandidatList,
                'selected_pegawai_id' => $validated['selected_pegawai_ids'][0] ?? $validated['selected_pegawai_id'] ?? $rencana->selected_pegawai_id,
                'target_pelantikan' => $validated['target_pelantikan'] ?? $rencana->target_pelantikan,
                'catatan_rencana' => $validated['catatan_rencana'] ?? $rencana->catatan_rencana,
                'status' => 'Menunggu Approval',
                'forwarded_at' => now(),
            ]);

            $rencana->load(['petaJabatan:' . self::PETA_JABATAN_COLUMNS, 'selectedPegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $rencana,
                'message' => 'Rencana suksesi berhasil diteruskan ke Approval Suksesor',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validasi gagal', 'errors' => $e->errors()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Approve a successor in Approval Suksesor stage -> moves to Penetapan Talenta.
     */
    public function approve(Request $request, string $id)
    {
        $rencana = RencanaSuksesi::find($id);
        if (!$rencana) {
            return response()->json(['success' => false, 'message' => 'Rencana suksesi tidak ditemukan'], Response::HTTP_NOT_FOUND);
        }
        if ($rencana->status !== 'Menunggu Approval') {
            return response()->json([
                'success' => false,
                'message' => "Hanya usulan berstatus Menunggu Approval yang dapat disetujui.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $validated = $request->validate([
                'selected_pegawai_id' => 'required|uuid|exists:pegawai,id',
                'catatan_approval' => 'nullable|string|max:2000',
            ]);

            DB::transaction(function () use ($rencana, $validated) {
                $rencana->update([
                    'selected_pegawai_id' => $validated['selected_pegawai_id'],
                    'catatan_approval' => $validated['catatan_approval'] ?? null,
                    'status' => 'Disetujui',
                    'approved_at' => now(),
                ]);

                // Sync to suksesor table cleanly
                Suksesor::where('pegawai_id', $validated['selected_pegawai_id'])
                    ->where('peta_jabatan_id', '!=', $rencana->peta_jabatan_id)
                    ->delete();

                Suksesor::updateOrCreate(
                    ['peta_jabatan_id' => $rencana->peta_jabatan_id],
                    ['pegawai_id' => $validated['selected_pegawai_id']]
                );
            });

            $rencana->load(['petaJabatan:' . self::PETA_JABATAN_COLUMNS, 'selectedPegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $rencana,
                'message' => 'Suksesor berhasil disetujui dan masuk ke Penetapan Talenta',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validasi gagal', 'errors' => $e->errors()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Reject a succession plan (from Rencana Suksesi or Approval Suksesor).
     */
    public function reject(Request $request, string $id)
    {
        $rencana = RencanaSuksesi::find($id);
        if (!$rencana) {
            return response()->json(['success' => false, 'message' => 'Rencana suksesi tidak ditemukan'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array($rencana->status, ['Diajukan', 'Menunggu Approval'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Rencana suksesi ini sudah tidak dapat ditolak.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $validated = $request->validate([
                'catatan_approval' => 'required|string|max:2000',
            ]);

            $rencana->update([
                'catatan_approval' => trim($validated['catatan_approval']),
                'status' => 'Ditolak',
                'rejected_at' => now(),
            ]);

            $rencana->load(['petaJabatan:' . self::PETA_JABATAN_COLUMNS, 'selectedPegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $rencana,
                'message' => 'Rencana suksesi telah ditolak',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Alasan penolakan wajib diisi', 'errors' => $e->errors()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Finalize placement in Penetapan Talenta stage (record SK & TMT).
     */
    public function tetapkan(Request $request, string $id)
    {
        $rencana = RencanaSuksesi::find($id);
        if (!$rencana) {
            return response()->json(['success' => false, 'message' => 'Rencana suksesi tidak ditemukan'], Response::HTTP_NOT_FOUND);
        }
        if ($rencana->status !== 'Disetujui') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya suksesor berstatus Disetujui yang dapat ditetapkan.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $validated = $request->validate([
                'nomor_sk' => 'required|string|max:120',
                'tanggal_sk' => 'required|date',
                'tmt_jabatan' => 'required|date',
                'catatan_penetapan' => 'nullable|string|max:2000',
            ]);

            $rencana->update([
                'nomor_sk' => trim($validated['nomor_sk']),
                'tanggal_sk' => $validated['tanggal_sk'],
                'tmt_jabatan' => $validated['tmt_jabatan'],
                'catatan_penetapan' => $validated['catatan_penetapan'] ?? null,
                'status' => 'Ditetapkan',
                'ditetapkan_at' => now(),
            ]);

            $rencana->load(['petaJabatan:' . self::PETA_JABATAN_COLUMNS, 'selectedPegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $rencana,
                'message' => 'Penempatan talenta berhasil ditetapkan',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Validasi penetapan gagal', 'errors' => $e->errors()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Delete a succession plan (only if Diajukan or Ditolak).
     */
    public function destroy(string $id)
    {
        $rencana = RencanaSuksesi::find($id);
        if (!$rencana) {
            return response()->json(['success' => false, 'message' => 'Rencana suksesi tidak ditemukan'], Response::HTTP_NOT_FOUND);
        }
        if (!in_array($rencana->status, ['Diajukan', 'Ditolak'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya rencana berstatus Diajukan atau Ditolak yang dapat dihapus.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rencana->delete();

        return response()->json([
            'success' => true,
            'message' => 'Rencana suksesi berhasil dihapus',
        ], Response::HTTP_OK);
    }
}
