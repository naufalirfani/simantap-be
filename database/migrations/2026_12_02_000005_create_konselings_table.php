<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('konselings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('pegawai_id');
            $table->uuid('konselor_id');
            $table->string('unit_kerja')->nullable();
            $table->date('tanggal');
            $table->string('jam_mulai', 5);
            $table->string('jam_selesai', 5);
            $table->text('keperluan');
            $table->jsonb('pertanyaan')->nullable(); // [{id, pertanyaan, jawaban, answered_at}]
            $table->string('status', 20)->default('Diajukan'); // Diajukan, Diterima, Ditolak, Dibatalkan, Selesai
            $table->text('catatan_konselor')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->foreign('pegawai_id')
                ->references('id')
                ->on('pegawai')
                ->onDelete('cascade');

            $table->foreign('konselor_id')
                ->references('id')
                ->on('konselors')
                ->onDelete('cascade');

            $table->index(['pegawai_id', 'status']);
            $table->index(['konselor_id', 'status', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('konselings');
    }
};
