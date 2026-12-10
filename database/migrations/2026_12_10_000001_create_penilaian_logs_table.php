<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penilaian_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('pegawai_id');
            $table->jsonb('penilaian');
            $table->decimal('nilai_potensial', 6, 2)->default(0);
            $table->decimal('nilai_kinerja', 6, 2)->default(0);
            $table->unsignedTinyInteger('kotak_id')->nullable();
            $table->string('kotak_kategori')->nullable();
            $table->string('kotak_warna', 20)->nullable();
            $table->boolean('is_initial')->default(false);
            $table->jsonb('changed_subindikators')->nullable();
            $table->timestamps();

            $table->foreign('pegawai_id')
                ->references('id')
                ->on('pegawai')
                ->onDelete('cascade');

            $table->index(['pegawai_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penilaian_logs');
    }
};
