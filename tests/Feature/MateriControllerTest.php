<?php

namespace Tests\Feature;

use App\Models\Mapel;
use App\Models\Materi;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MateriControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Schema::create('tm_user', function (Blueprint $table): void {
            $table->string('id_user', 50)->primary();
            $table->string('nomor_induk', 50)->nullable();
            $table->string('nama_lengkap', 100);
            $table->string('role', 20);
            $table->string('status', 20)->default('aktif');
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('tm_mapel', function (Blueprint $table): void {
            $table->string('id_mapel', 50)->primary();
            $table->string('kode_mapel', 20);
            $table->string('nama_mapel', 100);
            $table->boolean('is_aktif')->default(true);
            $table->timestamps();
        });

        Schema::create('tm_materi', function (Blueprint $table): void {
            $table->string('id_materi', 50)->primary();
            $table->string('judul', 150);
            $table->string('bab', 50)->nullable();
            $table->string('kelas', 50)->nullable();
            $table->string('id_mapel', 50);
            $table->text('deskripsi')->nullable();
            $table->string('isi_materi', 255)->nullable();
            $table->string('link_youtube', 255)->nullable();
            $table->string('id_user', 50);
            $table->timestamps();
        });
    }

    public function test_create_form_shows_active_subjects_as_a_dropdown(): void
    {
        $guru = $this->createGuru();
        $this->createMapel('MP001', 'TIK', 'Teknologi Informasi');
        $this->createMapel('MP002', 'IPA', 'Ilmu Pengetahuan Alam', false);

        $this->actingAs($guru)
            ->get(route('materi.create'))
            ->assertOk()
            ->assertSee('<select id="id_mapel" name="id_mapel" required>', false)
            ->assertSee('TIK - Teknologi Informasi')
            ->assertDontSee('IPA - Ilmu Pengetahuan Alam');
    }

    public function test_teacher_can_store_materi_with_a_selected_subject(): void
    {
        $guru = $this->createGuru();
        $this->createMapel('MP001', 'TIK', 'Teknologi Informasi');

        $this->actingAs($guru)
            ->post(route('materi.store'), [
                'id_mapel' => 'MP001',
                'judul' => 'Materi Jaringan',
            ])
            ->assertRedirect(route('materi.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas((new Materi)->getTable(), [
            'id_materi' => 'M001',
            'id_mapel' => 'MP001',
            'judul' => 'Materi Jaringan',
        ]);
    }

    public function test_teacher_cannot_store_materi_with_an_inactive_subject(): void
    {
        $guru = $this->createGuru();
        $this->createMapel('MP002', 'IPA', 'Ilmu Pengetahuan Alam', false);

        $this->actingAs($guru)
            ->from(route('materi.create'))
            ->post(route('materi.store'), [
                'id_mapel' => 'MP002',
                'judul' => 'Materi tidak aktif',
            ])
            ->assertRedirect(route('materi.create'))
            ->assertSessionHasErrors('id_mapel');

        $this->assertDatabaseMissing((new Materi)->getTable(), [
            'judul' => 'Materi tidak aktif',
        ]);
    }

    public function test_teacher_can_keep_the_current_inactive_subject_when_updating_materi(): void
    {
        $guru = $this->createGuru();
        $mapel = $this->createMapel('MP002', 'IPA', 'Ilmu Pengetahuan Alam', false);
        $materi = Materi::create([
            'id_materi' => 'M001',
            'id_mapel' => $mapel->id_mapel,
            'judul' => 'Materi lama',
            'id_user' => $guru->id_user,
        ]);

        $this->actingAs($guru)
            ->put(route('materi.update', $materi->id_materi), [
                'id_mapel' => 'MP002',
                'judul' => 'Materi diperbarui',
            ])
            ->assertRedirect(route('materi.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas((new Materi)->getTable(), [
            'id_materi' => 'M001',
            'id_mapel' => 'MP002',
            'judul' => 'Materi diperbarui',
        ]);
    }

    private function createGuru(): User
    {
        return User::create([
            'id_user' => 'G001',
            'nama_lengkap' => 'Guru',
            'role' => 'guru',
            'status' => 'aktif',
            'password' => 'password',
        ]);
    }

    private function createMapel(string $id, string $kode, string $nama, bool $isAktif = true): Mapel
    {
        return Mapel::create([
            'id_mapel' => $id,
            'kode_mapel' => $kode,
            'nama_mapel' => $nama,
            'is_aktif' => $isAktif,
        ]);
    }
}
