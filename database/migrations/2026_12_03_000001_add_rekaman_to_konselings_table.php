<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->string('rekaman_type', 20)->nullable()->after('catatan_konselor'); // 'link' | 'file'
            $table->text('rekaman_url')->nullable()->after('rekaman_type');
            $table->string('rekaman_path')->nullable()->after('rekaman_url');
            $table->string('rekaman_filename')->nullable()->after('rekaman_path');
        });
    }

    public function down(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->dropColumn(['rekaman_type', 'rekaman_url', 'rekaman_path', 'rekaman_filename']);
        });
    }
};
