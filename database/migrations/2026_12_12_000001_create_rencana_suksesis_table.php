<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rencana_suksesis', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('peta_jabatan_id');
            $table->jsonb('kandidat');
            $table->uuid('selected_pegawai_id')->nullable();
            $table->string('jalur_utama', 20)->default('promosi'); // promosi | mutasi
            $table->string('status', 30)->default('Diajukan'); // Diajukan, Menunggu Approval, Disetujui, Ditetapkan, Ditolak
            $table->text('catatan_pengajuan')->nullable();
            $table->text('catatan_rencana')->nullable();
            $table->date('target_pelantikan')->nullable();
            $table->text('catatan_approval')->nullable();
            $table->string('nomor_sk', 120)->nullable();
            $table->date('tanggal_sk')->nullable();
            $table->date('tmt_jabatan')->nullable();
            $table->text('catatan_penetapan')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('forwarded_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('ditetapkan_at')->nullable();
            $table->timestamps();

            $table->foreign('peta_jabatan_id')
                ->references('id')
                ->on('peta_jabatan')
                ->onDelete('cascade');

            $table->foreign('selected_pegawai_id')
                ->references('id')
                ->on('pegawai')
                ->onDelete('set null');

            $table->index(['peta_jabatan_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rencana_suksesis');
    }
};
