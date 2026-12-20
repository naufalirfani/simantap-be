<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verifikator_pengajuan_indikators', function (Blueprint $table) {
            $table->dropUnique('vp_indikator_unique');
            $table->uuid('subindikator_id')->nullable()->after('indikator_id');

            $table->foreign('subindikator_id')
                ->references('id')
                ->on('subindikators')
                ->onDelete('cascade');

            $table->unique(['verifikator_pengajuan_id', 'subindikator_id'], 'vp_subindikator_unique');
        });
    }

    public function down(): void
    {
        Schema::table('verifikator_pengajuan_indikators', function (Blueprint $table) {
            $table->dropUnique('vp_subindikator_unique');
            $table->dropForeign(['subindikator_id']);
            $table->dropColumn('subindikator_id');
            $table->unique(['verifikator_pengajuan_id', 'indikator_id'], 'vp_indikator_unique');
        });
    }
};
