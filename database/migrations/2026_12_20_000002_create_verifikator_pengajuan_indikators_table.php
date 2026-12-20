<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verifikator_pengajuan_indikators', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('verifikator_pengajuan_id');
            $table->uuid('indikator_id');
            $table->timestamps();

            $table->foreign('verifikator_pengajuan_id')
                ->references('id')
                ->on('verifikator_pengajuans')
                ->onDelete('cascade');

            $table->foreign('indikator_id')
                ->references('id')
                ->on('indikators')
                ->onDelete('cascade');

            $table->unique(['verifikator_pengajuan_id', 'indikator_id'], 'vp_indikator_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verifikator_pengajuan_indikators');
    }
};
