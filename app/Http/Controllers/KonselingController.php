<?php

namespace App\Http\Controllers;

use App\Models\Indikator;
use App\Models\Konseling;
use App\Models\Konselor;
use App\Models\KonselorJadwal;
use App\Models\KonselorUnavailableDate;
use App\Models\KonselorUnitKerja;
use App\Models\Pegawai;
use App\Models\PetaJabatan;
use App\Models\SubIndikator;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class KonselingController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,email,unit_organisasi_name,jabatan_name,golongan,avatar,role,jenis_jabatan_id';

    /**
     * Walk up peta_jabatan hierarchy to find the employee's Eselon II or Kantor Daerah unit.
     */
    private function resolveTargetUnitForPegawai(Pegawai $pegawai): ?PetaJabatan
    {
        $curr = $pegawai->petaJabatan;
        $guard = 0;

        while ($curr && $guard < 12) {
            $isEselon2 = $curr->is_pusat && stripos((string) $curr->jenis_jabatan, 'ESELON II /') === 0;
            $isKantorDaerah = !$curr->is_pusat && (int) $curr->level === 1;

            if ($isEselon2 || $isKantorDaerah) {
                return $curr;
            }

            $curr = $curr->parent_id ? PetaJabatan::find($curr->parent_id) : null;
            $guard++;
        }

        // Fallback: match unit_organisasi_name against konselor_unit_kerja
        if ($pegawai->unit_organisasi_name) {
            $kUnit = KonselorUnitKerja::whereRaw('lower(unit_kerja) = ?', [mb_strtolower(trim($pegawai->unit_organisasi_name))])->first();
            if ($kUnit) {
                return PetaJabatan::find($kUnit->peta_jabatan_id);
            }
        }

        return null;
    }

    /**
     * Build available dates & hourly slots for a counselor over the next N days.
     */
    private function buildAvailableDatesForKonselor(Konselor $konselor, int $daysAhead = 14): array
    {
        $jadwals = KonselorJadwal::where('konselor_id', $konselor->id)
            ->where('is_active', true)
            ->orderBy('jam_mulai')
            ->get()
            ->groupBy('hari');

        if ($jadwals->isEmpty()) {
            return [];
        }

        $today = Carbon::today();
        $endDate = $today->copy()->addDays($daysAhead);

        $unavailable = KonselorUnavailableDate::where('konselor_id', $konselor->id)
            ->whereBetween('tanggal', [$today->toDateString(), $endDate->toDateString()])
            ->get()
            ->groupBy(fn ($u) => $u->tanggal->format('Y-m-d'));

        $booked = Konseling::where('konselor_id', $konselor->id)
            ->whereIn('status', ['Diajukan', 'Diterima'])
            ->whereBetween('tanggal', [$today->toDateString(), $endDate->toDateString()])
            ->get()
            ->groupBy(fn ($b) => $b->tanggal->format('Y-m-d'));

        $now = Carbon::now();
        $availableDates = [];

        for ($d = 0; $d <= $daysAhead; $d++) {
            $date = $today->copy()->addDays($d);
            $dateStr = $date->toDateString();
            $hari = $date->dayOfWeekIso; // 1 (Senin) - 7 (Minggu)

            $dayWindows = $jadwals->get($hari);
            if (!$dayWindows || $dayWindows->isEmpty()) {
                continue;
            }

            $dayUnavailable = $unavailable->get($dateStr) ?? collect();
            if ($dayUnavailable->contains(fn ($u) => $u->is_all_day)) {
                continue;
            }

            $dayBooked = $booked->get($dateStr) ?? collect();
            $slots = [];

            foreach ($dayWindows as $win) {
                $cursor = Carbon::createFromFormat('Y-m-d H:i', "{$dateStr} {$win->jam_mulai}");
                $winEnd = Carbon::createFromFormat('Y-m-d H:i', "{$dateStr} {$win->jam_selesai}");

                while ($cursor->lt($winEnd)) {
                    $slotEnd = $cursor->copy()->addHour();
                    if ($slotEnd->gt($winEnd)) {
                        $slotEnd = $winEnd->copy();
                    }

                    // Skip very short (< 30 min) trailing fragments
                    if ($cursor->diffInMinutes($slotEnd) < 30) {
                        break;
                    }

                    $sStart = $cursor->format('H:i');
                    $sEnd = $slotEnd->format('H:i');

                    // Skip slots that have already ended today (allow booking until jam_selesai)
                    $isPast = $date->isToday() && $slotEnd->lte($now);

                    // Check partial unavailable overlap
                    $isBlocked = $dayUnavailable->contains(function ($u) use ($sStart, $sEnd) {
                        if ($u->is_all_day) {
                            return true;
                        }
                        return $sStart < $u->jam_selesai && $sEnd > $u->jam_mulai;
                    });

                    // Check already booked overlap
                    $isBooked = $dayBooked->contains(function ($b) use ($sStart, $sEnd) {
                        return $sStart < $b->jam_selesai && $sEnd > $b->jam_mulai;
                    });

                    if (!$isPast && !$isBlocked && !$isBooked) {
                        $slots[] = [
                            'jam_mulai' => $sStart,
                            'jam_selesai' => $sEnd,
                        ];
                    }

                    $cursor->addHour();
                }
            }

            if (!empty($slots)) {
                $availableDates[] = [
                    'tanggal' => $dateStr,
                    'hari' => $hari,
                    'slots' => $slots,
                ];
            }
        }

        return $availableDates;
    }

    /**
     * Admin monitoring endpoint: list all counseling requests with filters and summary stats.
     */
    public function adminIndex(Request $request)
    {
        Konseling::autoRejectExpired();

        $query = Konseling::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'konselor:id,pegawai_id,status',
            'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
        ]);

        if ($request->filled('status') && in_array($request->get('status'), ['Diajukan', 'Diterima', 'Ditolak', 'Dibatalkan', 'Selesai'], true)) {
            $query->where('status', $request->get('status'));
        }

        if ($request->filled('konselor_id')) {
            $query->where('konselor_id', $request->get('konselor_id'));
        }

        if ($request->filled('unit_kerja')) {
            $query->where('unit_kerja', $request->get('unit_kerja'));
        }

        if ($request->filled('tanggal_dari')) {
            $query->whereDate('tanggal', '>=', $request->get('tanggal_dari'));
        }

        if ($request->filled('tanggal_sampai')) {
            $query->whereDate('tanggal', '<=', $request->get('tanggal_sampai'));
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
                    })
                    ->orWhereHas('konselor.pegawai', function ($kq) use ($k) {
                        $kq->where('name', 'ilike', "%{$k}%")
                            ->orWhere('nip', 'ilike', "%{$k}%");
                    });
            });
        }

        $list = $query->orderByDesc('tanggal')
            ->orderBy('jam_mulai')
            ->orderByDesc('created_at')
            ->get();

        $countsRaw = Konseling::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $unitKerjas = Konseling::whereNotNull('unit_kerja')
            ->distinct()
            ->orderBy('unit_kerja')
            ->pluck('unit_kerja')
            ->values();

        $konselors = Konselor::with('pegawai:id,nip,name')
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'name' => $k->pegawai?->name ?? '-',
                'nip' => $k->pegawai?->nip ?? '-',
            ])
            ->sortBy('name')
            ->values();

        return response()->json([
            'success' => true,
            'data' => $list,
            'stats' => [
                'total' => $countsRaw->sum(),
                'Diajukan' => (int) ($countsRaw['Diajukan'] ?? 0),
                'Diterima' => (int) ($countsRaw['Diterima'] ?? 0),
                'Selesai' => (int) ($countsRaw['Selesai'] ?? 0),
                'Ditolak' => (int) ($countsRaw['Ditolak'] ?? 0),
                'Dibatalkan' => (int) ($countsRaw['Dibatalkan'] ?? 0),
            ],
            'filters' => [
                'unit_kerjas' => $unitKerjas,
                'konselors' => $konselors,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Get counseling availability info for a given pegawai (matching their Eselon II / Kantor Daerah unit).
     */
    public function availableInfo(string $pegawai_id)
    {
        Konseling::autoRejectExpired();

        $pegawai = Pegawai::with('petaJabatan')->find($pegawai_id);
        if (!$pegawai) {
            return response()->json([
                'success' => false,
                'message' => 'Pegawai tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $targetUnit = $this->resolveTargetUnitForPegawai($pegawai);
        if (!$targetUnit) {
            return response()->json([
                'success' => true,
                'data' => [
                    'unit_kerja' => $pegawai->unit_organisasi_name,
                    'konselors' => [],
                ],
            ], Response::HTTP_OK);
        }

        $konselors = Konselor::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'jadwals' => fn ($q) => $q->where('is_active', true)->orderBy('hari')->orderBy('jam_mulai'),
        ])
            ->where('status', 'aktif')
            ->whereHas('unitKerjas', fn ($q) => $q->where('peta_jabatan_id', $targetUnit->id))
            ->get();

        $resultKonselors = $konselors->map(function ($k) {
            return [
                'id' => $k->id,
                'pegawai' => $k->pegawai,
                'jadwals' => $k->jadwals,
                'available_dates' => $this->buildAvailableDatesForKonselor($k, 14),
            ];
        })->values();

        $indikators = Indikator::with([
            'subIndikators' => fn ($q) => $q->where('isactive', true)->orderBy('subindikator'),
        ])->get()->map(function ($ind) {
            return [
                'id' => $ind->id,
                'indikator' => $ind->indikator ?? $ind->nama ?? '',
                'sub_indikators' => $ind->subIndikators->map(fn ($s) => [
                    'id' => $s->id,
                    'subindikator' => $s->subindikator,
                ])->values(),
            ];
        })->filter(fn ($ind) => $ind['sub_indikators']->isNotEmpty())->values();

        $defaultNoWa = $pegawai->no_wa ?: Konseling::where('pegawai_id', $pegawai->id)
            ->whereNotNull('no_wa')
            ->where('no_wa', '!=', '')
            ->orderByDesc('created_at')
            ->value('no_wa');

        return response()->json([
            'success' => true,
            'data' => [
                'unit_kerja' => $targetUnit->unit_kerja,
                'peta_jabatan_id' => $targetUnit->id,
                'konselors' => $resultKonselors,
                'indikators' => $indikators,
                'default_no_wa' => $defaultNoWa ?: '',
            ],
        ], Response::HTTP_OK);
    }

    /**
     * List counseling requests for a given pegawai.
     */
    public function byPegawai(string $pegawai_id)
    {
        Konseling::autoRejectExpired();

        $pegawai = Pegawai::find($pegawai_id);
        if (!$pegawai) {
            return response()->json([
                'success' => false,
                'message' => 'Pegawai tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $list = Konseling::with([
            'konselor:id,pegawai_id,status',
            'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
        ])
            ->where('pegawai_id', $pegawai_id)
            ->orderByDesc('created_at')
            ->get();

        $active = $list->first(fn ($item) => in_array($item->status, ['Diajukan', 'Diterima'], true));

        $defaultNoWa = $pegawai->no_wa ?: $list->first(fn ($item) => !empty($item->no_wa))?->no_wa;

        return response()->json([
            'success' => true,
            'data' => $list,
            'has_active_konseling' => (bool) $active,
            'active_konseling' => $active,
            'default_no_wa' => $defaultNoWa ?: '',
        ], Response::HTTP_OK);
    }

    /**
     * Submit a new counseling request from an employee.
     */
    public function store(Request $request)
    {
        try {
            Konseling::autoRejectExpired();

            $validated = $request->validate([
                'pegawai_id' => 'required|uuid|exists:pegawai,id',
                'konselor_id' => 'required|uuid|exists:konselors,id',
                'tanggal' => 'required|date|after_or_equal:today',
                'jam_mulai' => 'required|date_format:H:i',
                'jam_selesai' => 'required|date_format:H:i',
                'no_wa' => 'required|string|max:30|regex:/^[0-9+\-\s]{8,25}$/',
                'keperluan' => 'required|string|max:2000',
                'pertanyaan' => 'nullable|array',
                'pertanyaan.*' => 'required|string|max:1000',
                'subindikator_ids' => 'nullable|array',
                'subindikator_ids.*' => 'required|uuid|exists:subindikators,id',
            ], [
                'no_wa.required' => 'Nomor WhatsApp wajib diisi untuk komunikasi lebih lanjut.',
                'no_wa.regex' => 'Format Nomor WhatsApp tidak valid (minimal 8 digit angka).',
            ]);

            // Enforce 1 active counseling per employee until Selesai / Ditolak / Dibatalkan
            $hasActive = Konseling::where('pegawai_id', $validated['pegawai_id'])
                ->whereIn('status', ['Diajukan', 'Diterima'])
                ->exists();

            if ($hasActive) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda masih memiliki pengajuan konseling yang aktif (Diajukan atau Diterima). Selesaikan atau tunggu hasil konseling tersebut sebelum mengajukan lagi.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $pegawai = Pegawai::with('petaJabatan')->find($validated['pegawai_id']);
            $targetUnit = $this->resolveTargetUnitForPegawai($pegawai);

            $konselor = Konselor::where('id', $validated['konselor_id'])
                ->where('status', 'aktif')
                ->first();

            if (!$konselor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Konselor tidak aktif atau tidak ditemukan.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($targetUnit && !$konselor->unitKerjas()->where('peta_jabatan_id', $targetUnit->id)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Konselor yang dipilih tidak mengampu unit kerja Anda.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Verify the selected date & slot is actually available
            $availableDates = $this->buildAvailableDatesForKonselor($konselor, 30);
            $matchedDate = collect($availableDates)->firstWhere('tanggal', $validated['tanggal']);
            $matchedSlot = $matchedDate
                ? collect($matchedDate['slots'])->first(
                    fn ($s) => $s['jam_mulai'] === $validated['jam_mulai'] && $s['jam_selesai'] === $validated['jam_selesai']
                )
                : null;

            if (!$matchedSlot) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jadwal atau slot waktu yang dipilih sudah tidak tersedia. Silakan pilih slot lain.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $formattedQuestions = [];
            foreach (($validated['pertanyaan'] ?? []) as $qText) {
                $clean = trim((string) $qText);
                if ($clean !== '') {
                    $formattedQuestions[] = [
                        'id' => (string) Str::uuid(),
                        'pertanyaan' => $clean,
                        'jawaban' => null,
                        'answered_at' => null,
                    ];
                }
            }

            $formattedSubIndikators = [];
            if (!empty($validated['subindikator_ids'])) {
                $subIds = array_values(array_unique($validated['subindikator_ids']));
                $subs = SubIndikator::with('indikator')->whereIn('id', $subIds)->get()->keyBy('id');
                foreach ($subIds as $sid) {
                    $sub = $subs->get($sid);
                    if ($sub) {
                        $formattedSubIndikators[] = [
                            'indikator_id' => $sub->indikator_id,
                            'indikator_name' => $sub->indikator?->indikator ?? '-',
                            'subindikator_id' => $sub->id,
                            'subindikator_name' => $sub->subindikator,
                            'saran_konselor' => null,
                            'answered_at' => null,
                        ];
                    }
                }
            }

            $konseling = DB::transaction(function () use ($validated, $konselor, $targetUnit, $pegawai, $formattedQuestions, $formattedSubIndikators) {
                $slotTaken = Konseling::where('konselor_id', $konselor->id)
                    ->whereIn('status', ['Diajukan', 'Diterima'])
                    ->whereDate('tanggal', $validated['tanggal'])
                    ->where('jam_mulai', '<', $validated['jam_selesai'])
                    ->where('jam_selesai', '>', $validated['jam_mulai'])
                    ->lockForUpdate()
                    ->exists();

                if ($slotTaken) {
                    return null;
                }

                $cleanNoWa = trim((string) $validated['no_wa']);
                if ($pegawai->no_wa !== $cleanNoWa) {
                    $pegawai->no_wa = $cleanNoWa;
                    $pegawai->saveQuietly();
                }

                return Konseling::create([
                    'pegawai_id' => $validated['pegawai_id'],
                    'konselor_id' => $konselor->id,
                    'unit_kerja' => $targetUnit?->unit_kerja ?? $pegawai->unit_organisasi_name,
                    'no_wa' => $cleanNoWa,
                    'tanggal' => $validated['tanggal'],
                    'jam_mulai' => $validated['jam_mulai'],
                    'jam_selesai' => $validated['jam_selesai'],
                    'keperluan' => trim($validated['keperluan']),
                    'pertanyaan' => $formattedQuestions,
                    'subindikator_konsultasi' => $formattedSubIndikators,
                    'status' => 'Diajukan',
                ]);
            });

            if (!$konseling) {
                return response()->json([
                    'success' => false,
                    'message' => 'Slot waktu tersebut baru saja dipesan oleh pegawai lain. Silakan pilih waktu lain.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $konseling->load([
                'konselor:id,pegawai_id,status',
                'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
            ]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => 'Pengajuan konsultasi berhasil dikirim',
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
                'message' => 'Gagal mengajukan konsultasi',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete a counseling request (only allowed if status is still 'Diajukan').
     */
    public function destroy(Request $request, string $id)
    {
        $konseling = Konseling::find($id);
        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan konsultasi tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        // Optional ownership check if pegawai_id or X-User-Nip is supplied
        $pegawaiId = $request->input('pegawai_id');
        if ($pegawaiId && $konseling->pegawai_id !== $pegawaiId) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak berhak menghapus pengajuan konsultasi ini',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($konseling->status !== 'Diajukan') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya pengajuan dengan status Diajukan yang dapat dihapus.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $konseling->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan konsultasi berhasil dihapus',
        ], Response::HTTP_OK);
    }

    /**
     * Stream or download uploaded consultation video recording.
     */
    public function downloadRekaman(string $id)
    {
        $konseling = Konseling::find($id);
        if (!$konseling || $konseling->rekaman_type !== 'file' || !$konseling->rekaman_path) {
            return response()->json([
                'success' => false,
                'message' => 'Rekaman konsultasi tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!Storage::disk('local')->exists($konseling->rekaman_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File rekaman tidak ditemukan di server',
            ], Response::HTTP_NOT_FOUND);
        }

        $fullPath = Storage::disk('local')->path($konseling->rekaman_path);
        $filename = $konseling->rekaman_filename ?: basename($fullPath);

        return response()->file($fullPath, [
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Retrieve saved Formulir Diagnosa & counselor signature data URL for viewing or PDF export.
     */
    public function getDiagnosa(string $id)
    {
        $konseling = Konseling::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'konselor:id,pegawai_id,status',
            'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
        ])->find($id);

        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Data konseling tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $ttdDataUrl = null;
        if ($konseling->ttd_konselor_path && Storage::disk('local')->exists($konseling->ttd_konselor_path)) {
            $ext = strtolower(pathinfo($konseling->ttd_konselor_path, PATHINFO_EXTENSION)) ?: 'png';
            $mime = $ext === 'jpg' ? 'image/jpeg' : "image/{$ext}";
            $ttdDataUrl = 'data:' . $mime . ';base64,' . base64_encode(Storage::disk('local')->get($konseling->ttd_konselor_path));
        }

        return response()->json([
            'success' => true,
            'data' => [
                'konseling' => $konseling,
                'formulir_diagnosa' => $konseling->formulir_diagnosa,
                'pegawai_asesmen' => Konseling::buildPegawaiAsesmenSnapshot($konseling->pegawai),
                'ttd_data_url' => $ttdDataUrl,
                'updated_at' => $konseling->formulir_diagnosa_updated_at,
            ],
        ], Response::HTTP_OK);
    }

    /**
     * Download or preview a counselor's attachment for a specific question.
     */
    public function downloadQuestionAttachment(string $id, string $questionId)
    {
        $konseling = Konseling::find($id);
        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Data konseling tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $questions = $konseling->pertanyaan ?? [];
        $matched = null;
        foreach ($questions as $q) {
            if (($q['id'] ?? null) === $questionId) {
                $matched = $q;
                break;
            }
        }

        if (!$matched || empty($matched['attachment_path'])) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran pertanyaan tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!Storage::disk('local')->exists($matched['attachment_path'])) {
            return response()->json([
                'success' => false,
                'message' => 'File lampiran tidak ditemukan di server',
            ], Response::HTTP_NOT_FOUND);
        }

        $fullPath = Storage::disk('local')->path($matched['attachment_path']);
        $filename = $matched['attachment_filename'] ?: basename($fullPath);

        return response()->file($fullPath, [
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Download or preview counselor's note attachment.
     */
    public function downloadCatatanAttachment(string $id)
    {
        $konseling = Konseling::find($id);
        if (!$konseling || empty($konseling->catatan_attachment_path)) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran catatan konselor tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        if (!Storage::disk('local')->exists($konseling->catatan_attachment_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File lampiran tidak ditemukan di server',
            ], Response::HTTP_NOT_FOUND);
        }

        $fullPath = Storage::disk('local')->path($konseling->catatan_attachment_path);
        $filename = $konseling->catatan_attachment_filename ?: basename($fullPath);

        return response()->file($fullPath, [
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Allow Admin to change counseling status freely regardless of current status.
     */
    public function adminUpdateStatus(Request $request, string $id)
    {
        $konseling = Konseling::find($id);
        if (!$konseling) {
            return response()->json([
                'success' => false,
                'message' => 'Data konseling tidak ditemukan.',
            ], Response::HTTP_NOT_FOUND);
        }

        try {
            $validated = $request->validate([
                'status' => 'required|in:Diajukan,Diterima,Selesai,Ditolak,Dibatalkan',
                'catatan_konselor' => 'nullable|string|max:4000',
            ]);

            $newStatus = $validated['status'];
            $update = ['status' => $newStatus];
            $now = now();

            if ($newStatus === 'Diterima') {
                $update['approved_at'] = $konseling->approved_at ?? $now;
            } elseif ($newStatus === 'Ditolak') {
                $update['rejected_at'] = $now;
            } elseif ($newStatus === 'Dibatalkan') {
                $update['cancelled_at'] = $now;
            } elseif ($newStatus === 'Selesai') {
                $update['completed_at'] = $now;
            } elseif ($newStatus === 'Diajukan') {
                $update['approved_at'] = null;
                $update['rejected_at'] = null;
                $update['cancelled_at'] = null;
                $update['completed_at'] = null;
            }

            if (array_key_exists('catatan_konselor', $validated)) {
                $update['catatan_konselor'] = $validated['catatan_konselor'];
            }

            $konseling->update($update);
            $konseling->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'konselor:id,pegawai_id,status',
                'konselor.pegawai:' . self::PEGAWAI_COLUMNS,
            ]);

            return response()->json([
                'success' => true,
                'data' => $konseling,
                'message' => "Status konseling berhasil diubah menjadi {$newStatus}.",
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
