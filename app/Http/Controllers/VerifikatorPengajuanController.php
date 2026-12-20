<?php

namespace App\Http\Controllers;

use App\Models\Indikator;
use App\Models\PengajuanPenilaian;
use App\Models\SubIndikator;
use App\Models\VerifikatorPengajuan;
use App\Models\VerifikatorPengajuanIndikator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VerifikatorPengajuanController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,email,unit_organisasi_name,jabatan_name,golongan,avatar,role';

    public const PENEMPATAN_MENU_OPTIONS = [
        'rencana_suksesi',
        'approval_suksesor',
        'penetapan_talenta',
    ];

    private const ALLOWED_PENGAJUAN_SUBINDIKATOR_KEYWORDS = [
        'penugasan dalam jabatan nondefinitif',
        'penugasan dalam tim kerja',
        'penghargaan atas capaian kinerja',
        'diklat kepemimpinan',
        'diklat keahlian',
        'diklat penjenjangan',
    ];

    private function isAllowedPengajuanSubindikator(?string $name): bool
    {
        $lower = mb_strtolower((string) $name);
        foreach (self::ALLOWED_PENGAJUAN_SUBINDIKATOR_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve active VerifikatorPengajuan by NIP (X-User-Nip header or nip query).
     */
    private function resolveVerifikator(Request $request): ?VerifikatorPengajuan
    {
        $nip = trim((string) ($request->header('X-User-Nip') ?: $request->input('nip', '')));
        if ($nip === '') {
            return null;
        }

        return VerifikatorPengajuan::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'indikators.indikator:id,indikator,penilaian,bobot',
            'indikators.subindikator:id,indikator_id,subindikator,bobot',
            'indikators.subindikator.indikator:id,indikator,penilaian,bobot',
        ])
            ->where('status', 'aktif')
            ->whereHas('pegawai', fn ($q) => $q->where('nip', $nip))
            ->first();
    }

    private function formatVerifikator(VerifikatorPengajuan $v): array
    {
        $subindikatorList = $v->indikators
            ->filter(fn ($vi) => $vi->subindikator !== null)
            ->map(fn ($vi) => [
                'id' => $vi->subindikator->id,
                'subindikator' => $vi->subindikator->subindikator,
                'indikator' => $vi->subindikator->subindikator,
                'parent_indikator_id' => $vi->subindikator->indikator_id,
                'parent_indikator' => $vi->subindikator->indikator?->indikator,
                'penilaian' => $vi->subindikator->indikator?->penilaian,
                'bobot' => $vi->subindikator->bobot,
            ])
            ->values()
            ->all();

        $legacyIndikatorList = $v->indikators
            ->filter(fn ($vi) => $vi->subindikator === null && $vi->indikator !== null)
            ->map(fn ($vi) => [
                'id' => $vi->indikator->id,
                'indikator' => $vi->indikator->indikator,
                'bobot' => $vi->indikator->bobot,
            ])
            ->values()
            ->all();

        $indikatorList = !empty($subindikatorList) ? $subindikatorList : $legacyIndikatorList;

        $penempatanMenus = array_values(array_intersect(
            self::PENEMPATAN_MENU_OPTIONS,
            is_array($v->penempatan_menus) ? $v->penempatan_menus : []
        ));

        return [
            'id' => $v->id,
            'pegawai_id' => $v->pegawai_id,
            'pegawai' => $v->pegawai,
            'status' => $v->status,
            'catatan' => $v->catatan,
            'subindikators' => $subindikatorList,
            'subindikator_ids' => array_column($subindikatorList, 'id'),
            'indikators' => $indikatorList,
            'indikator_ids' => array_column($indikatorList, 'id'),
            'legacy_indikator_ids' => array_column($legacyIndikatorList, 'id'),
            'penempatan_menus' => $penempatanMenus,
            'created_at' => $v->created_at,
            'updated_at' => $v->updated_at,
        ];
    }

    /**
     * List all verifikator pengajuan assignments.
     */
    public function index(Request $request)
    {
        try {
            $query = VerifikatorPengajuan::with([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'indikators.indikator:id,indikator,penilaian,bobot',
                'indikators.subindikator:id,indikator_id,subindikator,bobot',
                'indikators.subindikator.indikator:id,indikator,penilaian,bobot',
            ]);

            if ($request->filled('status') && in_array($request->get('status'), ['aktif', 'nonaktif'], true)) {
                $query->where('status', $request->get('status'));
            }

            if ($request->filled('q')) {
                $k = trim((string) $request->get('q'));
                $query->where(function ($sub) use ($k) {
                    $sub->where('catatan', 'ilike', "%{$k}%")
                        ->orWhereHas('pegawai', function ($pq) use ($k) {
                            $pq->where('name', 'ilike', "%{$k}%")
                                ->orWhere('nip', 'ilike', "%{$k}%")
                                ->orWhere('jabatan_name', 'ilike', "%{$k}%")
                                ->orWhere('unit_organisasi_name', 'ilike', "%{$k}%");
                        })
                        ->orWhereHas('indikators.indikator', function ($iq) use ($k) {
                            $iq->where('indikator', 'ilike', "%{$k}%");
                        })
                        ->orWhereHas('indikators.subindikator', function ($sq) use ($k) {
                            $sq->where('subindikator', 'ilike', "%{$k}%");
                        });
                });
            }

            $list = $query->orderByDesc('created_at')->get()->map(fn ($v) => $this->formatVerifikator($v))->values();

            return response()->json([
                'success' => true,
                'data' => $list,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memuat daftar verifikator pengajuan',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * List all available SubIndikators eligible for Ajukan Penilaian with assigned verifikators.
     */
    public function indikatorOptions()
    {
        try {
            $subindikators = SubIndikator::with('indikator:id,indikator,penilaian,bobot')
                ->orderBy('subindikator')
                ->get()
                ->filter(fn ($sub) => $this->isAllowedPengajuanSubindikator($sub->subindikator))
                ->values();

            $assignments = VerifikatorPengajuanIndikator::with([
                'verifikatorPengajuan' => fn ($q) => $q->select('id', 'pegawai_id', 'status'),
                'verifikatorPengajuan.pegawai:id,nip,name,avatar,jabatan_name',
            ])->whereNotNull('subindikator_id')->get()->groupBy('subindikator_id');

            $data = $subindikators->map(function ($sub) use ($assignments) {
                $assigned = ($assignments->get($sub->id) ?? collect())
                    ->filter(fn ($a) => $a->verifikatorPengajuan && $a->verifikatorPengajuan->pegawai)
                    ->map(fn ($a) => [
                        'verifikator_id' => $a->verifikatorPengajuan->id,
                        'status' => $a->verifikatorPengajuan->status,
                        'pegawai_id' => $a->verifikatorPengajuan->pegawai->id,
                        'nip' => $a->verifikatorPengajuan->pegawai->nip,
                        'name' => $a->verifikatorPengajuan->pegawai->name,
                    ])
                    ->values();

                return [
                    'id' => $sub->id,
                    'subindikator' => $sub->subindikator,
                    'indikator' => $sub->subindikator,
                    'parent_indikator_id' => $sub->indikator_id,
                    'parent_indikator' => $sub->indikator?->indikator,
                    'penilaian' => $sub->indikator?->penilaian,
                    'bobot' => $sub->bobot,
                    'assigned_verifikators' => $assigned,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'data' => $data,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil daftar subindikator pengajuan',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Check if an employee (by NIP) is an active verifikator / has penempatan access.
     */
    public function byNip(string $nip)
    {
        $verifikator = VerifikatorPengajuan::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'indikators.indikator:id,indikator,penilaian,bobot',
            'indikators.subindikator:id,indikator_id,subindikator,bobot',
            'indikators.subindikator.indikator:id,indikator,penilaian,bobot',
        ])
            ->where('status', 'aktif')
            ->whereHas('pegawai', fn ($q) => $q->where('nip', $nip))
            ->first();

        if (!$verifikator) {
            return response()->json([
                'success' => true,
                'is_verifikator' => false,
                'has_penempatan_access' => false,
                'data' => null,
            ], Response::HTTP_OK);
        }

        $formatted = $this->formatVerifikator($verifikator);
        $hasIndikator = count($formatted['indikator_ids']) > 0;
        $hasPenempatan = count($formatted['penempatan_menus']) > 0;

        return response()->json([
            'success' => true,
            'is_verifikator' => $hasIndikator,
            'has_penempatan_access' => $hasPenempatan,
            'data' => $formatted,
        ], Response::HTTP_OK);
    }

    /**
     * Create a new VerifikatorPengajuan assignment.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'pegawai_id' => 'required|uuid|exists:pegawai,id',
                'status' => 'nullable|in:aktif,nonaktif',
                'catatan' => 'nullable|string|max:500',
                'subindikator_ids' => 'nullable|array',
                'subindikator_ids.*' => 'required|uuid|exists:subindikators,id',
                'indikator_ids' => 'nullable|array',
                'indikator_ids.*' => 'required|uuid|exists:indikators,id',
                'penempatan_menus' => 'nullable|array',
                'penempatan_menus.*' => 'required|in:rencana_suksesi,approval_suksesor,penetapan_talenta',
            ]);

            $subindikatorIds = array_values(array_unique($validated['subindikator_ids'] ?? []));
            $indikatorIds = array_values(array_unique($validated['indikator_ids'] ?? []));
            $penempatanMenus = array_values(array_unique($validated['penempatan_menus'] ?? []));

            if (empty($subindikatorIds) && empty($indikatorIds) && empty($penempatanMenus)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pilih minimal 1 subindikator pengajuan atau 1 akses menu Penempatan Talenta.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (VerifikatorPengajuan::where('pegawai_id', $validated['pegawai_id'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pegawai ini sudah terdaftar pada Verifikator Pengajuan & Akses Khusus.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $record = DB::transaction(function () use ($validated, $subindikatorIds, $indikatorIds, $penempatanMenus) {
                $v = VerifikatorPengajuan::create([
                    'pegawai_id' => $validated['pegawai_id'],
                    'status' => $validated['status'] ?? 'aktif',
                    'penempatan_menus' => $penempatanMenus,
                    'catatan' => $validated['catatan'] ?? null,
                ]);

                if (!empty($subindikatorIds)) {
                    $subs = SubIndikator::whereIn('id', $subindikatorIds)->get(['id', 'indikator_id']);
                    foreach ($subs as $sub) {
                        VerifikatorPengajuanIndikator::create([
                            'verifikator_pengajuan_id' => $v->id,
                            'indikator_id' => $sub->indikator_id,
                            'subindikator_id' => $sub->id,
                        ]);
                    }
                } else {
                    foreach ($indikatorIds as $indId) {
                        VerifikatorPengajuanIndikator::create([
                            'verifikator_pengajuan_id' => $v->id,
                            'indikator_id' => $indId,
                        ]);
                    }
                }

                return $v;
            });

            $record->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'indikators.indikator:id,indikator,penilaian,bobot',
                'indikators.subindikator:id,indikator_id,subindikator,bobot',
                'indikators.subindikator.indikator:id,indikator,penilaian,bobot',
            ]);

            return response()->json([
                'success' => true,
                'data' => $this->formatVerifikator($record),
                'message' => 'Verifikator pengajuan berhasil ditetapkan',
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
                'message' => 'Gagal menetapkan verifikator pengajuan',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update an existing VerifikatorPengajuan assignment.
     */
    public function update(Request $request, string $id)
    {
        try {
            $record = VerifikatorPengajuan::find($id);
            if (!$record) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data verifikator pengajuan tidak ditemukan',
                ], Response::HTTP_NOT_FOUND);
            }

            $validated = $request->validate([
                'pegawai_id' => 'sometimes|required|uuid|exists:pegawai,id',
                'status' => 'nullable|in:aktif,nonaktif',
                'catatan' => 'nullable|string|max:500',
                'subindikator_ids' => 'nullable|array',
                'subindikator_ids.*' => 'required|uuid|exists:subindikators,id',
                'indikator_ids' => 'nullable|array',
                'indikator_ids.*' => 'required|uuid|exists:indikators,id',
                'penempatan_menus' => 'nullable|array',
                'penempatan_menus.*' => 'required|in:rencana_suksesi,approval_suksesor,penetapan_talenta',
            ]);

            $subindikatorIds = array_values(array_unique($validated['subindikator_ids'] ?? []));
            $indikatorIds = array_values(array_unique($validated['indikator_ids'] ?? []));
            $penempatanMenus = array_values(array_unique($validated['penempatan_menus'] ?? []));

            if (empty($subindikatorIds) && empty($indikatorIds) && empty($penempatanMenus)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pilih minimal 1 subindikator pengajuan atau 1 akses menu Penempatan Talenta.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if (isset($validated['pegawai_id']) && $validated['pegawai_id'] !== $record->pegawai_id) {
                if (VerifikatorPengajuan::where('pegawai_id', $validated['pegawai_id'])->where('id', '!=', $record->id)->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai tersebut sudah terdaftar pada Verifikator Pengajuan.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            DB::transaction(function () use ($record, $validated, $subindikatorIds, $indikatorIds, $penempatanMenus) {
                $record->update([
                    'pegawai_id' => $validated['pegawai_id'] ?? $record->pegawai_id,
                    'status' => $validated['status'] ?? $record->status,
                    'penempatan_menus' => $penempatanMenus,
                    'catatan' => array_key_exists('catatan', $validated) ? $validated['catatan'] : $record->catatan,
                ]);

                VerifikatorPengajuanIndikator::where('verifikator_pengajuan_id', $record->id)->delete();
                if (!empty($subindikatorIds)) {
                    $subs = SubIndikator::whereIn('id', $subindikatorIds)->get(['id', 'indikator_id']);
                    foreach ($subs as $sub) {
                        VerifikatorPengajuanIndikator::create([
                            'verifikator_pengajuan_id' => $record->id,
                            'indikator_id' => $sub->indikator_id,
                            'subindikator_id' => $sub->id,
                        ]);
                    }
                } else {
                    foreach ($indikatorIds as $indId) {
                        VerifikatorPengajuanIndikator::create([
                            'verifikator_pengajuan_id' => $record->id,
                            'indikator_id' => $indId,
                        ]);
                    }
                }
            });

            $record->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'indikators.indikator:id,indikator,penilaian,bobot',
                'indikators.subindikator:id,indikator_id,subindikator,bobot',
                'indikators.subindikator.indikator:id,indikator,penilaian,bobot',
            ]);

            return response()->json([
                'success' => true,
                'data' => $this->formatVerifikator($record),
                'message' => 'Data verifikator pengajuan berhasil diperbarui',
            ], Response::HTTP_OK);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui verifikator pengajuan',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Delete a VerifikatorPengajuan assignment.
     */
    public function destroy(string $id)
    {
        $record = VerifikatorPengajuan::find($id);
        if (!$record) {
            return response()->json([
                'success' => false,
                'message' => 'Data verifikator pengajuan tidak ditemukan',
            ], Response::HTTP_NOT_FOUND);
        }

        $record->delete();

        return response()->json([
            'success' => true,
            'message' => 'Verifikator pengajuan berhasil dihapus',
        ], Response::HTTP_OK);
    }

    /**
     * Portal endpoint: list PengajuanPenilaian scoped strictly to the logged-in verifikator's assigned indikators.
     */
    public function portalPengajuans(Request $request)
    {
        $verifikator = $this->resolveVerifikator($request);
        if (!$verifikator) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan verifikator pengajuan yang aktif.',
            ], Response::HTTP_FORBIDDEN);
        }

        $formatted = $this->formatVerifikator($verifikator);
        $subindikatorIds = $formatted['subindikator_ids'] ?? [];
        $legacyIndikatorIds = $formatted['legacy_indikator_ids'] ?? [];

        if (empty($subindikatorIds) && empty($legacyIndikatorIds)) {
            return response()->json([
                'success' => true,
                'data' => [],
                'counts' => ['all' => 0, 'Diajukan' => 0, 'Diterima' => 0, 'Ditolak' => 0],
                'verifikator' => $formatted,
            ], Response::HTTP_OK);
        }

        $baseQuery = PengajuanPenilaian::with([
            'pegawai:' . self::PEGAWAI_COLUMNS,
            'subindikator.indikator:id,indikator,bobot',
            'instrumen',
        ])->where(function ($q) use ($subindikatorIds, $legacyIndikatorIds) {
            if (!empty($subindikatorIds)) {
                $q->whereIn('subindikator_id', $subindikatorIds);
            }
            if (!empty($legacyIndikatorIds)) {
                $method = !empty($subindikatorIds) ? 'orWhereHas' : 'whereHas';
                $q->{$method}('subindikator', fn ($sq) => $sq->whereIn('indikator_id', $legacyIndikatorIds));
            }
        });

        $counts = [
            'all' => (clone $baseQuery)->count(),
            'Diajukan' => (clone $baseQuery)->where('status', 'Diajukan')->count(),
            'Diterima' => (clone $baseQuery)->where('status', 'Diterima')->count(),
            'Ditolak' => (clone $baseQuery)->where('status', 'Ditolak')->count(),
        ];

        $query = clone $baseQuery;
        if ($request->filled('status') && in_array($request->get('status'), ['Diajukan', 'Diterima', 'Ditolak'], true)) {
            $query->where('status', $request->get('status'));
        }

        $filterSubOrIndId = $request->get('subindikator_id') ?: $request->get('indikator_id');
        if ($filterSubOrIndId) {
            if (in_array($filterSubOrIndId, $subindikatorIds, true)) {
                $query->where('subindikator_id', $filterSubOrIndId);
            } elseif (in_array($filterSubOrIndId, $legacyIndikatorIds, true)) {
                $query->whereHas('subindikator', fn ($q) => $q->where('indikator_id', $filterSubOrIndId));
            }
        }

        if ($request->filled('q')) {
            $k = trim((string) $request->get('q'));
            $query->where(function ($sub) use ($k) {
                $sub->whereHas('pegawai', function ($pq) use ($k) {
                    $pq->where('name', 'ilike', "%{$k}%")
                        ->orWhere('nip', 'ilike', "%{$k}%");
                })->orWhereHas('subindikator', function ($sq) use ($k) {
                    $sq->where('subindikator', 'ilike', "%{$k}%");
                });
            });
        }

        $items = $query->orderByDesc('created_at')->get()->map(function ($item) {
            $arr = $item->toArray();
            if ($item->bukti_dukung && !str_starts_with($item->bukti_dukung, 'http')) {
                $arr['file_url'] = url("/api/pengajuan-penilaians/{$item->id}/preview");
            } else {
                $arr['file_url'] = $item->bukti_dukung;
            }
            return $arr;
        })->values();

        return response()->json([
            'success' => true,
            'data' => $items,
            'counts' => $counts,
            'verifikator' => $formatted,
        ], Response::HTTP_OK);
    }

    /**
     * Portal endpoint: approve a PengajuanPenilaian only if it belongs to one of the verifikator's assigned indikators.
     */
    public function portalApprove(Request $request, string $id)
    {
        $verifikator = $this->resolveVerifikator($request);
        if (!$verifikator) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan verifikator pengajuan yang aktif.',
            ], Response::HTTP_FORBIDDEN);
        }

        $pengajuan = PengajuanPenilaian::with('subindikator')->find($id);
        if (!$pengajuan) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan penilaian tidak ditemukan.',
            ], Response::HTTP_NOT_FOUND);
        }

        $subindikatorIds = $verifikator->indikators->pluck('subindikator_id')->filter()->all();
        $legacyIndikatorIds = $verifikator->indikators->whereNull('subindikator_id')->pluck('indikator_id')->filter()->all();
        $allowed = in_array($pengajuan->subindikator_id, $subindikatorIds, true)
            || in_array($pengajuan->subindikator?->indikator_id, $legacyIndikatorIds, true);
        if (!$allowed) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki wewenang untuk menyetujui pengajuan pada subindikator ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (!$request->filled('catatan_admin') && $request->filled('catatan')) {
            $request->merge(['catatan_admin' => $request->input('catatan')]);
        }

        return app(PengajuanPenilaianController::class)->approve($request, $id);
    }

    /**
     * Portal endpoint: reject a PengajuanPenilaian only if it belongs to one of the verifikator's assigned indikators.
     */
    public function portalReject(Request $request, string $id)
    {
        $verifikator = $this->resolveVerifikator($request);
        if (!$verifikator) {
            return response()->json([
                'success' => false,
                'message' => 'Akses ditolak. Anda bukan verifikator pengajuan yang aktif.',
            ], Response::HTTP_FORBIDDEN);
        }

        $pengajuan = PengajuanPenilaian::with('subindikator')->find($id);
        if (!$pengajuan) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan penilaian tidak ditemukan.',
            ], Response::HTTP_NOT_FOUND);
        }

        $subindikatorIds = $verifikator->indikators->pluck('subindikator_id')->filter()->all();
        $legacyIndikatorIds = $verifikator->indikators->whereNull('subindikator_id')->pluck('indikator_id')->filter()->all();
        $allowed = in_array($pengajuan->subindikator_id, $subindikatorIds, true)
            || in_array($pengajuan->subindikator?->indikator_id, $legacyIndikatorIds, true);
        if (!$allowed) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki wewenang untuk menolak pengajuan pada subindikator ini.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (!$request->filled('catatan_admin') && $request->filled('catatan')) {
            $request->merge(['catatan_admin' => $request->input('catatan')]);
        }

        return app(PengajuanPenilaianController::class)->reject($request, $id);
    }
}
