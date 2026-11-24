<?php

namespace Tests\Feature\Models;

use App\Models\Pengajaran;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PengajaranTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('tm_tahun_ajaran', function (Blueprint $table) {
            $table->string('id_tahun_ajaran', 50)->primary();
            $table->string('nama', 20);
            $table->boolean('is_aktif')->default(false);
        });

        Schema::create('tm_kelas', function (Blueprint $table) {
            $table->string('id_kelas', 50)->primary();
            $table->string('id_tahun_ajaran', 50);
        });

        Schema::create('pengajaran', function (Blueprint $table) {
            $table->increments('id_pengajaran');
            $table->string('id_user', 50);
            $table->string('id_kelas', 50);
            $table->string('id_mapel', 50);
            $table->timestamp('created_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('pengajaran');
        Schema::dropIfExists('tm_kelas');
        Schema::dropIfExists('tm_tahun_ajaran');

        parent::tearDown();
    }

    public function test_teacher_subjects_use_the_prefixed_class_tables_and_active_year(): void
    {
        DB::table('tm_tahun_ajaran')->insert([
            ['id_tahun_ajaran' => 'TA001', 'nama' => '2026/2027', 'is_aktif' => true],
            ['id_tahun_ajaran' => 'TA002', 'nama' => '2025/2026', 'is_aktif' => false],
        ]);
        DB::table('tm_kelas')->insert([
            ['id_kelas' => 'KLS001', 'id_tahun_ajaran' => 'TA001'],
            ['id_kelas' => 'KLS002', 'id_tahun_ajaran' => 'TA001'],
            ['id_kelas' => 'KLS003', 'id_tahun_ajaran' => 'TA002'],
        ]);
        DB::table('pengajaran')->insert([
            ['id_user' => 'G001', 'id_kelas' => 'KLS001', 'id_mapel' => 'MP001'],
            ['id_user' => 'G001', 'id_kelas' => 'KLS002', 'id_mapel' => 'MP001'],
            ['id_user' => 'G001', 'id_kelas' => 'KLS003', 'id_mapel' => 'MP002'],
        ]);

        $subjects = Pengajaran::mapelUntukGuru(new User(['id_user' => 'G001']));

        $this->assertSame(['MP001'], $subjects->all());
    }
}
