<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verifikator_pengajuans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('pegawai_id')->unique();
            $table->string('status', 20)->default('aktif'); // aktif, nonaktif
            $table->jsonb('penempatan_menus')->nullable(); // ['rencana_suksesi', 'approval_suksesor', 'penetapan_talenta']
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->foreign('pegawai_id')
                ->references('id')
                ->on('pegawai')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verifikator_pengajuans');
    }
};
