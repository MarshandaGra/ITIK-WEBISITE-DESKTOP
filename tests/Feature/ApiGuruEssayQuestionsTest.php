<?php

namespace Tests\Feature;

use App\Models\Kuis;
use App\Models\Soal;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiGuruEssayQuestionsTest extends TestCase
{
    private User $guru;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tm_user', function (Blueprint $table): void {
            $table->string('id_user', 50)->primary();
            $table->string('nama_lengkap', 100);
            $table->string('role', 20);
            $table->string('status', 20)->default('aktif');
            $table->string('password');
            $table->timestamps();
        });

        Schema::create('tm_kuis', function (Blueprint $table): void {
            $table->string('id_kuis', 50)->primary();
            $table->string('judul', 150);
            $table->string('kategori', 50);
            $table->unsignedInteger('alokasi_waktu')->nullable();
            $table->decimal('kkm', 5, 2)->nullable();
            $table->dateTime('waktu_mulai')->nullable();
            $table->dateTime('waktu_selesai')->nullable();
            $table->string('id_user', 50);
            $table->string('status_publikasi', 20)->default('draft');
            $table->string('id_publisher', 50)->nullable();
            $table->boolean('is_aktif')->default(true);
        });

        Schema::create('tm_soal', function (Blueprint $table): void {
            $table->string('id_soal', 50)->primary();
            $table->string('id_kuis', 50);
            $table->string('tipe', 20)->default('pilihan_ganda');
            $table->text('pertanyaan');
            foreach (['a', 'b', 'c', 'd', 'e'] as $option) {
                $table->string('opsi_'.$option, 255)->nullable();
            }
            $table->string('jawaban', 10)->nullable();
            $table->decimal('bobot', 5, 2);
            $table->string('tingkat_kesulitan', 20)->nullable();
        });

        $this->guru = User::create([
            'id_user' => 'G001',
            'nama_lengkap' => 'Guru',
            'role' => 'guru',
            'status' => 'aktif',
            'password' => 'password',
        ]);
    }

    public function test_teacher_can_create_update_and_publish_essay_question_via_api(): void
    {
        $kuis = $this->createQuiz();
        $this->actingAs($this->guru, 'sanctum');

        $this->postJson("/api/guru/kuis/{$kuis->id_kuis}/soal", [
            'tipe' => 'essay',
            'pertanyaan' => 'Jelaskan konsepnya.',
            'opsi_a' => null,
            'opsi_b' => null,
            'opsi_c' => null,
            'opsi_d' => null,
            'opsi_e' => null,
            'jawaban' => null,
        ])
            ->assertCreated()
            ->assertJsonPath('data.tipe', 'essay')
            ->assertJsonPath('data.jawaban', null)
            ->assertJsonPath('data.bobot', '100.00');

        $this->putJson("/api/guru/kuis/{$kuis->id_kuis}/soal/S001", [
            'pertanyaan' => 'Jelaskan kembali konsepnya.',
        ])
            ->assertOk()
            ->assertJsonPath('data.tipe', 'essay')
            ->assertJsonPath('data.pertanyaan', 'Jelaskan kembali konsepnya.');

        $this->postJson("/api/guru/kuis/{$kuis->id_kuis}/publish")
            ->assertOk()
            ->assertJsonPath('data.status_publikasi', 'terbit');

        $this->assertDatabaseHas('tm_soal', [
            'id_soal' => 'S001',
            'tipe' => 'essay',
            'opsi_a' => null,
            'jawaban' => null,
            'bobot' => '100.00',
        ]);
    }

    public function test_teacher_cannot_add_essay_to_pretest_or_posttest(): void
    {
        $this->actingAs($this->guru, 'sanctum');

        foreach (['pre-test', 'post-test'] as $kategori) {
            $kuis = $this->createQuiz($kategori);

            $this->postJson("/api/guru/kuis/{$kuis->id_kuis}/soal", [
                'tipe' => 'essay',
                'pertanyaan' => 'Jelaskan konsepnya.',
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('tipe');
        }
    }

    private function createQuiz(string $kategori = 'kuis harian'): Kuis
    {
        static $number = 0;
        $number++;

        return Kuis::create([
            'id_kuis' => 'K'.str_pad((string) $number, 3, '0', STR_PAD_LEFT),
            'judul' => 'Kuis Essay',
            'kategori' => $kategori,
            'alokasi_waktu' => 30,
            'kkm' => 75,
            'id_user' => $this->guru->id_user,
            'status_publikasi' => 'draft',
            'is_aktif' => true,
        ]);
    }
}
