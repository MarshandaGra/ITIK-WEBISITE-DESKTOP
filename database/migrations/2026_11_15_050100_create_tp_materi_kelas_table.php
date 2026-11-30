<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Migrasi ini menyamakan folder migrasi dengan database yang sudah ada.
// Tabel sudah dibuat secara manual sebelumnya, sehingga migrasi ini tidak mengubah apa pun.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tp_materi_kelas')) {
            return;
        }

        Schema::create('tp_materi_kelas', function (Blueprint $table) {
            $table->string('id_materi', 50);
            $table->string('id_kelas', 50);
            $table->primary(['id_materi', 'id_kelas']);
        });
    }

    public function down(): void
    {
        // Sengaja kosong: tabel berisi data dan tidak boleh dihapus lewat rollback.
    }
};
