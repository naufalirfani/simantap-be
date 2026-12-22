<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DaftarKotakController;
use App\Http\Controllers\IndikatorController;
use App\Http\Controllers\InstrumenController;
use App\Http\Controllers\KonselingController;
use App\Http\Controllers\KonselorController;
use App\Http\Controllers\KonselorPortalController;
use App\Http\Controllers\KotakTalentaCutoffController;
use App\Http\Controllers\LampiranAsesmenController;
use App\Http\Controllers\PegawaiController;
use App\Http\Controllers\PengajuanPenilaianController;
use App\Http\Controllers\PengembanganStatistikController;
use App\Http\Controllers\PenilaianController;
use App\Http\Controllers\PenilaianLogController;
use App\Http\Controllers\PetaJabatanController;
use App\Http\Controllers\RencanaSuksesiController;
use App\Http\Controllers\RiwayatAsesmenController;
use App\Http\Controllers\SettingBobot360Controller;
use App\Http\Controllers\StandarKompetensiMskController;
use App\Http\Controllers\StatistikController;
use App\Http\Controllers\SubIndikatorController;
use App\Http\Controllers\SuksesorController;
use App\Http\Controllers\SyaratSuksesiController;
use App\Http\Controllers\UmpanBalik360Controller;
use App\Http\Controllers\VerifikatorPengajuanController;
use Illuminate\Support\Facades\Route;

// Admin Authentication Routes (no middleware)
Route::middleware(['log.api.requests', 'verify.api.token', 'whitelist.ip'])->post('admin/login', [AuthController::class, 'login']);
Route::middleware(['log.api.requests', 'verify.api.token', 'whitelist.ip'])->post('admin/logout', [AuthController::class, 'logout']);
Route::middleware(['log.api.requests', 'verify.api.token', 'whitelist.ip'])->post('admin/verify', [AuthController::class, 'verify']);

// Public proxy for employee photo (<img> tags cannot send X-API-TOKEN)
Route::get('pegawai/{nip}/foto', [PegawaiController::class, 'foto']);

