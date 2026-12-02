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
        Schema::create('konselor_unit_kerja', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('konselor_id');
            $table->uuid('peta_jabatan_id');
            $table->string('unit_kerja');
            $table->string('kategori', 30); // 'eselon_2' | 'kantor_daerah'
            $table->timestamps();

            $table->foreign('konselor_id')
                ->references('id')
                ->on('konselors')
                ->onDelete('cascade');

            $table->foreign('peta_jabatan_id')
                ->references('id')
                ->on('peta_jabatan')
                ->onDelete('cascade');

            $table->unique(['konselor_id', 'peta_jabatan_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('konselor_unit_kerja');
    }
};
