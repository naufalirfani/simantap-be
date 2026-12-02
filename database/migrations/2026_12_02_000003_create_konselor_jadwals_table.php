<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('konselor_jadwals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('konselor_id');
            $table->unsignedTinyInteger('hari'); // 1 (Senin) - 7 (Minggu)
            $table->string('jam_mulai', 5); // HH:MM
            $table->string('jam_selesai', 5); // HH:MM
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('konselor_id')
                ->references('id')
                ->on('konselors')
                ->onDelete('cascade');

            $table->index(['konselor_id', 'hari']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('konselor_jadwals');
    }
};
