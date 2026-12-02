<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('konselor_unavailable_dates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('konselor_id');
            $table->date('tanggal');
            $table->boolean('is_all_day')->default(true);
            $table->string('jam_mulai', 5)->nullable();
            $table->string('jam_selesai', 5)->nullable();
            $table->string('alasan', 255)->nullable();
            $table->timestamps();

            $table->foreign('konselor_id')
                ->references('id')
                ->on('konselors')
                ->onDelete('cascade');

            $table->index(['konselor_id', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('konselor_unavailable_dates');
    }
};