// Apply API token, logging and IP whitelist middleware to all API routes
Route::middleware(['log.api.requests', 'verify.api.token', 'whitelist.ip'])->group(function () {

    // Indikator Routes
    Route::apiResource('indikators', IndikatorController::class);

    // SubIndikator Routes
    Route::apiResource('subindikators', SubIndikatorController::class);
    // Bulk update bobot for subindikators; updates parent indikator bobot automatically
    Route::post('subindikators/bulk-bobot', [SubIndikatorController::class, 'bulkUpdateBobot']);

    // Instrumen Routes
    Route::apiResource('instrumens', InstrumenController::class);

    // Peta Jabatan Routes
    Route::get('peta-jabatan', [PetaJabatanController::class, 'index']);
    Route::get('peta-jabatan/tree', [PetaJabatanController::class, 'tree']);
    Route::get('peta-jabatan/tree-by-unit-kerja', [PetaJabatanController::class, 'treeByUnitKerja']);
    Route::post('peta-jabatan/sync', [PetaJabatanController::class, 'sync']);
    Route::get('peta-jabatan/{id}', [PetaJabatanController::class, 'show']);

    // Pegawai Routes
    Route::get('pegawai', [PegawaiController::class, 'index']);
    Route::post('pegawai/sync', [PegawaiController::class, 'sync']);
    Route::get('pegawai/rekomendasi/{peta_jabatan_id}/export', [PegawaiController::class, 'exportRecommend']);
    Route::get('pegawai/rekomendasi/{peta_jabatan_id}', [PegawaiController::class, 'recommend']);
    Route::get('pegawai/{nip}', [PegawaiController::class, 'show']);

    // Penilaian Log Perubahan Kotak Talenta Routes
    Route::get('penilaian-logs', [PenilaianLogController::class, 'index']);
    Route::get('penilaian-logs/pegawai/{pegawai_id}', [PenilaianLogController::class, 'byPegawai']);

    // Penilaian Routes
    // Custom routes must be declared BEFORE apiResource to prevent {penilaian} wildcard from catching them
    Route::post('penilaians/sync', [PenilaianController::class, 'sync']);
    Route::get('penilaians/sync-status', [PenilaianController::class, 'syncStatus']);
    Route::post('penilaians/bulk', [PenilaianController::class, 'bulk']);
    Route::apiResource('penilaians', PenilaianController::class);
    Route::get('riwayat-asesmens/nama-asesmen', [RiwayatAsesmenController::class, 'uniqueNamaAsesmen']);
    Route::get('riwayat-asesmens/pegawai/{pegawai_id}', [RiwayatAsesmenController::class, 'showByPegawai']);
    Route::apiResource('riwayat-asesmens', RiwayatAsesmenController::class);
    // Standar Kompetensi MSK CRUD
    Route::apiResource('standar-kompetensi-msk', StandarKompetensiMskController::class);
    // Bulk update standar kompetensi
    Route::post('standar-kompetensi-msk/bulk', [StandarKompetensiMskController::class, 'bulkUpdate']);

    // Syarat Suksesi Routes
    Route::apiResource('syarat-suksesi', SyaratSuksesiController::class);

    // Suksesor Routes
    Route::get('suksesor', [SuksesorController::class, 'index']);
    Route::get('suksesor/{peta_jabatan_id}', [SuksesorController::class, 'show']);
    Route::post('suksesor', [SuksesorController::class, 'store']);
    Route::delete('suksesor/{peta_jabatan_id}', [SuksesorController::class, 'destroy']);

    // Rencana Suksesi & Penempatan Talenta Pipeline Routes
    Route::get('rencana-suksesi/counts', [RencanaSuksesiController::class, 'counts']);
    Route::get('rencana-suksesi', [RencanaSuksesiController::class, 'index']);
    Route::post('rencana-suksesi', [RencanaSuksesiController::class, 'store']);
    Route::post('rencana-suksesi/{id}/forward', [RencanaSuksesiController::class, 'forwardToApproval']);
    Route::post('rencana-suksesi/{id}/approve', [RencanaSuksesiController::class, 'approve']);
    Route::post('rencana-suksesi/{id}/reject', [RencanaSuksesiController::class, 'reject']);
    Route::post('rencana-suksesi/{id}/tetapkan', [RencanaSuksesiController::class, 'tetapkan']);
    Route::delete('rencana-suksesi/{id}', [RencanaSuksesiController::class, 'destroy']);

    // Statistik Routes
    Route::get('statistik', [StatistikController::class, 'index']);
    Route::post('statistik/sync', [StatistikController::class, 'sync']);

    // Pengembangan Statistik Routes
    Route::get('pengembangan/statistik', [PengembanganStatistikController::class, 'index']);
    // Daftar Kotak (intervals + kotak) Routes
    Route::get('daftar-kotak', [DaftarKotakController::class, 'index']);
    Route::post('daftar-kotak', [DaftarKotakController::class, 'store']);

    // Lampiran Asesmen Routes
    // Custom routes must be declared BEFORE apiResource to prevent {lampiran-asesmen} wildcard from catching them
    Route::get('lampiran-asesmens/{id}/download', [LampiranAsesmenController::class, 'download']);
    Route::post('lampiran-asesmens/by-pegawai-and-nama', [LampiranAsesmenController::class, 'updateByPegawaiAndNama']);
    Route::post('lampiran-asesmens/bulk-resolve', [LampiranAsesmenController::class, 'bulkResolve']);
    Route::post('lampiran-asesmens/bulk-upload', [LampiranAsesmenController::class, 'bulkUpload']);
    Route::apiResource('lampiran-asesmens', LampiranAsesmenController::class);

    // Pengajuan Penilaian Routes
    // Custom routes must be declared BEFORE apiResource to prevent {pengajuan-penilaian} wildcard from catching them
    Route::get('pengajuan-penilaians/{id}/download', [PengajuanPenilaianController::class, 'download'])->name('pengajuan-penilaians.download');
    Route::post('pengajuan-penilaians/{id}/approve', [PengajuanPenilaianController::class, 'approve']);
    Route::post('pengajuan-penilaians/{id}/reject', [PengajuanPenilaianController::class, 'reject']);
    Route::post('pengajuan-penilaians/{id}/status', [PengajuanPenilaianController::class, 'updateStatus']);
    Route::apiResource('pengajuan-penilaians', PengajuanPenilaianController::class);

    // Setting Bobot 360 Routes
    Route::get('settings/bobot-360', [SettingBobot360Controller::class, 'index']);
    Route::post('settings/bobot-360', [SettingBobot360Controller::class, 'store']);

    // Umpan Balik 360 Routes
    Route::post('umpan-balik-360/sync', [UmpanBalik360Controller::class, 'sync']);

    // Konselor Manajemen Talenta Routes
    Route::get('konselors/by-nip/{nip}', [KonselorController::class, 'byNip']);
    Route::get('konselors/unit-kerja-options', [KonselorController::class, 'unitKerjaOptions']);
    Route::get('konselors', [KonselorController::class, 'index']);
    Route::post('konselors', [KonselorController::class, 'store']);
    Route::put('konselors/{id}', [KonselorController::class, 'update']);
    Route::delete('konselors/{id}', [KonselorController::class, 'destroy']);

    // Konselor Portal Routes (strictly scoped to logged-in counselor via X-User-Nip)
    Route::get('konselor-portal/pegawais', [KonselorPortalController::class, 'getUnitPegawais']);
    Route::get('konselor-portal/pegawai/{pegawai_nip}/access', [KonselorPortalController::class, 'canViewPegawaiDetail']);
    Route::get('konselor-portal/jadwals', [KonselorPortalController::class, 'getJadwals']);
    Route::post('konselor-portal/jadwals/sync', [KonselorPortalController::class, 'syncJadwals']);
    Route::post('konselor-portal/unavailable-dates', [KonselorPortalController::class, 'storeUnavailableDate']);
    Route::delete('konselor-portal/unavailable-dates/{id}', [KonselorPortalController::class, 'destroyUnavailableDate']);
    Route::get('konselor-portal/konselings', [KonselorPortalController::class, 'getKonselings']);
    Route::post('konselor-portal/konselings/{id}/status', [KonselorPortalController::class, 'updateKonselingStatus']);
    Route::post('konselor-portal/konselings/{id}/answer-questions', [KonselorPortalController::class, 'answerQuestions']);
    Route::post('konselor-portal/konselings/{id}/rekaman', [KonselorPortalController::class, 'uploadRekaman']);
    Route::delete('konselor-portal/konselings/{id}/rekaman', [KonselorPortalController::class, 'deleteRekaman']);
    Route::post('konselor-portal/konselings/{id}/diagnosa', [KonselorPortalController::class, 'saveFormulirDiagnosa']);
    Route::post('konselor-portal/konselings/{id}/questions/{question_id}/attachment', [KonselorPortalController::class, 'uploadQuestionAttachment']);
    Route::delete('konselor-portal/konselings/{id}/questions/{question_id}/attachment', [KonselorPortalController::class, 'deleteQuestionAttachment']);
    Route::post('konselor-portal/konselings/{id}/catatan-attachment', [KonselorPortalController::class, 'uploadCatatanAttachment']);
    Route::delete('konselor-portal/konselings/{id}/catatan-attachment', [KonselorPortalController::class, 'deleteCatatanAttachment']);

    // Kotak Talenta Cut-off Settings
    Route::get('kotak-talenta/cutoff', [KotakTalentaCutoffController::class, 'show']);
    Route::put('kotak-talenta/cutoff', [KotakTalentaCutoffController::class, 'update']);

    // Konseling Employee & Admin Routes
    Route::get('konselings', [KonselingController::class, 'adminIndex']);
    Route::get('konselings/pegawai/{pegawai_id}/available-info', [KonselingController::class, 'availableInfo']);
    Route::get('konselings/pegawai/{pegawai_id}', [KonselingController::class, 'byPegawai']);
    Route::get('konselings/{id}/rekaman', [KonselingController::class, 'downloadRekaman']);
    Route::get('konselings/{id}/diagnosa', [KonselingController::class, 'getDiagnosa']);
    Route::get('konselings/{id}/questions/{question_id}/attachment', [KonselingController::class, 'downloadQuestionAttachment']);
    Route::get('konselings/{id}/catatan-attachment', [KonselingController::class, 'downloadCatatanAttachment']);
    Route::post('konselings', [KonselingController::class, 'store']);
    Route::post('konselings/{id}/status', [KonselingController::class, 'adminUpdateStatus']);
    Route::delete('konselings/{id}', [KonselingController::class, 'destroy']);

    // Verifikator Pengajuan & Akses Penempatan Talenta Routes
    Route::get('verifikator-pengajuans/by-nip/{nip}', [VerifikatorPengajuanController::class, 'byNip']);
    Route::get('verifikator-pengajuans/indikator-options', [VerifikatorPengajuanController::class, 'indikatorOptions']);
    Route::get('verifikator-pengajuans', [VerifikatorPengajuanController::class, 'index']);
    Route::post('verifikator-pengajuans', [VerifikatorPengajuanController::class, 'store']);
    Route::put('verifikator-pengajuans/{id}', [VerifikatorPengajuanController::class, 'update']);
    Route::delete('verifikator-pengajuans/{id}', [VerifikatorPengajuanController::class, 'destroy']);

    // Verifikator Portal Routes (strictly scoped via X-User-Nip)
    Route::get('verifikator-portal/pengajuans', [VerifikatorPengajuanController::class, 'portalPengajuans']);
    Route::post('verifikator-portal/pengajuans/{id}/approve', [VerifikatorPengajuanController::class, 'portalApprove']);
    Route::post('verifikator-portal/pengajuans/{id}/reject', [VerifikatorPengajuanController::class, 'portalReject']);
});
