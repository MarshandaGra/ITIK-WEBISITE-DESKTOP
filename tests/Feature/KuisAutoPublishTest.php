<?php

namespace Tests\Feature;

use App\Models\Kuis;
use App\Models\Mapel;
use App\Models\Soal;
use App\Models\TahunAjaran;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KuisAutoPublishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::create([
            'id_user' => 'U001',
            'nomor_induk' => '198001',
            'nama_lengkap' => 'Guru Penguji',
            'email' => 'guru@sekolah.sch.id',
            'password' => bcrypt('password123'),
            'role' => 'guru',
            'status' => 'aktif',
            'wajib_ganti_password' => false,
        ]);

        TahunAjaran::create([
            'id_tahun_ajaran' => 'TA01',
            'nama' => '2026/2027 Ganjil',
            'is_aktif' => true,
        ]);

        Mapel::create([
            'id_mapel' => 'MP01',
            'kode_mapel' => 'TIK',
            'nama_mapel' => 'Dasar TIK',
            'is_aktif' => true,
        ]);
    }

    public function test_kuis_otomatis_terbit_saat_waktu_mulai_tiba(): void
    {
        $kuis = Kuis::create([
            'id_kuis' => 'KTEST1',
            'judul' => 'Ulangan Auto Terbit',
            'kategori' => 'ulangan',
            'tingkat_kesulitan' => 'sedang',
            'id_mapel' => 'MP01',
            'id_tahun_ajaran' => 'TA01',
            'id_user' => 'U001',
            'alokasi_waktu' => 60,
            'kkm' => 75,
            'waktu_mulai' => Carbon::now()->subMinutes(5),
            'waktu_selesai' => Carbon::now()->addHour(),
            'status_publikasi' => 'draft',
            'is_aktif' => true,
        ]);

        $this->assertSame('draft', $kuis->status_publikasi);

        $this->artisan('kuis:auto-publish')
            ->assertSuccessful();

        $kuis->refresh();
        $this->assertSame('terbit', $kuis->status_publikasi);
    }

    public function test_kuis_otomatis_kembali_draft_saat_waktu_selesai_lewat(): void
    {
        $kuis = Kuis::create([
            'id_kuis' => 'KTEST2',
            'judul' => 'Ulangan Auto Selesai',
            'kategori' => 'ulangan',
            'tingkat_kesulitan' => 'sedang',
            'id_mapel' => 'MP01',
            'id_tahun_ajaran' => 'TA01',
            'id_user' => 'U001',
            'alokasi_waktu' => 60,
            'kkm' => 75,
            'waktu_mulai' => Carbon::now()->subHours(2),
            'waktu_selesai' => Carbon::now()->subMinutes(10),
            'status_publikasi' => 'terbit',
            'is_aktif' => true,
        ]);

        $this->assertSame('terbit', $kuis->status_publikasi);

        $this->artisan('kuis:auto-publish')
            ->assertSuccessful();

        $kuis->refresh();
        $this->assertSame('draft', $kuis->status_publikasi);
    }

    public function test_kuis_yang_sudah_terbit_tidak_dapat_dipublikasikan_ulang(): void
    {
        $kuis = $this->createKuis('KTEST3', 'terbit', 'U001');

        $this->actingAs(User::findOrFail('U001'))
            ->patch(route('kuis.publish', $kuis))
            ->assertRedirect()
            ->assertSessionHasErrors('kuis');

        $this->assertDatabaseHas('tm_kuis', [
            'id_kuis' => 'KTEST3',
            'status_publikasi' => 'terbit',
            'id_publisher' => 'U001',
        ]);
    }

    public function test_kuis_draft_tidak_dapat_ditarik_dari_publikasi(): void
    {
        $kuis = $this->createKuis('KTEST4');

        $this->actingAs(User::findOrFail('U001'))
            ->patch(route('kuis.unpublish', $kuis))
            ->assertRedirect()
            ->assertSessionHasErrors('kuis');

        $this->assertDatabaseHas('tm_kuis', [
            'id_kuis' => 'KTEST4',
            'status_publikasi' => 'draft',
            'id_publisher' => null,
        ]);
    }

    public function test_kuis_terbit_dapat_dikembalikan_ke_draft(): void
    {
        $kuis = $this->createKuis('KTEST5', 'terbit', 'U001');

        $this->actingAs(User::findOrFail('U001'))
            ->patch(route('kuis.unpublish', $kuis))
            ->assertRedirect(route('kuis.show', 'KTEST5'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('tm_kuis', [
            'id_kuis' => 'KTEST5',
            'status_publikasi' => 'draft',
            'id_publisher' => null,
        ]);
    }

    public function test_kuis_valid_dapat_dipublikasikan_dan_mencatat_penerbit(): void
    {
        $kuis = $this->createKuis('KTEST6');
        Soal::create([
            'id_soal' => 'STEST6',
            'id_kuis' => $kuis->id_kuis,
            'tipe' => 'pilihan_ganda',
            'pertanyaan' => 'Pertanyaan valid?',
            'opsi_a' => 'Jawaban benar',
            'opsi_b' => 'Jawaban salah',
            'opsi_c' => 'Jawaban salah',
            'opsi_d' => 'Jawaban salah',
            'jawaban' => 'A',
            'bobot' => 100,
        ]);

        $this->actingAs(User::findOrFail('U001'))
            ->patch(route('kuis.publish', $kuis))
            ->assertRedirect(route('kuis.show', 'KTEST6'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('tm_kuis', [
            'id_kuis' => 'KTEST6',
            'status_publikasi' => 'terbit',
            'id_publisher' => 'U001',
        ]);
    }

    private function createKuis(
        string $idKuis,
        string $statusPublikasi = 'draft',
        ?string $idPublisher = null
    ): Kuis {
        return Kuis::create([
            'id_kuis' => $idKuis,
            'judul' => 'Kuis Pengujian '.$idKuis,
            'kategori' => 'kuis harian',
            'tingkat_kesulitan' => 'sedang',
            'id_mapel' => 'MP01',
            'id_tahun_ajaran' => 'TA01',
            'id_user' => 'U001',
            'alokasi_waktu' => 60,
            'kkm' => 75,
            'status_publikasi' => $statusPublikasi,
            'id_publisher' => $idPublisher,
            'is_aktif' => true,
        ]);
    }
}
