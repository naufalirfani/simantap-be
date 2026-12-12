<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('pengajuan_penilaian', function (Blueprint $table) {
            $table->uuid('instrumen_id')->nullable()->change();
            $table->string('bukti_dukung')->nullable()->change();
            $table->string('sertifikasi_id')->nullable()->after('instrumen_id')->index();
            $table->json('sertifikasi_data')->nullable()->after('sertifikasi_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pengajuan_penilaian', function (Blueprint $table) {
            $table->dropColumn(['sertifikasi_id', 'sertifikasi_data']);
            $table->uuid('instrumen_id')->nullable(false)->change();
            $table->string('bukti_dukung')->nullable(false)->change();
        });
    }
};
