<?php

namespace App\Http\Controllers;

use App\Models\LampiranAsesmen;
use App\Models\Pegawai;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

class LampiranAsesmenController extends Controller
{
    /**
     * Display a listing of lampiran asesmens.
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('per_page', 15);
            $perPage = min(max((int)$perPage, 1), 100);

            $withPagination = $request->boolean('with_pagination', true);

            $query = LampiranAsesmen::query()
                ->with('pegawai');

            // Filter by pegawai_id if provided
            if ($request->filled('pegawai_id')) {
                $query->where('pegawai_id', $request->get('pegawai_id'));
            }

            // Search by nama_asesmen if provided
            if ($request->filled('q')) {
                $q = $request->get('q');
                $query->where('nama_asesmen', 'ilike', "%{$q}%");
            }

            // Order by created_at descending
            $query->orderBy('created_at', 'desc');

            if ($withPagination) {
                $result = $query->paginate($perPage);
            } else {
                $result = $query->get();
            }

            return response()->json([
                'success' => true,
                'data' => $result,
            ], Response::HTTP_OK);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve lampiran asesmens',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Store a newly created lampiran asesmen in storage.
     * Supports both file upload and file_path string.
     * Files stored in: storage/app/private/lampiran-asesmen/{nama_asesmen_snake_case}/{hash}
     */
    public function store(Request $request)
    {
        try {
            // Handle both file upload and file_path string input
            if ($request->hasFile('file')) {
                // File upload validation
                $validated = $request->validate([
                    'pegawai_id' => 'required|uuid|exists:pegawai,id',
                    'nama_asesmen' => 'required|string|max:255',
                    'file' => 'required|file|max:10240', // max 10MB
                ]);

                $file = $request->file('file');
                $pegawaiId = $validated['pegawai_id'];
                $namaAsesmenSnake = Str::snake($validated['nama_asesmen']);
                $storageDirectory = "lampiran-asesmen/{$namaAsesmenSnake}";
                $storedFileName = $this->buildStoredFileName($file);
                
                // Store file in private storage: storage/app/private/lampiran-asesmen/{nama_asesmen_snake}/
                $filePath = $file->storeAs(
                    $storageDirectory,
                    $storedFileName,
                    'local'
                );

                $lampiranAsesmen = LampiranAsesmen::create([
                    'pegawai_id' => $pegawaiId,
                    'nama_asesmen' => $validated['nama_asesmen'],
                    'file_path' => $filePath,
                    'original_filename' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize(),
                    'file_type' => $file->getMimeType(),
                ]);
            } else {
                // String file_path input (fallback)
                $validated = $request->validate([
                    'pegawai_id' => 'required|uuid|exists:pegawai,id',
                    'nama_asesmen' => 'required|string|max:255',
                    'file_path' => 'required|string|max:255',
                ]);

                $lampiranAsesmen = LampiranAsesmen::create($validated);
            }

            return response()->json([
                'success' => true,
                'data' => $lampiranAsesmen,
                'message' => 'Lampiran asesmen created successfully',
            ], Response::HTTP_CREATED);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Display the specified lampiran asesmen.
     */
    public function show(string $id)
    {
        try {
            $lampiranAsesmen = LampiranAsesmen::with('pegawai')->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $lampiranAsesmen,
            ], Response::HTTP_OK);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran asesmen not found',
            ], Response::HTTP_NOT_FOUND);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update the specified lampiran asesmen in storage.
     * Supports file upload replacement.
     */
    public function update(Request $request, string $id)
    {
        try {
            $lampiranAsesmen = LampiranAsesmen::findOrFail($id);

            // Validation for update
            $validated = $request->validate([
                'pegawai_id' => 'sometimes|uuid|exists:pegawai,id',
                'nama_asesmen' => 'sometimes|string|max:255',
                'file_path' => 'sometimes|string|max:255',
                'file' => 'sometimes|file|max:10240', // max 10MB
            ]);

            // Handle file upload
            if ($request->hasFile('file')) {
                $file = $request->file('file');
                $pegawaiId = $validated['pegawai_id'] ?? $lampiranAsesmen->pegawai_id;
                $namaAsesmen = $validated['nama_asesmen'] ?? $lampiranAsesmen->nama_asesmen;
                $namaAsesmenSnake = Str::snake($namaAsesmen);
                $storageDirectory = "lampiran-asesmen/{$namaAsesmenSnake}";

                // Delete old file if it exists
                if ($lampiranAsesmen->file_path) {
                    Storage::disk('local')->delete($lampiranAsesmen->file_path);
                }

                $storedFileName = $this->buildStoredFileName($file);

                // Store new file
                $filePath = $file->storeAs(
                    $storageDirectory,
                    $storedFileName,
                    'local'
                );

                $validated['file_path'] = $filePath;
                $validated['original_filename'] = $file->getClientOriginalName();
                $validated['file_size'] = $file->getSize();
                $validated['file_type'] = $file->getMimeType();
            }

            $lampiranAsesmen->update($validated);

            return response()->json([
                'success' => true,
                'data' => $lampiranAsesmen,
                'message' => 'Lampiran asesmen updated successfully',
            ], Response::HTTP_OK);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran asesmen not found',
            ], Response::HTTP_NOT_FOUND);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update lampiran asesmen by pegawai_id and nama_asesmen (upsert).
     * Supports file upload.
     */
    public function updateByPegawaiAndNama(Request $request)
    {
        try {
            $validated = $request->validate([
                'pegawai_id' => 'required|uuid|exists:pegawai,id',
                'nama_asesmen' => 'required|string|max:255',
                'file' => 'sometimes|file|max:10240', // max 10MB
                'file_path' => 'sometimes|string|max:255',
            ]);

            $pegawaiId = $validated['pegawai_id'];
            $namaAsesmen = $validated['nama_asesmen'];

            // Find or create lampiran asesmen
            $lampiranAsesmen = LampiranAsesmen::where('pegawai_id', $pegawaiId)
                ->where('nama_asesmen', $namaAsesmen)
                ->first();

            // Handle file upload
            if ($request->hasFile('file')) {
                $res = $this->upsertLampiranFile($pegawaiId, $namaAsesmen, $request->file('file'));
                $lampiranAsesmen = $res['record'];
                $message = $res['updated'] ? 'Lampiran asesmen updated successfully' : 'Lampiran asesmen created successfully';
                $statusCode = $res['updated'] ? Response::HTTP_OK : Response::HTTP_CREATED;
            } else {
                $dataToSave = [
                    'pegawai_id' => $pegawaiId,
                    'nama_asesmen' => $namaAsesmen,
                ];

                if (isset($validated['file_path'])) {
                    $dataToSave['file_path'] = $validated['file_path'];
                }

                if ($lampiranAsesmen) {
                    $lampiranAsesmen->update($dataToSave);
                    $message = 'Lampiran asesmen updated successfully';
                    $statusCode = Response::HTTP_OK;
                } else {
                    $lampiranAsesmen = LampiranAsesmen::create($dataToSave);
                    $message = 'Lampiran asesmen created successfully';
                    $statusCode = Response::HTTP_CREATED;
                }
            }

            return response()->json([
                'success' => true,
                'data' => $lampiranAsesmen,
                'message' => $message,
            ], $statusCode);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Remove the specified lampiran asesmen from storage.
     */
    public function destroy(string $id)
    {
        try {
            $lampiranAsesmen = LampiranAsesmen::findOrFail($id);
            
            // Delete the file if it exists in storage
            if ($lampiranAsesmen->file_path) {
                Storage::disk('local')->delete($lampiranAsesmen->file_path);
            }
            
            $lampiranAsesmen->delete();

            return response()->json([
                'success' => true,
                'message' => 'Lampiran asesmen deleted successfully',
            ], Response::HTTP_OK);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran asesmen not found',
            ], Response::HTTP_NOT_FOUND);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Download the file attachment
     */
    public function download(string $id)
    {
        try {
            $lampiranAsesmen = LampiranAsesmen::findOrFail($id);

            if (!$lampiranAsesmen->file_path) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found',
                ], Response::HTTP_NOT_FOUND);
            }

            if (!Storage::disk('local')->exists($lampiranAsesmen->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File not found in storage',
                ], Response::HTTP_NOT_FOUND);
            }

