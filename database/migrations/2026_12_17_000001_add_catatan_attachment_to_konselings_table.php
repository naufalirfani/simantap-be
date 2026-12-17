<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->string('catatan_attachment_path')->nullable()->after('catatan_konselor');
            $table->string('catatan_attachment_filename')->nullable()->after('catatan_attachment_path');
            $table->unsignedBigInteger('catatan_attachment_size')->nullable()->after('catatan_attachment_filename');
            $table->string('catatan_attachment_type')->nullable()->after('catatan_attachment_size');
        });
    }

    public function down(): void
    {
        Schema::table('konselings', function (Blueprint $table) {
            $table->dropColumn([
                'catatan_attachment_path',
                'catatan_attachment_filename',
                'catatan_attachment_size',
                'catatan_attachment_type',
            ]);
        });
    }
};
