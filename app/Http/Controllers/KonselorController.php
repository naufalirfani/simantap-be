<?php

namespace App\Http\Controllers;

use App\Models\Konselor;
use App\Models\KonselorUnitKerja;
use App\Models\PetaJabatan;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KonselorController extends Controller
{
    private const PEGAWAI_COLUMNS = 'id,pegawai_id,nip,name,email,unit_organisasi_name,jabatan_name,golongan,avatar,role';

    /**
     * Build map of eligible unit kerja (Unit Eselon II & Kantor Daerah) keyed by peta_jabatan.id.
     */
    private function getEligibleUnitKerjaMap(): array
    {
        $eselon2 = PetaJabatan::where('is_pusat', true)
            ->where('jenis_jabatan', 'ilike', 'ESELON II /%')
            ->whereNotNull('unit_kerja')
            ->select('id', 'unit_kerja', 'nama_jabatan', 'jenis_jabatan', 'is_pusat', 'level', 'order_index')
            ->orderBy('level')
            ->orderBy('order_index')
            ->get()
            ->unique(fn ($item) => mb_strtolower(trim($item->unit_kerja)));

        $kantorDaerah = PetaJabatan::where('is_pusat', false)
            ->where('level', 1)
            ->whereNotNull('unit_kerja')
            ->select('id', 'unit_kerja', 'nama_jabatan', 'jenis_jabatan', 'is_pusat', 'level', 'order_index')
            ->orderBy('order_index')
            ->orderBy('unit_kerja')
            ->get()
            ->unique(fn ($item) => mb_strtolower(trim($item->unit_kerja)));

        $map = [];

        foreach ($eselon2 as $item) {
            $map[$item->id] = [
                'id' => $item->id,
                'unit_kerja' => trim($item->unit_kerja),
                'nama_jabatan' => $item->nama_jabatan,
                'kategori' => 'eselon_2',
                'kategori_label' => 'Unit Eselon II',
                'level' => $item->level,
                'order_index' => $item->order_index,
            ];
        }

        foreach ($kantorDaerah as $item) {
            $map[$item->id] = [
                'id' => $item->id,
                'unit_kerja' => trim($item->unit_kerja),
                'nama_jabatan' => $item->nama_jabatan,
                'kategori' => 'kantor_daerah',
                'kategori_label' => 'Kantor Daerah',
                'level' => $item->level,
                'order_index' => $item->order_index,
            ];
        }

        return $map;
    }

    /**
     * List all talent management counselors with their handled work units and coverage stats.
     */
    public function index(Request $request)
    {
        try {
            $query = Konselor::with([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'unitKerjas' => function ($q) {
                    $q->orderBy('kategori')->orderBy('unit_kerja');
                },
                'jadwals' => function ($q) {
                    $q->where('is_active', true)->orderBy('hari')->orderBy('jam_mulai');
                },
                'unavailableDates' => function ($q) {
                    $q->where('tanggal', '>=', now()->toDateString())->orderBy('tanggal')->orderBy('jam_mulai');
                },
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
                        ->orWhereHas('unitKerjas', function ($uq) use ($k) {
                            $uq->where('unit_kerja', 'ilike', "%{$k}%");
                        });
                });
            }

            $konselors = $query->orderByDesc('created_at')->get();

            // Compute overall coverage stats
            $eligibleMap = $this->getEligibleUnitKerjaMap();
            $eselon2Total = count(array_filter($eligibleMap, fn ($u) => $u['kategori'] === 'eselon_2'));
            $daerahTotal = count(array_filter($eligibleMap, fn ($u) => $u['kategori'] === 'kantor_daerah'));

            $activeCovered = KonselorUnitKerja::whereHas('konselor', fn ($q) => $q->where('status', 'aktif'))
                ->select('peta_jabatan_id', 'kategori')
                ->distinct()
                ->get();

            $eselon2Covered = $activeCovered->where('kategori', 'eselon_2')->pluck('peta_jabatan_id')->unique()->count();
            $daerahCovered = $activeCovered->where('kategori', 'kantor_daerah')->pluck('peta_jabatan_id')->unique()->count();

            $totalKonselor = Konselor::count();
            $totalAktif = Konselor::where('status', 'aktif')->count();

            return response()->json([
                'success' => true,
                'data' => $konselors,
                'stats' => [
                    'total_konselor' => $totalKonselor,
                    'total_aktif' => $totalAktif,
                    'eselon_2_total' => $eselon2Total,
                    'eselon_2_covered' => $eselon2Covered,
                    'kantor_daerah_total' => $daerahTotal,
                    'kantor_daerah_covered' => $daerahCovered,
                ],
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data konselor manajemen talenta',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * List eligible work units (Eselon 2 & Kantor Daerah) with current counselor assignments.
     */
    public function unitKerjaOptions()
    {
        try {
            $eligibleMap = $this->getEligibleUnitKerjaMap();

            $assignments = KonselorUnitKerja::with([
                'konselor' => fn ($q) => $q->select('id', 'pegawai_id', 'status'),
                'konselor.pegawai:id,nip,name,avatar,jabatan_name',
            ])->get()->groupBy('peta_jabatan_id');

            $units = [];
            foreach ($eligibleMap as $id => $unit) {
                $assigned = ($assignments->get($id) ?? collect())
                    ->filter(fn ($a) => $a->konselor && $a->konselor->pegawai)
                    ->map(fn ($a) => [
                        'konselor_id' => $a->konselor->id,
                        'status' => $a->konselor->status,
                        'pegawai_id' => $a->konselor->pegawai->id,
                        'nip' => $a->konselor->pegawai->nip,
                        'name' => $a->konselor->pegawai->name,
                        'avatar' => $a->konselor->pegawai->avatar,
                        'jabatan_name' => $a->konselor->pegawai->jabatan_name,
                    ])
                    ->values();

                $unit['assigned_konselors'] = $assigned;
                $units[] = $unit;
            }

            return response()->json([
                'success' => true,
                'data' => $units,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil daftar unit kerja konselor',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Store a new talent management counselor and their assigned work units.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'pegawai_id' => 'required|uuid|exists:pegawai,id',
                'status' => 'nullable|in:aktif,nonaktif',
                'catatan' => 'nullable|string|max:500',
                'unit_kerja_ids' => 'required|array|min:1',
                'unit_kerja_ids.*' => 'required|uuid',
            ]);

            if (Konselor::where('pegawai_id', $validated['pegawai_id'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pegawai ini sudah terdaftar sebagai konselor manajemen talenta.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $eligibleMap = $this->getEligibleUnitKerjaMap();
            $uniqueUnitIds = array_values(array_unique($validated['unit_kerja_ids']));
            foreach ($uniqueUnitIds as $unitId) {
                if (!isset($eligibleMap[$unitId])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Salah satu unit kerja yang dipilih bukan Unit Eselon II atau Kantor Daerah yang valid.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $konselor = DB::transaction(function () use ($validated, $uniqueUnitIds, $eligibleMap) {
                $k = Konselor::create([
                    'pegawai_id' => $validated['pegawai_id'],
                    'status' => $validated['status'] ?? 'aktif',
                    'catatan' => $validated['catatan'] ?? null,
                ]);

                foreach ($uniqueUnitIds as $unitId) {
                    $meta = $eligibleMap[$unitId];
                    KonselorUnitKerja::create([
                        'konselor_id' => $k->id,
                        'peta_jabatan_id' => $unitId,
                        'unit_kerja' => $meta['unit_kerja'],
                        'kategori' => $meta['kategori'],
                    ]);
                }

                return $k;
            });

            $konselor->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'unitKerjas' => fn ($q) => $q->orderBy('kategori')->orderBy('unit_kerja'),
            ]);

            return response()->json([
                'success' => true,
                'data' => $konselor,
                'message' => 'Konselor manajemen talenta berhasil ditetapkan',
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
                'message' => 'Gagal menetapkan konselor manajemen talenta',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update an existing counselor and sync their assigned work units.
     */
    public function update(Request $request, string $id)
    {
        try {
            $konselor = Konselor::find($id);
            if (!$konselor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Konselor tidak ditemukan',
                ], Response::HTTP_NOT_FOUND);
            }

            $validated = $request->validate([
                'pegawai_id' => 'sometimes|required|uuid|exists:pegawai,id',
                'status' => 'nullable|in:aktif,nonaktif',
                'catatan' => 'nullable|string|max:500',
                'unit_kerja_ids' => 'required|array|min:1',
                'unit_kerja_ids.*' => 'required|uuid',
            ]);

            if (isset($validated['pegawai_id']) && $validated['pegawai_id'] !== $konselor->pegawai_id) {
                if (Konselor::where('pegawai_id', $validated['pegawai_id'])->where('id', '!=', $konselor->id)->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Pegawai tersebut sudah terdaftar sebagai konselor manajemen talenta.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $eligibleMap = $this->getEligibleUnitKerjaMap();
            $uniqueUnitIds = array_values(array_unique($validated['unit_kerja_ids']));
            foreach ($uniqueUnitIds as $unitId) {
                if (!isset($eligibleMap[$unitId])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Salah satu unit kerja yang dipilih bukan Unit Eselon II atau Kantor Daerah yang valid.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            DB::transaction(function () use ($konselor, $validated, $uniqueUnitIds, $eligibleMap) {
                $konselor->update([
                    'pegawai_id' => $validated['pegawai_id'] ?? $konselor->pegawai_id,
                    'status' => $validated['status'] ?? $konselor->status,
                    'catatan' => array_key_exists('catatan', $validated) ? $validated['catatan'] : $konselor->catatan,
                ]);

                $konselor->unitKerjas()->delete();

                foreach ($uniqueUnitIds as $unitId) {
                    $meta = $eligibleMap[$unitId];
                    KonselorUnitKerja::create([
                        'konselor_id' => $konselor->id,
                        'peta_jabatan_id' => $unitId,
                        'unit_kerja' => $meta['unit_kerja'],
                        'kategori' => $meta['kategori'],
                    ]);
                }
            });

            $konselor->load([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'unitKerjas' => fn ($q) => $q->orderBy('kategori')->orderBy('unit_kerja'),
            ]);

            return response()->json([
                'success' => true,
                'data' => $konselor,
                'message' => 'Data konselor manajemen talenta berhasil diperbarui',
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
                'message' => 'Gagal memperbarui konselor manajemen talenta',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Remove a counselor assignment.
     */
    public function destroy(string $id)
    {
        try {
            $konselor = Konselor::find($id);
            if (!$konselor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Konselor tidak ditemukan',
                ], Response::HTTP_NOT_FOUND);
            }

            $konselor->delete();

            return response()->json([
                'success' => true,
                'message' => 'Konselor manajemen talenta berhasil dihapus',
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus konselor manajemen talenta',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Check if a given NIP is an active talent management counselor.
     */
    public function byNip(string $nip)
    {
        try {
            $konselor = Konselor::with([
                'pegawai:' . self::PEGAWAI_COLUMNS,
                'unitKerjas' => fn ($q) => $q->orderBy('kategori')->orderBy('unit_kerja'),
            ])
                ->where('status', 'aktif')
                ->whereHas('pegawai', fn ($q) => $q->where('nip', $nip))
                ->first();

            return response()->json([
                'success' => true,
                'is_konselor' => (bool) $konselor,
                'data' => $konselor,
            ], Response::HTTP_OK);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memeriksa status konselor',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
