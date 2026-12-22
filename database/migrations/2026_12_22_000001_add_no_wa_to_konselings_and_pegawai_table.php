<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('konselings', 'no_wa')) {
            Schema::table('konselings', function (Blueprint $table) {
                $table->string('no_wa', 30)->nullable()->after('unit_kerja');
            });
        }

        if (!Schema::hasColumn('pegawai', 'no_wa')) {
            Schema::table('pegawai', function (Blueprint $table) {
                $table->string('no_wa', 30)->nullable()->after('email');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('konselings', 'no_wa')) {
            Schema::table('konselings', function (Blueprint $table) {
                $table->dropColumn('no_wa');
            });
        }

        if (Schema::hasColumn('pegawai', 'no_wa')) {
            Schema::table('pegawai', function (Blueprint $table) {
                $table->dropColumn('no_wa');
            });
        }
    }
};
