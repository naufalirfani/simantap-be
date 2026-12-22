<?php

namespace App\Http\Controllers;

use App\Models\Konseling;
use App\Models\Konselor;
use App\Models\KonselorJadwal;
use App\Models\KonselorUnavailableDate;
use App\Models\Pegawai;
use App\Models\PetaJabatan;
use App\Services\PenilaianLogService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class KonselorPortalController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,email,unit_organisasi_name,jabatan_name,golongan,avatar,role,jenis_jabatan_id';

    /**
     * Resolve the authenticated active counselor by NIP (X-User-Nip header or nip param).
     */
    private function resolveKonselor(Request $request): ?Konselor
    {
        $nip = trim((string) ($request->header('X-User-Nip') ?: $request->input('nip', '')));
        if ($nip === '') {
            return null;
        }

        return Konselor::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'unitKerjas' => fn ($q) => $q->orderBy('kategori')->orderBy('unit_kerja'),
        ])
            ->where('status', 'aktif')
            ->whereHas('pegawai', fn ($q) => $q->where('nip', $nip))
            ->first();
    }

    private function forbiddenResponse()
    {
        return response()->json([
            'success' => false,
            'message' => 'Akses ditolak. Halaman ini hanya dapat diakses oleh konselor manajemen talenta yang aktif.',
        ], Response::HTTP_FORBIDDEN);
    }

    /**
     * Get counselor's own weekly availability schedule and unavailable dates.
     */
    public function getJadwals(Request $request)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $jadwals = KonselorJadwal::where('konselor_id', $konselor->id)
            ->orderBy('hari')
            ->orderBy('jam_mulai')
            ->get();

        $unavailableDates = KonselorUnavailableDate::where('konselor_id', $konselor->id)
            ->where('tanggal', '>=', now()->toDateString())
            ->orderBy('tanggal')
            ->orderBy('jam_mulai')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'konselor' => $konselor,
                'jadwals' => $jadwals,
                'unavailable_dates' => $unavailableDates,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Sync counselor's weekly recurring availability slots.
     */
    public function syncJadwals(Request $request)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        try {
            $validated = $request->validate([
                'slots' => 'present|array',
                'slots.*.hari' => 'required|integer|min:1|max:7',
                'slots.*.jam_mulai' => 'required|date_format:H:i',
                'slots.*.jam_selesai' => 'required|date_format:H:i',
                'slots.*.is_active' => 'sometimes|boolean',
            ]);

            // Validate jam_selesai > jam_mulai and no overlaps per day
            $byDay = [];
            foreach ($validated['slots'] as $slot) {
                if ($slot['jam_selesai'] <= $slot['jam_mulai']) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Jam selesai harus lebih besar dari jam mulai.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $byDay[$slot['hari']][] = $slot;
            }

            foreach ($byDay as $daySlots) {
                usort($daySlots, fn ($a, $b) => strcmp($a['jam_mulai'], $b['jam_mulai']));
                for ($i = 1; $i < count($daySlots); $i++) {
                    if ($daySlots[$i]['jam_mulai'] < $daySlots[$i - 1]['jam_selesai']) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Terdapat jadwal yang bertumpuk pada hari yang sama.',
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }
            }

            DB::transaction(function () use ($konselor, $validated) {
                KonselorJadwal::where('konselor_id', $konselor->id)->delete();

                foreach ($validated['slots'] as $slot) {
                    KonselorJadwal::create([
                        'konselor_id' => $konselor->id,
                        'hari' => (int) $slot['hari'],
                        'jam_mulai' => $slot['jam_mulai'],
                        'jam_selesai' => $slot['jam_selesai'],
                        'is_active' => $slot['is_active'] ?? true,
                    ]);
                }
            });

            $jadwals = KonselorJadwal::where('konselor_id', $konselor->id)
                ->orderBy('hari')
                ->orderBy('jam_mulai')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $jadwals,
                'message' => 'Jadwal ketersediaan mingguan berhasil disimpan',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi jadwal gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan jadwal konseling',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Add a specific unavailable date / time blockout for this counselor.
     */
    public function storeUnavailableDate(Request $request)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        try {
            $validated = $request->validate([
                'tanggal' => 'required|date|after_or_equal:today',
                'is_all_day' => 'required|boolean',
                'jam_mulai' => 'nullable|required_if:is_all_day,false|date_format:H:i',
                'jam_selesai' => 'nullable|required_if:is_all_day,false|date_format:H:i',
                'alasan' => 'nullable|string|max:255',
            ]);

            if (!$validated['is_all_day'] && $validated['jam_selesai'] <= $validated['jam_mulai']) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jam selesai harus lebih besar dari jam mulai.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $item = KonselorUnavailableDate::create([
                'konselor_id' => $konselor->id,
                'tanggal' => $validated['tanggal'],
                'is_all_day' => (bool) $validated['is_all_day'],
                'jam_mulai' => $validated['is_all_day'] ? null : $validated['jam_mulai'],
                'jam_selesai' => $validated['is_all_day'] ? null : $validated['jam_selesai'],
                'alasan' => $validated['alasan'] ?? null,
            ]);

            return response()->json([
                'success' => true,
                'data' => $item,
                'message' => 'Tanggal tidak tersedia berhasil ditambahkan',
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
                'message' => 'Gagal menambahkan tanggal tidak tersedia',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Remove an unavailable date blockout owned by this counselor.
     */
    public function destroyUnavailableDate(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $item = KonselorUnavailableDate::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'Data ketidaksediaan tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $item->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tanggal tidak tersedia berhasil dihapus',
        ], Response::HTTP_OK);
    }

    /**
     * List counseling requests assigned strictly to the logged-in counselor.
     */
    public function getKonselings(Request $request)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        Konseling::autoRejectExpired();

        $query = Konseling::with(['pegawai:' . self::PEGAWAI_COLUMNS])
            ->where('konselor_id', $konselor->id);

        if ($request->filled('status') && in_array($request->get('status'), ['Diajukan', 'Diterima', 'Ditolak', 'Dibatalkan', 'Selesai'], true)) {
            $query->where('status', $request->get('status'));
        }

        if ($request->filled('q')) {
            $k = trim((string) $request->get('q'));
            $query->where(function ($sub) use ($k) {
                $sub->where('keperluan', 'ilike', "%{$k}%")
                    ->orWhere('unit_kerja', 'ilike', "%{$k}%")
                    ->orWhereHas('pegawai', function ($pq) use ($k) {
                        $pq->where('name', 'ilike', "%{$k}%")
                            ->orWhere('nip', 'ilike', "%{$k}%")
                            ->orWhere('jabatan_name', 'ilike', "%{$k}%");
                    });
            });
        }

        $list = $query->orderByRaw("CASE status WHEN 'Diajukan' THEN 1 WHEN 'Diterima' THEN 2 WHEN 'Selesai' THEN 3 WHEN 'Ditolak' THEN 4 WHEN 'Dibatalkan' THEN 5 ELSE 6 END")
            ->orderByDesc('tanggal')
            ->orderBy('jam_mulai')
            ->get();

        $countsRaw = Konseling::where('konselor_id', $konselor->id)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'success' => true,
            'data' => $list,
            'counts' => [
                'all' => $countsRaw->sum(),
                'Diajukan' => (int) ($countsRaw['Diajukan'] ?? 0),
                'Diterima' => (int) ($countsRaw['Diterima'] ?? 0),
                'Ditolak' => (int) ($countsRaw['Ditolak'] ?? 0),
                'Dibatalkan' => (int) ($countsRaw['Dibatalkan'] ?? 0),
                'Selesai' => (int) ($countsRaw['Selesai'] ?? 0),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Update status of a counseling session owned by this counselor.
     */
    public function updateKonselingStatus(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        Konseling::autoRejectExpired();

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $validated = $request->validate([
                'status' => 'required|in:Diterima,Ditolak,Dibatalkan,Selesai',
                'catatan_konselor' => 'nullable|string|max:2000',
            ]);

            $targetStatus = $validated['status'];

            if ($targetStatus === 'Diterima') {
                if ($konseling->status !== 'Diajukan') {
                    return response()->json([
                        'success' => false,
                        'message' => "Pengajuan tidak dapat diterima karena berstatus {$konseling->status}.",
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                // Enforce 1 counselor = 1 employee at the same overlapping time
                $hasOverlap = Konseling::where('konselor_id', $konselor->id)
                    ->where('id', '!=', $konseling->id)
                    ->where('status', 'Diterima')
                    ->whereDate('tanggal', $konseling->tanggal)
                    ->where('jam_mulai', '<', $konseling->jam_selesai)
                    ->where('jam_selesai', '>', $konseling->jam_mulai)
                    ->exists();

                if ($hasOverlap) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Anda sudah memiliki jadwal konseling yang diterima pada waktu yang sama.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            if ($targetStatus === 'Ditolak' && empty(trim((string) ($validated['catatan_konselor'] ?? '')))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Harap isi alasan penolakan pada catatan konselor.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $konseling->status = $targetStatus;
            if (array_key_exists('catatan_konselor', $validated)) {
                $konseling->catatan_konselor = $validated['catatan_konselor'];
            }

            $now = now();
            if ($targetStatus === 'Diterima') {
                $konseling->approved_at = $now;
            } elseif ($targetStatus === 'Ditolak') {
                $konseling->rejected_at = $now;
            } elseif ($targetStatus === 'Dibatalkan') {
                $konseling->cancelled_at = $now;
            } elseif ($targetStatus === 'Selesai') {
                $konseling->completed_at = $now;
            }

            $konseling->save();
            $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => "Status konseling berhasil diubah menjadi {$targetStatus}",
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Save counselor answers to the employee's questions.
     */
    public function answerQuestions(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $validated = $request->validate([
                'answers' => 'present|array',
                'answers.*.id' => 'required|string',
                'answers.*.jawaban' => 'nullable|string|max:2000',
                'subindikator_answers' => 'nullable|array',
                'subindikator_answers.*.subindikator_id' => 'required|string',
                'subindikator_answers.*.saran_konselor' => 'nullable|string|max:2000',
                'catatan_konselor' => 'nullable|string|max:2000',
            ]);

            $answerMap = [];
            foreach ($validated['answers'] as $ans) {
                $answerMap[$ans['id']] = trim((string) ($ans['jawaban'] ?? ''));
            }

            $questions = $konseling->pertanyaan ?? [];
            $nowIso = now()->toIso8601String();
            foreach ($questions as &$q) {
                $qid = $q['id'] ?? null;
                if ($qid !== null && array_key_exists($qid, $answerMap)) {
                    $text = $answerMap[$qid];
                    $q['jawaban'] = $text !== '' ? $text : null;
                    $q['answered_at'] = $text !== '' ? ($q['answered_at'] ?? $nowIso) : null;
                }
            }
            unset($q);

            $konseling->pertanyaan = $questions;

            if (!empty($validated['subindikator_answers'])) {
                $subMap = [];
                foreach ($validated['subindikator_answers'] as $sa) {
                    $subMap[$sa['subindikator_id']] = trim((string) ($sa['saran_konselor'] ?? ''));
                }
                $subList = $konseling->subindikator_konsultasi ?? [];
                foreach ($subList as &$subItem) {
                    $sid = $subItem['subindikator_id'] ?? null;
                    if ($sid !== null && array_key_exists($sid, $subMap)) {
                        $txt = $subMap[$sid];
                        $subItem['saran_konselor'] = $txt !== '' ? $txt : null;
                        $subItem['answered_at'] = $txt !== '' ? ($subItem['answered_at'] ?? $nowIso) : null;
                    }
                }
                unset($subItem);
                $konseling->subindikator_konsultasi = $subList;
            }

            if (array_key_exists('catatan_konselor', $validated)) {
                $konseling->catatan_konselor = $validated['catatan_konselor'];
            }
            $konseling->save();
            $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => 'Jawaban pertanyaan konseling berhasil disimpan',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Attach or update consultation recording (link or video file) for this counselor's session.
     */
    public function uploadRekaman(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $validated = $request->validate([
                'rekaman_type' => 'required|in:link,file',
                'rekaman_url' => 'nullable|required_if:rekaman_type,link|url|max:1000',
                'rekaman_file' => 'nullable|required_if:rekaman_type,file|file|mimes:mp4,webm,mov,mkv,avi,m4v|max:102400',
            ]);

            if ($konseling->rekaman_path && Storage::disk('local')->exists($konseling->rekaman_path)) {
                Storage::disk('local')->delete($konseling->rekaman_path);
            }

            if ($validated['rekaman_type'] === 'link') {
                $konseling->rekaman_type = 'link';
                $konseling->rekaman_url = trim($validated['rekaman_url']);
                $konseling->rekaman_path = null;
                $konseling->rekaman_filename = null;
            } else {
                $file = $request->file('rekaman_file');
                $path = $file->store("konseling-rekaman/{$konseling->id}", 'local');
                $konseling->rekaman_type = 'file';
                $konseling->rekaman_path = $path;
                $konseling->rekaman_filename = $file->getClientOriginalName();
                $konseling->rekaman_url = null;
            }

            $konseling->save();
            $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => 'Rekaman konsultasi berhasil dilampirkan',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi rekaman gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal melampirkan rekaman konsultasi',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Remove consultation recording attachment.
     */
    public function deleteRekaman(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($konseling->rekaman_path && Storage::disk('local')->exists($konseling->rekaman_path)) {
            Storage::disk('local')->delete($konseling->rekaman_path);
        }

        $konseling->rekaman_type = null;
        $konseling->rekaman_url = null;
        $konseling->rekaman_path = null;
        $konseling->rekaman_filename = null;
        $konseling->save();
        $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

        return response()->json([
            'success' => true,
            'data' => $konseling,
            'message' => 'Lampiran rekaman konsultasi berhasil dihapus',
        ], Response::HTTP_OK);
    }

    /**
     * Collect all peta_jabatan IDs in the subtree rooted at the given IDs (BFS up to 12 levels).
     * Also returns a map of [peta_jabatan_id => root_peta_jabatan_id].
     */
    private function collectSubtreeUnitMap(array $rootIds): array
    {
        $rootIds = array_values(array_unique(array_filter(array_map('strval', $rootIds))));
        if (empty($rootIds)) {
            return [];
        }

        $nodeToRoot = [];
        foreach ($rootIds as $rid) {
            $nodeToRoot[$rid] = $rid;
        }

        $frontier = $rootIds;
        $depth = 0;

        while (!empty($frontier) && $depth < 12) {
            $children = PetaJabatan::whereIn('parent_id', $frontier)
                ->get(['id', 'parent_id']);

            if ($children->isEmpty()) {
                break;
            }

            $nextFrontier = [];
            foreach ($children as $child) {
                $cid = (string) $child->id;
                $pid = (string) $child->parent_id;
                if (!isset($nodeToRoot[$cid])) {
                    $nodeToRoot[$cid] = $nodeToRoot[$pid] ?? $pid;
                    $nextFrontier[] = $cid;
                }
            }

            $frontier = $nextFrontier;
            $depth++;
        }

        return $nodeToRoot;
    }

    /**
     * Check whether an employee belongs to any unit supervised by the given counselor.
     */
    private function isPegawaiInKonselorUnits(Konselor $konselor, Pegawai $pegawai): bool
    {
        $unitKerjas = $konselor->unitKerjas;
        if ($unitKerjas->isEmpty()) {
            return false;
        }

        $rootIds = $unitKerjas->pluck('peta_jabatan_id')->filter()->values()->all();
        $nodeToRoot = $this->collectSubtreeUnitMap($rootIds);

        if ($pegawai->peta_jabatan_id && isset($nodeToRoot[(string) $pegawai->peta_jabatan_id])) {
            return true;
        }

        if ($pegawai->unit_organisasi_name) {
            $pegUnitLower = mb_strtolower(trim((string) $pegawai->unit_organisasi_name));
            foreach ($unitKerjas as $u) {
                if (mb_strtolower(trim((string) $u->unit_kerja)) === $pegUnitLower) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * List all employees under the logged-in counselor's supervised unit(s).
     */
    public function getUnitPegawais(Request $request)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $unitKerjas = $konselor->unitKerjas;
        if ($unitKerjas->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'pegawais' => [],
                    'unit_kerjas' => [],
                    'total' => 0,
                ],
            ], Response::HTTP_OK);
        }

        $filterUnitId = trim((string) $request->query('unit_id', ''));
        $targetUnits = $filterUnitId !== ''
            ? $unitKerjas->where('peta_jabatan_id', $filterUnitId)->values()
            : $unitKerjas;

        if ($targetUnits->isEmpty()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'pegawais' => [],
                    'unit_kerjas' => $unitKerjas->values(),
                    'total' => 0,
                ],
            ], Response::HTTP_OK);
        }

        $rootIds = $targetUnits->pluck('peta_jabatan_id')->filter()->values()->all();
        $nodeToRoot = $this->collectSubtreeUnitMap($rootIds);
        $subtreeIds = array_keys($nodeToRoot);

        $unitNameByRootId = [];
        $unitNamesLower = [];
        foreach ($targetUnits as $u) {
            if ($u->peta_jabatan_id) {
                $unitNameByRootId[(string) $u->peta_jabatan_id] = $u->unit_kerja;
            }
            if ($u->unit_kerja) {
                $unitNamesLower[mb_strtolower(trim((string) $u->unit_kerja))] = $u->unit_kerja;
            }
        }

        $query = Pegawai::with([
            'penilaian:id,pegawai_id,penilaian',
        ])->select([
            'id',
            'pegawai_id',
            'nip',
            'name',
            'email',
            'unit_organisasi_name',
            'jabatan_name',
            'golongan',
            'avatar',
            'peta_jabatan_id',
        ]);

        $query->where(function ($q) use ($subtreeIds, $unitNamesLower) {
            if (!empty($subtreeIds)) {
                $q->whereIn('peta_jabatan_id', $subtreeIds);
            }
            if (!empty($unitNamesLower)) {
                $lowerKeys = array_keys($unitNamesLower);
                $placeholders = implode(',', array_fill(0, count($lowerKeys), '?'));
                $method = !empty($subtreeIds) ? 'orWhereRaw' : 'whereRaw';
                $q->{$method}("LOWER(TRIM(unit_organisasi_name)) IN ({$placeholders})", $lowerKeys);
            }
        });

        if ($request->filled('q')) {
            $keyword = trim((string) $request->query('q'));
            $query->where(function ($sub) use ($keyword) {
                $sub->where('name', 'ilike', "%{$keyword}%")
                    ->orWhere('nip', 'ilike', "%{$keyword}%")
                    ->orWhere('jabatan_name', 'ilike', "%{$keyword}%")
                    ->orWhere('unit_organisasi_name', 'ilike', "%{$keyword}%");
            });
        }

        $logService = app(PenilaianLogService::class);
        $filterKotak = $request->filled('kotak_talenta') ? (int) $request->query('kotak_talenta') : null;

        $pegawais = $query->orderBy('name')->get()->map(function ($p) use ($nodeToRoot, $unitNameByRootId, $unitNamesLower, $logService) {
            $rootId = $p->peta_jabatan_id ? ($nodeToRoot[(string) $p->peta_jabatan_id] ?? null) : null;
            $assignedUnit = $rootId ? ($unitNameByRootId[$rootId] ?? null) : null;
            if (!$assignedUnit && $p->unit_organisasi_name) {
                $assignedUnit = $unitNamesLower[mb_strtolower(trim((string) $p->unit_organisasi_name))] ?? null;
            }
            $computed = $p->penilaian ? $logService->computeScoresAndKotak($p->penilaian->penilaian) : null;
            $arr = $p->toArray();
            $arr['assigned_unit'] = $assignedUnit;
            $arr['penilaian'] = $computed ? [
                'kotak_talenta' => $computed['kotak_id'],
                'kotak_kategori' => $computed['kotak_kategori'] ?? null,
                'kotak_warna' => $computed['kotak_warna'] ?? null,
            ] : null;
            return $arr;
        });

        if ($filterKotak !== null && $filterKotak >= 1 && $filterKotak <= 9) {
            $pegawais = $pegawais->filter(
                fn ($p) => (int) ($p['penilaian']['kotak_talenta'] ?? 0) === $filterKotak
            )->values();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'pegawais' => $pegawais,
                'unit_kerjas' => $unitKerjas->values(),
                'total' => $pegawais->count(),
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Check if the logged-in counselor is allowed to view a specific employee's detail page.
     * Allowed when the employee belongs to the counselor's supervised unit(s) OR there is an active
     * counseling with status 'Diajukan' or 'Diterima' for this counselor and employee NIP.
     */
    public function canViewPegawaiDetail(Request $request, string $pegawai_nip)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        Konseling::autoRejectExpired();

        $konseling = Konseling::where('konselor_id', $konselor->id)
            ->whereIn('status', ['Diajukan', 'Diterima'])
            ->whereHas('pegawai', fn ($q) => $q->where('nip', $pegawai_nip))
            ->first();

        if ($konseling) {
            return response()->json([
                'success' => true,
                'allowed' => true,
                'reason' => 'konseling',
                'konseling_id' => $konseling->id,
            ], Response::HTTP_OK);
        }

        $targetPegawai = Pegawai::with('petaJabatan')
            ->where('nip', $pegawai_nip)
            ->first();

        $inUnit = $targetPegawai ? $this->isPegawaiInKonselorUnits($konselor, $targetPegawai) : false;

        return response()->json([
            'success' => true,
            'allowed' => $inUnit,
            'reason' => $inUnit ? 'unit_kerja' : null,
            'konseling_id' => null,
        ], Response::HTTP_OK);
    }

    /**
     * Save or update Formulir Diagnosa Awal Konsultan & counselor digital signature.
     */
    public function saveFormulirDiagnosa(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!in_array($konseling->status, ['Diterima', 'Selesai'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Formulir diagnosa hanya dapat diisi untuk sesi konseling yang berstatus Diterima atau Selesai.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $validated = $request->validate([
                'formulir_diagnosa' => 'required|array',
                'ttd_data_url' => 'nullable|string',
                'clear_ttd' => 'sometimes|boolean',
            ]);

            if (!empty($validated['clear_ttd'])) {
                if ($konseling->ttd_konselor_path && Storage::disk('local')->exists($konseling->ttd_konselor_path)) {
                    Storage::disk('local')->delete($konseling->ttd_konselor_path);
                }
                $konseling->ttd_konselor_path = null;
            } elseif (!empty($validated['ttd_data_url'])) {
                $dataUrl = trim($validated['ttd_data_url']);
                if (!preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,(.+)$/i', $dataUrl, $matches)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Format gambar tanda tangan tidak valid. Gunakan PNG, JPG, atau WEBP.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $ext = strtolower($matches[1]) === 'jpeg' ? 'jpg' : strtolower($matches[1]);
                $binary = base64_decode($matches[2], true);
                if ($binary === false || strlen($binary) > 2 * 1024 * 1024) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Ukuran file tanda tangan maksimal 2 MB.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                if ($konseling->ttd_konselor_path && Storage::disk('local')->exists($konseling->ttd_konselor_path)) {
                    Storage::disk('local')->delete($konseling->ttd_konselor_path);
                }

                $path = "konseling-ttd/{$konseling->id}.{$ext}";
                Storage::disk('local')->put($path, $binary);
                $konseling->ttd_konselor_path = $path;
            }

            $formulir = $validated['formulir_diagnosa'];
            $snapshot = Konseling::buildPegawaiAsesmenSnapshot($konseling->pegawai);

            // Enforce readonly Potensi (Bagian II) & Kompetensi (Bagian III) values from Pegawai's actual assessment
            if (isset($formulir['bagian2']) && is_array($formulir['bagian2'])) {
                foreach ($snapshot['potensi'] as $idx => $p) {
                    if (isset($formulir['bagian2'][$idx]) && is_array($formulir['bagian2'][$idx])) {
                        $formulir['bagian2'][$idx]['skor'] = $p['skor'];
                    }
                }
            }
            if (isset($formulir['bagian3']) && is_array($formulir['bagian3'])) {
                foreach ($snapshot['kompetensi'] as $idx => $k) {
                    if (isset($formulir['bagian3'][$idx]) && is_array($formulir['bagian3'][$idx])) {
                        $formulir['bagian3'][$idx]['standar_level'] = $k['standar_level'];
                        $formulir['bagian3'][$idx]['capaian_aktual'] = $k['capaian_aktual'];
                    }
                }
            }

            $konseling->formulir_diagnosa = $formulir;
            $konseling->formulir_diagnosa_updated_at = now();
            $konseling->save();

            $konseling->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'konselor:id,pegawai_id,status',
                'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
            ]);

            $ttdDataUrl = null;
            if ($konseling->ttd_konselor_path && Storage::disk('local')->exists($konseling->ttd_konselor_path)) {
                $ext = strtolower(pathinfo($konseling->ttd_konselor_path, PATHINFO_EXTENSION)) ?: 'png';
                $mime = $ext === 'jpg' ? 'image/jpeg' : "image/{$ext}";
                $ttdDataUrl = 'data:' . $mime . ';base64,' . base64_encode(Storage::disk('local')->get($konseling->ttd_konselor_path));
            }

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'ttd_data_url' => $ttdDataUrl,
                'message' => 'Formulir diagnosa dan pengesahan berhasil disimpan.',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi formulir diagnosa gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan formulir diagnosa',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Upload or replace an attachment for a specific question when counselor answers.
     */
    public function uploadQuestionAttachment(Request $request, string $id, string $questionId)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $request->validate([
                'attachment' => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,png,jpg,jpeg,webp,zip|max:10240',
            ]);

            $questions = $konseling->pertanyaan ?? [];
            $foundIdx = null;
            foreach ($questions as $idx => $q) {
                if (($q['id'] ?? null) === $questionId) {
                    $foundIdx = $idx;
                    break;
                }
            }

            if ($foundIdx === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pertanyaan tidak ditemukan pada sesi konseling ini.',
                ], Response::HTTP_NOT_FOUND);
            }

            $oldPath = $questions[$foundIdx]['attachment_path'] ?? null;
            if ($oldPath && Storage::disk('local')->exists($oldPath)) {
                Storage::disk('local')->delete($oldPath);
            }

            $file = $request->file('attachment');
            $path = $file->store("konseling-question-attachments/{$konseling->id}", 'local');

            $questions[$foundIdx]['attachment_path'] = $path;
            $questions[$foundIdx]['attachment_filename'] = $file->getClientOriginalName();
            $questions[$foundIdx]['attachment_size'] = $file->getSize();
            $questions[$foundIdx]['attachment_type'] = $file->getMimeType();

            $konseling->pertanyaan = $questions;
            $konseling->save();
            $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => 'Lampiran jawaban berhasil diunggah.',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi lampiran gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengunggah lampiran jawaban',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete an attachment for a specific question.
     */
    public function deleteQuestionAttachment(Request $request, string $id, string $questionId)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        $questions = $konseling->pertanyaan ?? [];
        $foundIdx = null;
        foreach ($questions as $idx => $q) {
            if (($q['id'] ?? null) === $questionId) {
                $foundIdx = $idx;
                break;
            }
        }

        if ($foundIdx === null) {
            return response()->json([
                'success' => false,
                'message' => 'Pertanyaan tidak ditemukan.',
            ], Response::HTTP_NOT_FOUND);
        }

        $oldPath = $questions[$foundIdx]['attachment_path'] ?? null;
        if ($oldPath && Storage::disk('local')->exists($oldPath)) {
            Storage::disk('local')->delete($oldPath);
        }

        unset(
            $questions[$foundIdx]['attachment_path'],
            $questions[$foundIdx]['attachment_filename'],
            $questions[$foundIdx]['attachment_size'],
            $questions[$foundIdx]['attachment_type']
        );

        $konseling->pertanyaan = $questions;
        $konseling->save();
        $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

        return response()->json([
            'success' => true,
            'data' => $konseling,
            'message' => 'Lampiran jawaban berhasil dihapus.',
        ], Response::HTTP_OK);
    }

    /**
     * Upload or replace an attachment for counselor's notes / summary.
     */
    public function uploadCatatanAttachment(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $request->validate([
                'attachment' => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,png,jpg,jpeg,webp,zip|max:10240',
            ]);

            if ($konseling->catatan_attachment_path && Storage::disk('local')->exists($konseling->catatan_attachment_path)) {
                Storage::disk('local')->delete($konseling->catatan_attachment_path);
            }

            $file = $request->file('attachment');
            $path = $file->store("konseling-catatan-attachments/{$konseling->id}", 'local');

            $konseling->catatan_attachment_path = $path;
            $konseling->catatan_attachment_filename = $file->getClientOriginalName();
            $konseling->catatan_attachment_size = $file->getSize();
            $konseling->catatan_attachment_type = $file->getMimeType();
            $konseling->save();
            $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => 'Lampiran catatan konselor berhasil diunggah.',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi lampiran gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengunggah lampiran catatan konselor',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete counselor's note attachment.
     */
    public function deleteCatatanAttachment(Request $request, string $id)
    {
        $konselor = $this->resolveKonselor($request);
        if (!$konselor) {
            return $this->forbiddenResponse();
        }

        $konseling = Konseling::where('id', $id)
            ->where('konselor_id', $konselor->id)
            ->first();

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konseling tidak ditemukan atau bukan milik Anda.',
            ], Response::HTTP_NOT_FOUND);
        }

        if ($konseling->catatan_attachment_path && Storage::disk('local')->exists($konseling->catatan_attachment_path)) {
            Storage::disk('local')->delete($konseling->catatan_attachment_path);
        }

        $konseling->catatan_attachment_path = null;
        $konseling->catatan_attachment_filename = null;
        $konseling->catatan_attachment_size = null;
        $konseling->catatan_attachment_type = null;
        $konseling->save();
        $konseling->load(['pegawai:' . self::PEGAWAI_COLUMNS]);

        return response()->json([
            'success' => true,
            'data' => $konseling,
            'message' => 'Lampiran catatan konselor berhasil dihapus.',
        ], Response::HTTP_OK);
    }
}
