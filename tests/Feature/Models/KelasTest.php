<?php

namespace Tests\Feature;

use App\Models\Kelas;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class KelasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('tm_kelas', function (Blueprint $table) {
            $table->string('id_kelas', 50)->primary();
            $table->string('nama_kelas', 50);
            $table->string('id_tahun_ajaran', 50);
            $table->boolean('is_aktif')->default(true);
        });

        Schema::create('tp_anggota_kelas', function (Blueprint $table) {
            $table->increments('id_anggota_kelas');
            $table->string('id_kelas', 50);
            $table->string('id_user', 50);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('tp_anggota_kelas');
        Schema::dropIfExists('tm_kelas');

        parent::tearDown();
    }

    public function test_class_member_count_uses_the_prefixed_membership_table(): void
    {
        DB::table('tm_kelas')->insert([
            ['id_kelas' => 'KLS001', 'nama_kelas' => 'X RPL 1', 'id_tahun_ajaran' => 'TA001', 'is_aktif' => true],
            ['id_kelas' => 'KLS002', 'nama_kelas' => 'X RPL 2', 'id_tahun_ajaran' => 'TA001', 'is_aktif' => true],
        ]);
        DB::table('tp_anggota_kelas')->insert([
            ['id_kelas' => 'KLS001', 'id_user' => 'S001'],
            ['id_kelas' => 'KLS001', 'id_user' => 'S002'],
        ]);

        $classes = Kelas::withCount('anggota')->orderBy('id_kelas')->get();

        $this->assertSame(2, $classes[0]->anggota_count);
        $this->assertSame(0, $classes[1]->anggota_count);
    }
}