            return Storage::disk('local')->download(
                $lampiranAsesmen->file_path,
                $lampiranAsesmen->original_filename ?? 'attachment'
            );
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran asesmen not found',
            ], Response::HTTP_NOT_FOUND);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to download file',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Build a safe, original-like filename.
     * If the same filename is uploaded in the same directory, it will overwrite.
     */
    private function buildStoredFileName(UploadedFile $file): string
    {
        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBaseName = Str::of($originalName)
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9\-_]+/', '_')
            ->trim('_')
            ->value();

        if ($safeBaseName === '') {
            $safeBaseName = 'file';
        }

        $extension = $file->getClientOriginalExtension();
        $extensionPart = $extension !== '' ? ".{$extension}" : '';

        return "{$safeBaseName}{$extensionPart}";
    }

    /**
     * Shared upsert helper for storing an assessment attachment file by pegawai_id & nama_asesmen.
     */
    private function upsertLampiranFile(string $pegawaiId, string $namaAsesmen, UploadedFile $file): array
    {
        $existing = LampiranAsesmen::where('pegawai_id', $pegawaiId)
            ->where('nama_asesmen', $namaAsesmen)
            ->first();

        $namaAsesmenSnake = Str::snake($namaAsesmen);
        $storageDirectory = "lampiran-asesmen/{$namaAsesmenSnake}";

        if ($existing && $existing->file_path) {
            Storage::disk('local')->delete($existing->file_path);
        }

        $storedFileName = $this->buildStoredFileName($file);
        $filePath = $file->storeAs($storageDirectory, $storedFileName, 'local');

        $dataToSave = [
            'pegawai_id' => $pegawaiId,
            'nama_asesmen' => $namaAsesmen,
            'file_path' => $filePath,
            'original_filename' => $file->getClientOriginalName(),
            'file_size' => $file->getSize(),
            'file_type' => $file->getMimeType(),
        ];

        if ($existing) {
            $existing->update($dataToSave);
            return ['record' => $existing->fresh(), 'updated' => true];
        }

        $created = LampiranAsesmen::create($dataToSave);
        return ['record' => $created, 'updated' => false];
    }

    /**
     * Normalize a name string for fuzzy filename matching (strip comma titles & punctuation).
     */
    private function normalizePersonName(string $raw): string
    {
        $base = explode(',', $raw)[0] ?? $raw;
        $clean = preg_replace('/\b(dr|drs|dra|ir|prof|h|hj)\b\.?/iu', ' ', $base);
        $clean = preg_replace('/[^a-z0-9\s]+/iu', ' ', (string) $clean);
        $clean = preg_replace('/\s+/', ' ', trim((string) $clean));
        return mb_strtolower($clean);
    }

    /**
     * Auto-map uploaded filenames to Pegawai records (by NIP first, then by normalized name).
     */
    public function bulkResolve(Request $request)
    {
        try {
            $validated = $request->validate([
                'filenames' => 'required|array|min:1',
                'filenames.*' => 'required|string|max:255',
            ]);

            $pegawais = Pegawai::select('id', 'nip', 'name', 'jabatan_name', 'unit_organisasi_name')
                ->orderBy('name')
                ->get();

            $indexed = $pegawais->map(function ($p) {
                $nipDigits = preg_replace('/\D+/', '', (string) $p->nip);
                return [
                    'id' => $p->id,
                    'nip' => $p->nip,
                    'name' => $p->name,
                    'jabatan_name' => $p->jabatan_name,
                    'unit_organisasi_name' => $p->unit_organisasi_name,
                    'nip_digits' => $nipDigits,
                    'norm_name' => $this->normalizePersonName((string) $p->name),
                ];
            })->values();

            // Sort descending by normalized name length so longer/more specific names match first
            $byNameLength = $indexed->sortByDesc(fn ($p) => mb_strlen($p['norm_name']))->values();

            $mappings = [];
            foreach ($validated['filenames'] as $filename) {
                $baseName = pathinfo($filename, PATHINFO_FILENAME);
                $fileDigits = preg_replace('/\D+/', '', $baseName);
                $normFile = mb_strtolower(preg_replace('/\s+/', ' ', trim((string) preg_replace('/[^a-z0-9\s]+/iu', ' ', $baseName))));

                $matched = null;
                $reason = 'unmatched';
                $candidates = [];

                // 1. Try matching by NIP (18-digit or exact NIP string)
                if (strlen($fileDigits) >= 8) {
                    $nipMatches = $indexed->filter(function ($p) use ($fileDigits, $baseName) {
                        if ($p['nip_digits'] === '') return false;
                        return str_contains($fileDigits, $p['nip_digits'])
                            || str_contains(str_replace([' ', '-', '.'], '', $baseName), $p['nip_digits']);
                    })->values();

                    if ($nipMatches->count() === 1) {
                        $matched = $nipMatches->first();
                        $reason = 'nip';
                    } elseif ($nipMatches->count() > 1) {
                        $reason = 'ambiguous';
                        $candidates = $nipMatches->take(5)->all();
                    }
                }

                // 2. Fallback: match by normalized employee name inside filename
                if (!$matched && $reason === 'unmatched' && $normFile !== '') {
                    $nameMatches = $byNameLength->filter(function ($p) use ($normFile) {
                        if (mb_strlen($p['norm_name']) < 3) return false;
                        return preg_match('/\b' . preg_quote($p['norm_name'], '/') . '\b/u', $normFile) === 1;
                    })->values();

                    if ($nameMatches->count() === 1) {
                        $matched = $nameMatches->first();
                        $reason = 'nama';
                    } elseif ($nameMatches->count() > 1) {
                        // Prefer exact full-string equality if one exists
                        $exact = $nameMatches->firstWhere('norm_name', $normFile);
                        if ($exact) {
                            $matched = $exact;
                            $reason = 'nama';
                        } else {
                            $reason = 'ambiguous';
                            $candidates = $nameMatches->take(5)->all();
                        }
                    }
                }

                $mappings[] = [
                    'filename' => $filename,
                    'match_reason' => $reason,
                    'matched_pegawai' => $matched ? [
                        'id' => $matched['id'],
                        'nip' => $matched['nip'],
                        'name' => $matched['name'],
                        'jabatan_name' => $matched['jabatan_name'],
                        'unit_organisasi_name' => $matched['unit_organisasi_name'],
                    ] : null,
                    'candidates' => array_map(fn ($c) => [
                        'id' => $c['id'],
                        'nip' => $c['nip'],
                        'name' => $c['name'],
                        'jabatan_name' => $c['jabatan_name'],
                    ], $candidates),
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'mappings' => $mappings,
                    'pegawais' => $indexed->map(fn ($p) => [
                        'id' => $p['id'],
                        'nip' => $p['nip'],
                        'name' => $p['name'],
                        'jabatan_name' => $p['jabatan_name'],
                    ])->values(),
                ],
            ], Response::HTTP_OK);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memetakan nama file lampiran',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Bulk upload assessment attachments mapped to pegawai_ids under a required nama_asesmen.
     */
    public function bulkUpload(Request $request)
    {
        try {
            $validated = $request->validate([
                'nama_asesmen' => 'required|string|max:255',
                'pegawai_ids' => 'required|array|min:1',
                'pegawai_ids.*' => 'required|uuid|exists:pegawai,id',
                'files' => 'required|array|min:1',
                'files.*' => 'required|file|max:10240',
            ]);

            $namaAsesmen = trim($validated['nama_asesmen']);
            $pegawaiIds = $validated['pegawai_ids'];
            $files = $request->file('files');

            if (count($pegawaiIds) !== count($files)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Jumlah pegawai dan file tidak sesuai.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $successCount = 0;
            $failedCount = 0;
            $results = [];

            foreach ($files as $idx => $file) {
                $pegawaiId = $pegawaiIds[$idx] ?? null;
                try {
                    $res = $this->upsertLampiranFile($pegawaiId, $namaAsesmen, $file);
                    $successCount++;
                    $results[] = [
                        'filename' => $file->getClientOriginalName(),
                        'pegawai_id' => $pegawaiId,
                        'status' => $res['updated'] ? 'updated' : 'created',
                        'success' => true,
                    ];
                } catch (\Throwable $e) {
                    $failedCount++;
                    $results[] = [
                        'filename' => $file->getClientOriginalName(),
                        'pegawai_id' => $pegawaiId,
                        'success' => false,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'nama_asesmen' => $namaAsesmen,
                    'success_count' => $successCount,
                    'failed_count' => $failedCount,
                    'results' => $results,
                ],
                'message' => "{$successCount} lampiran asesmen berhasil diunggah.",
            ], Response::HTTP_OK);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal',
                'errors' => $e->errors(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal melakukan bulk upload lampiran asesmen',
                'error' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
