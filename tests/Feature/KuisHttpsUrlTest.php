<?php

namespace Tests\Feature;

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class KuisHttpsUrlTest extends TestCase
{
    private User $siswa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);

        $this->withoutVite();
        $this->createSchema();
        $this->seedScenario();
    }

    public function test_answer_url_uses_https_when_app_url_is_https(): void
    {
        config(['app.url' => 'https://edukasi-itik.my.id']);
        (new AppServiceProvider($this->app))->boot();

        $response = $this->actingAs($this->siswa)
            ->get('/siswa/kuis/K001/kerjakan')
            ->assertOk()
            ->assertViewIs('siswa.kuis.kerjakan');

        $this->assertMatchesRegularExpression(
            '/data-jawaban-url="https:\/\/[^"]+\/siswa\/kuis\/K001\/jawaban"/',
            $response->getContent(),
        );
        $this->assertMatchesRegularExpression(
            '/<link rel="stylesheet" href="https:\/\/[^"]+\/css\/siswa\/kuis\/kerjakan\.css">/',
            $response->getContent(),
        );
        $this->assertMatchesRegularExpression(
            '/<script defer src="https:\/\/[^"]+\/js\/siswa\/kuis\/kerjakan\.js"><\/script>/',
            $response->getContent(),
        );
    }

    public function test_answer_url_uses_forwarded_https_scheme_from_hosting_proxy(): void
    {
        config(['app.url' => 'http://localhost']);
        URL::forceScheme(null);

        $response = $this->actingAs($this->siswa)
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/siswa/kuis/K001/kerjakan')
            ->assertOk();

        $this->assertMatchesRegularExpression(
            '/data-jawaban-url="https:\/\/[^"]+\/siswa\/kuis\/K001\/jawaban"/',
            $response->getContent(),
        );
    }

    public function test_kerjakan_blade_has_no_hardcoded_http_urls(): void
    {
        $viewSource = file_get_contents(resource_path('views/siswa/kuis/kerjakan.blade.php'));

        $this->assertIsString($viewSource);
        $this->assertStringNotContainsString('http://', $viewSource);
    }

    private function createSchema(): void
    {
        Schema::create('user', function (Blueprint $table): void {
            $table->string('id_user', 50)->primary();
            $table->string('nama_lengkap', 100);
            $table->string('role', 20);
            $table->string('status', 20)->default('aktif');
            $table->string('password');
            $table->boolean('wajib_ganti_password')->default(false);
        });

        Schema::create('kuis', function (Blueprint $table): void {
            $table->string('id_kuis', 50)->primary();
            $table->string('judul', 150);
            $table->string('kategori', 50);
            $table->unsignedInteger('alokasi_waktu');
            $table->dateTime('waktu_selesai')->nullable();
            $table->string('id_user', 50);
            $table->string('status_publikasi', 20);
            $table->boolean('is_aktif')->default(true);
        });

        Schema::create('sesi_kuis', function (Blueprint $table): void {
            $table->increments('id_sesi');
            $table->string('id_kuis', 50);
            $table->string('id_user', 50);
            $table->unsignedInteger('percobaan_ke')->default(1);
            $table->timestamp('waktu_mulai');
            $table->timestamp('waktu_selesai')->nullable();
        });

        Schema::create('soal', function (Blueprint $table): void {
            $table->string('id_soal', 50)->primary();
            $table->string('id_kuis', 50);
            $table->text('pertanyaan');
            foreach (['a', 'b', 'c', 'd', 'e'] as $option) {
                $table->string('opsi_'.$option)->nullable();
            }
            $table->string('jawaban', 5)->nullable();
            $table->decimal('bobot', 5, 2)->default(1);
        });

        Schema::create('draft_jawaban', function (Blueprint $table): void {
            $table->increments('id_draft');
            $table->string('id_kuis', 50);
            $table->string('id_user', 50);
            $table->string('id_soal', 50);
            $table->string('jawaban_dipilih', 5)->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    private function seedScenario(): void
    {
        DB::table('user')->insert([
            [
                'id_user' => 'U001',
                'nama_lengkap' => 'Guru',
                'role' => 'guru',
                'status' => 'aktif',
                'password' => 'secret',
                'wajib_ganti_password' => false,
            ],
            [
                'id_user' => 'U002',
                'nama_lengkap' => 'Siswa',
                'role' => 'siswa',
                'status' => 'aktif',
                'password' => 'secret',
                'wajib_ganti_password' => false,
            ],
        ]);

        DB::table('kuis')->insert([
            'id_kuis' => 'K001',
            'judul' => 'Kuis HTTPS',
            'kategori' => 'pre-test',
            'alokasi_waktu' => 30,
            'id_user' => 'U001',
            'status_publikasi' => 'terbit',
            'is_aktif' => true,
        ]);

        DB::table('sesi_kuis')->insert([
            'id_kuis' => 'K001',
            'id_user' => 'U002',
            'percobaan_ke' => 1,
            'waktu_mulai' => now()->subMinutes(5),
        ]);

        DB::table('soal')->insert([
            'id_soal' => 'S001',
            'id_kuis' => 'K001',
            'pertanyaan' => 'Pertanyaan tes',
            'opsi_a' => 'A',
            'jawaban' => 'A',
            'bobot' => 100,
        ]);

        $this->siswa = User::findOrFail('U002');
    }
}
