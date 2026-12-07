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
        if (Schema::hasTable('tr_sesi_kuis') && ! Schema::hasColumn('tr_sesi_kuis', 'jumlah_pelanggaran')) {
            Schema::table('tr_sesi_kuis', function (Blueprint $table) {
                $table->unsignedTinyInteger('jumlah_pelanggaran')->default(0)->after('waktu_selesai');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('tr_sesi_kuis') && Schema::hasColumn('tr_sesi_kuis', 'jumlah_pelanggaran')) {
            Schema::table('tr_sesi_kuis', function (Blueprint $table) {
                $table->dropColumn('jumlah_pelanggaran');
            });
        }
    }
};
