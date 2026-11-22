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
        Schema::table('tm_soal', function (Blueprint $table) {
            $table->string('tingkat_kesulitan', 20)->default('mudah');
            $table->string('gambar_path')->nullable();
        });

        Schema::table('tr_draft_jawaban', function (Blueprint $table) {
            $table->text('jawaban_teks')->nullable();
        });

        Schema::create('tr_jawaban_siswa', function (Blueprint $table) {
            $table->increments('id_jawaban_siswa');
            $table->unsignedInteger('id_mengerjakan');
            $table->string('id_soal', 50);
            $table->string('jawaban_dipilih', 5)->nullable();
            $table->unique(['id_mengerjakan', 'id_soal'], 'uq_jawaban_siswa_soal');

            $table->foreign('id_mengerjakan', 'fk_jawaban_siswa_mengerjakan')
                ->references('id_mengerjakan')
                ->on('tr_mengerjakan')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreign('id_soal', 'fk_jawaban_siswa_soal')
                ->references('id_soal')
                ->on('tm_soal')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tr_jawaban_siswa');

        Schema::table('tr_draft_jawaban', function (Blueprint $table) {
            $table->dropColumn('jawaban_teks');
        });

        Schema::table('tm_soal', function (Blueprint $table) {
            $table->dropColumn(['tingkat_kesulitan', 'gambar_path']);
        });
    }
};
