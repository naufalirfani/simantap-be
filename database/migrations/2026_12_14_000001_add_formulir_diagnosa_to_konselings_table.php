<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->jsonb('formulir_diagnosa')->nullable()->after('rekaman_filename');
            $table->string('ttd_konselor_path')->nullable()->after('formulir_diagnosa');
            $table->timestamp('formulir_diagnosa_updated_at')->nullable()->after('ttd_konselor_path');
        });
    }

    public function down(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->dropColumn([
                'formulir_diagnosa',
                'ttd_konselor_path',
                'formulir_diagnosa_updated_at',
            ]);
        });
    }
};
