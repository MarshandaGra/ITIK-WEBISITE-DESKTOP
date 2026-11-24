<?php

namespace Tests\Feature;

use App\Models\DraftJawaban;
use App\Models\JawabanSiswa;
use App\Models\Kuis;
use App\Models\Mapel;
use App\Models\Mengerjakan;
use App\Models\NilaiEssay;
use App\Models\SesiKuis;
use App\Models\Soal;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\KuisSubmissionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ApiEssayDanGambarSoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_can_upload_one_image_with_a_multiple_choice_question(): void
    {
        Storage::fake('public');
        $teacher = $this->createUser('G001', 'guru');
        $student = $this->createUser('U001', 'siswa');
        $quiz = $this->createQuiz($teacher);
        $image = UploadedFile::fake()->createWithContent(
            'diagram.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );

        $response = $this->actingAs($teacher, 'sanctum')
            ->post('http://10.0.2.2:8000/api/guru/kuis/'.$quiz->id_kuis.'/soal', [
                'pertanyaan' => 'Apa yang ditunjukkan gambar?',
                'opsi_a' => 'Pilihan A',
                'opsi_b' => 'Pilihan B',
                'opsi_c' => 'Pilihan C',
                'opsi_d' => 'Pilihan D',
                'jawaban' => 'A',
                'bobot' => 100,
                'gambar' => $image,
            ], ['Accept' => 'application/json']);

        $response
            ->assertCreated()
            ->assertJsonPath('data.tipe_soal', 'pilihan_ganda');

        $this->assertStringContainsString('/storage/soal/', $response->json('data.gambar_url'));
        $this->assertStringStartsWith(
            'http://10.0.2.2:8000/api/storage/soal/',
            $response->json('data.gambar_url')
        );

        $question = Soal::query()->where('id_kuis', $quiz->id_kuis)->firstOrFail();
        Storage::disk('public')->assertExists($question->gambar_path);

        $this->get($response->json('data.gambar_url'), [
            'Origin' => 'http://localhost:50000',
        ])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Content-Type', 'image/png')
            ->assertStreamedContent($image->getContent());

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/guru/kuis/'.$quiz->id_kuis.'/publish')
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/siswa/kuis/'.$quiz->id_kuis.'/mulai')
            ->assertOk();

        $studentQuiz = $this->actingAs($student, 'sanctum')
            ->getJson('/api/siswa/kuis/'.$quiz->id_kuis)
            ->assertOk();

        $studentQuiz
            ->assertJsonPath('data.soal.0.tipe_soal', 'pilihan_ganda')
            ->assertJsonPath('data.soal.0.gambar_path', $question->gambar_path);
        $this->assertStringContainsString('/storage/soal/', $studentQuiz->json('data.soal.0.gambar_url'));
    }

    public function test_teacher_can_replace_a_question_image_without_leaving_the_old_file(): void
    {
        Storage::fake('public');
        $teacher = $this->createUser('G001', 'guru');
        $quiz = $this->createQuiz($teacher);
        $questionPayload = [
            'pertanyaan' => 'Apa yang ditunjukkan gambar?',
            'opsi_a' => 'Pilihan A',
            'opsi_b' => 'Pilihan B',
            'opsi_c' => 'Pilihan C',
            'opsi_d' => 'Pilihan D',
            'jawaban' => 'A',
            'bobot' => 100,
        ];

        $this->actingAs($teacher, 'sanctum')
            ->post('/api/guru/kuis/'.$quiz->id_kuis.'/soal', [
                ...$questionPayload,
                'gambar' => $this->fakeImage('lama.png'),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $oldPath = Soal::findOrFail('S001')->gambar_path;

        $this->actingAs($teacher, 'sanctum')
            ->put('/api/guru/kuis/'.$quiz->id_kuis.'/soal/S001', [
                ...$questionPayload,
                'gambar' => $this->fakeImage('baru.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $newPath = Soal::findOrFail('S001')->gambar_path;
        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
    }

    public function test_teacher_cannot_upload_a_non_image_file_as_a_question_image(): void
    {
        Storage::fake('public');
        $teacher = $this->createUser('G001', 'guru');
        $quiz = $this->createQuiz($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->post('/api/guru/kuis/'.$quiz->id_kuis.'/soal', [
                'pertanyaan' => 'Apa yang ditunjukkan gambar?',
                'opsi_a' => 'Pilihan A',
                'opsi_b' => 'Pilihan B',
                'opsi_c' => 'Pilihan C',
                'opsi_d' => 'Pilihan D',
                'jawaban' => 'A',
                'bobot' => 100,
                'gambar' => UploadedFile::fake()->createWithContent('not-image.txt', 'plain text'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('gambar');

        $this->assertDatabaseCount('tm_soal', 0);
        Storage::disk('public')->assertEmpty();
    }

    public function test_teacher_can_create_an_essay_when_mobile_sends_null_choice_fields(): void
    {
        $teacher = $this->createUser('G001', 'guru');
        $quiz = $this->createQuiz($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/guru/kuis/'.$quiz->id_kuis.'/soal', [
                'pertanyaan' => 'Jelaskan jawaban Anda.',
                'opsi_a' => null,
                'opsi_b' => null,
                'opsi_c' => null,
                'opsi_d' => null,
                'opsi_e' => null,
                'jawaban' => null,
                'bobot' => 100,
            ])
            ->assertCreated()
            ->assertJsonPath('data.tipe_soal', 'esai')
            ->assertJsonPath('data.opsi_a', null)
            ->assertJsonPath('data.jawaban', null);
    }

    public function test_teacher_can_create_remedial_quiz_using_the_original_quiz_subject_and_year(): void
    {
        $teacher = $this->createUser('G001', 'guru');
        $origin = $this->createQuiz($teacher);
        $origin->update(['status_publikasi' => 'terbit']);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/guru/remedial', [
                'judul' => 'Remedial Kuis API',
                'id_kuis_asal' => $origin->id_kuis,
                'alokasi_waktu' => 10,
                'kkm' => 70,
            ])
            ->assertCreated()
            ->assertJsonPath('data.kuis_remedial.id_kuis', 'K002')
            ->assertJsonPath('data.kuis_remedial.id_mapel', 'MP001')
            ->assertJsonPath('data.kuis_remedial.id_tahun_ajaran', 'TA001');

        $this->assertDatabaseHas('tm_kuis', [
            'id_kuis' => 'K002',
            'kategori' => 'remedial',
            'id_mapel' => 'MP001',
            'id_tahun_ajaran' => 'TA001',
        ]);
    }

    public function test_student_can_view_all_question_answers_for_their_quiz_attempt(): void
    {
        $teacher = $this->createUser('G001', 'guru');
        $student = $this->createUser('U001', 'siswa');
        $quiz = $this->createQuiz($teacher);
        $question = Soal::create([
            'id_soal' => 'S001',
            'id_kuis' => $quiz->id_kuis,
            'pertanyaan' => 'Perangkat keras yang berfungsi sebagai otak komputer?',
            'opsi_a' => 'RAM',
            'opsi_b' => 'CPU',
            'opsi_c' => 'Monitor',
            'opsi_d' => 'Keyboard',
            'jawaban' => 'B',
            'bobot' => 100,
        ]);
        $attempt = Mengerjakan::create([
            'id_kuis' => $quiz->id_kuis,
            'id_user' => $student->id_user,
            'nilai' => 0,
            'tanggal' => now()->toDateString(),
            'status_pengerjaan' => 'final',
        ]);
        JawabanSiswa::create([
            'id_mengerjakan' => $attempt->id_mengerjakan,
            'id_soal' => $question->id_soal,
            'jawaban_dipilih' => 'C',
        ]);
        Soal::create([
            'id_soal' => 'S002',
            'id_kuis' => $quiz->id_kuis,
            'pertanyaan' => 'Jelaskan prosesnya.',
            'bobot' => 0,
        ]);
        NilaiEssay::create([
            'id_mengerjakan' => $attempt->id_mengerjakan,
            'id_soal' => 'S002',
            'jawaban_teks' => 'Jawaban yang dikirim siswa.',
        ]);

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/siswa/nilai/'.$attempt->id_mengerjakan.'/evaluasi')
            ->assertOk()
            ->assertJsonPath('data.tampil_evaluasi', true)
            ->assertJsonPath('data.soal.0.pertanyaan', $question->pertanyaan)
            ->assertJsonPath('data.soal.0.jawaban_benar', 'B')
            ->assertJsonPath('data.soal.0.jawaban_dipilih', 'C')
            ->assertJsonPath('data.soal.0.opsi_b', 'CPU')
            ->assertJsonPath('data.soal.1.tipe_soal', 'esai')
            ->assertJsonPath('data.soal.1.jawaban_teks', 'Jawaban yang dikirim siswa.');
    }

    public function test_student_cannot_view_another_students_quiz_evaluation(): void
    {
        $teacher = $this->createUser('G001', 'guru');
        $owner = $this->createUser('U001', 'siswa');
        $otherStudent = $this->createUser('U002', 'siswa');
        $quiz = $this->createQuiz($teacher);
        $attempt = Mengerjakan::create([
            'id_kuis' => $quiz->id_kuis,
            'id_user' => $owner->id_user,
            'nilai' => 75,
            'tanggal' => now()->toDateString(),
            'status_pengerjaan' => 'final',
        ]);

        $this->actingAs($otherStudent, 'sanctum')
            ->getJson('/api/siswa/nilai/'.$attempt->id_mengerjakan.'/evaluasi')
            ->assertNotFound();
    }

    public function test_student_evaluation_respects_the_quiz_answer_visibility_setting(): void
    {
        Schema::table('tm_kuis', function (Blueprint $table): void {
            $table->string('tampil_jawaban')->default('setelah_submit');
        });
        $teacher = $this->createUser('G001', 'guru');
        $student = $this->createUser('U001', 'siswa');
        $quiz = $this->createQuiz($teacher);
        $quiz->update(['tampil_jawaban' => 'tidak']);
        $attempt = Mengerjakan::create([
            'id_kuis' => $quiz->id_kuis,
            'id_user' => $student->id_user,
            'nilai' => 80,
            'tanggal' => now()->toDateString(),
            'status_pengerjaan' => 'final',
        ]);

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/siswa/nilai/'.$attempt->id_mengerjakan.'/evaluasi')
            ->assertOk()
            ->assertJsonPath('data.tampil_evaluasi', false)
            ->assertJsonPath('data.soal', []);
    }

    public function test_student_essay_answer_is_kept_for_teacher_scoring_after_submission(): void
    {
        [$teacher, $student, $quiz, $question] = $this->createSubmittedEssayAttempt();

        $response = $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/guru/nilai/1');

        $response
            ->assertOk()
            ->assertJsonPath('data.nilai_essay.0.id_soal', $question->id_soal)
            ->assertJsonPath('data.nilai_essay.0.jawaban_teks', 'Jawaban siswa untuk soal esai.');

        $this->assertDatabaseHas('tr_nilai_essay', [
            'id_mengerjakan' => 1,
            'id_soal' => $question->id_soal,
            'jawaban_teks' => 'Jawaban siswa untuk soal esai.',
            'nilai' => null,
        ]);
        $this->assertDatabaseMissing('tr_draft_jawaban', [
            'id_kuis' => $quiz->id_kuis,
            'id_user' => $student->id_user,
        ]);
    }

    public function test_teacher_can_manually_grade_essay_and_calculate_the_quiz_score(): void
    {
        [$teacher, , , $question] = $this->createSubmittedEssayAttempt();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/guru/nilai/1/jawaban-esai', [
                'jawaban_esai' => [
                    [
                        'id_soal' => $question->id_soal,
                        'nilai' => 80,
                        'catatan_guru' => 'Jawaban sudah tepat.',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.nilai', '80.00')
            ->assertJsonPath('data.status_validasi', 'sudah divalidasi')
            ->assertJsonPath('data.nilai_essay.0.nilai', '80.00')
            ->assertJsonPath('data.nilai_essay.0.catatan_guru', 'Jawaban sudah tepat.')
            ->assertJsonPath('data.nilai_essay.0.id_penilai', $teacher->id_user);

        $this->assertDatabaseHas('tr_mengerjakan', [
            'id_mengerjakan' => 1,
            'nilai' => 80,
            'status_validasi' => 'sudah divalidasi',
        ]);
        $this->assertDatabaseHas('tr_nilai_essay', [
            'id_mengerjakan' => 1,
            'id_soal' => $question->id_soal,
            'nilai' => 80,
            'catatan_guru' => 'Jawaban sudah tepat.',
            'id_penilai' => $teacher->id_user,
        ]);
    }

    public function test_teacher_score_list_includes_the_matching_attempt_duration(): void
    {
        [$teacher, $student, $quiz] = $this->createSubmittedEssayAttempt();
        SesiKuis::query()
            ->where('id_kuis', $quiz->id_kuis)
            ->where('id_user', $student->id_user)
            ->firstOrFail()
            ->update([
                'waktu_mulai' => now()->subMinutes(5),
                'waktu_selesai' => now(),
            ]);

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/guru/nilai')
            ->assertOk()
            ->assertJsonPath('data.0.id_mengerjakan', 1)
            ->assertJsonPath('data.0.durasi_detik', 300);
    }

    public function test_teacher_cannot_validate_an_attempt_while_essay_is_ungraded(): void
    {
        [$teacher] = $this->createSubmittedEssayAttempt();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/guru/nilai/1/validasi')
            ->assertConflict()
            ->assertJsonPath('message', 'Nilai seluruh soal esai harus diisi sebelum validasi.');

        $this->assertDatabaseHas('tr_mengerjakan', [
            'id_mengerjakan' => 1,
            'status_validasi' => 'menunggu penilaian',
        ]);
    }

    public function test_expired_essay_attempt_keeps_student_answer_and_waits_for_manual_grading(): void
    {
        [$teacher, $student, $quiz, $question] = $this->createSubmittedEssayAttempt();

        $attempt = Mengerjakan::findOrFail(1);
        $attempt->delete();

        $session = SesiKuis::query()
            ->where('id_kuis', $quiz->id_kuis)
            ->where('id_user', $student->id_user)
            ->firstOrFail();
        $session->update([
            'waktu_mulai' => now()->subMinutes(31),
            'waktu_selesai' => null,
        ]);
        DraftJawaban::updateOrCreate(
            [
                'id_kuis' => $quiz->id_kuis,
                'id_user' => $student->id_user,
                'id_soal' => $question->id_soal,
            ],
            [
                'jawaban_teks' => 'Jawaban auto-submit.',
                'updated_at' => now(),
            ]
        );

        $attempt = app(KuisSubmissionService::class)->submit($session, true);

        $this->assertNull($attempt?->nilai);
        $this->assertSame('menunggu penilaian', $attempt?->status_validasi);
        $this->assertDatabaseHas('tr_nilai_essay', [
            'id_mengerjakan' => $attempt?->id_mengerjakan,
            'id_soal' => $question->id_soal,
            'jawaban_teks' => 'Jawaban auto-submit.',
        ]);

        $this->actingAs($teacher, 'sanctum')
            ->getJson('/api/guru/nilai/'.$attempt?->id_mengerjakan)
            ->assertOk()
            ->assertJsonPath('data.nilai_essay.0.jawaban_teks', 'Jawaban auto-submit.');
    }

    public function test_teacher_cannot_grade_essay_above_its_question_weight(): void
    {
        [$teacher, , , $question] = $this->createSubmittedEssayAttempt();

        $this->actingAs($teacher, 'sanctum')
            ->patchJson('/api/guru/nilai/1/jawaban-esai', [
                'jawaban_esai' => [
                    ['id_soal' => $question->id_soal, 'nilai' => 101],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('jawaban_esai');

        $this->assertDatabaseHas('tr_mengerjakan', [
            'id_mengerjakan' => 1,
            'nilai' => null,
            'status_validasi' => 'menunggu penilaian',
        ]);
        $this->assertDatabaseHas('tr_nilai_essay', [
            'id_mengerjakan' => 1,
            'id_soal' => $question->id_soal,
            'nilai' => null,
        ]);
    }

    /**
     * @return array{User, User, Kuis, Soal}
     */
    private function createSubmittedEssayAttempt(): array
    {
        $teacher = $this->createUser('G001', 'guru');
        $student = $this->createUser('U001', 'siswa');
        $quiz = $this->createQuiz($teacher);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/guru/kuis/'.$quiz->id_kuis.'/soal', [
                'pertanyaan' => 'Jelaskan jawaban Anda.',
                'bobot' => 100,
            ])
            ->assertCreated()
            ->assertJsonPath('data.tipe_soal', 'esai')
            ->assertJsonPath('data.opsi_a', null)
            ->assertJsonPath('data.jawaban', null);

        $this->actingAs($teacher, 'sanctum')
            ->postJson('/api/guru/kuis/'.$quiz->id_kuis.'/publish')
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/siswa/kuis/'.$quiz->id_kuis.'/mulai')
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->putJson('/api/siswa/kuis/'.$quiz->id_kuis.'/jawaban', [
                'id_soal' => 'S001',
                'jawaban_teks' => 'Jawaban siswa untuk soal esai.',
            ])
            ->assertOk()
            ->assertJsonPath('data.jawaban_teks', 'Jawaban siswa untuk soal esai.');

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/siswa/kuis/'.$quiz->id_kuis.'/submit')
            ->assertCreated()
            ->assertJsonPath('data.nilai', null)
            ->assertJsonPath('data.status_validasi', 'menunggu penilaian');

        return [
            $teacher,
            $student,
            $quiz,
            Soal::query()->where('id_kuis', $quiz->id_kuis)->firstOrFail(),
        ];
    }

    private function createQuiz(User $teacher): Kuis
    {
        TahunAjaran::create([
            'id_tahun_ajaran' => 'TA001',
            'nama' => '2026/2027',
            'is_aktif' => true,
        ]);
        Mapel::create([
            'id_mapel' => 'MP001',
            'kode_mapel' => 'TIK',
            'nama_mapel' => 'Teknologi Informasi',
            'is_aktif' => true,
        ]);

        return Kuis::create([
            'id_kuis' => 'K001',
            'judul' => 'Kuis API',
            'kategori' => 'kuis harian',
            'id_mapel' => 'MP001',
            'id_tahun_ajaran' => 'TA001',
            'alokasi_waktu' => 30,
            'kkm' => 70,
            'id_user' => $teacher->id_user,
            'status_publikasi' => 'draft',
            'is_aktif' => true,
        ]);
    }

    private function createUser(string $id, string $role): User
    {
        return User::create([
            'id_user' => $id,
            'nomor_induk' => $id,
            'nama_lengkap' => $role === 'guru' ? 'Guru' : 'Siswa',
            'role' => $role,
            'status' => 'aktif',
            'password' => 'password',
        ]);
    }

    private function fakeImage(string $filename): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $filename,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );
    }
}
