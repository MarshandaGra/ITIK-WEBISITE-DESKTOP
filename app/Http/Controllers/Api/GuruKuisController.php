<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Kuis;
use App\Models\Materi;
use App\Models\Remedial;
use App\Models\Soal;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\MateriKelasService;
use App\Services\KuisBobotService;
use App\Services\KuisPenilaianService;
use App\Services\KuisPrePostUnikService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GuruKuisController extends Controller
{
    private const KATEGORI = ['post-test', 'pre-test', 'kuis harian', 'ulangan', 'remedial'];

    public function index(Request $request, MateriKelasService $materiKelasService): JsonResponse
    {
        $query = Kuis::query()->where('is_aktif', true);
        $guru = $request->user();

        if ($guru instanceof User && $guru->role === 'guru') {
            $mapelIds = $materiKelasService->mapelIdsUntukGuru($guru);
            $tahunAjaran = TahunAjaran::aktif();

            $query
                ->whereIn('id_mapel', $mapelIds)
                ->when(
                    $tahunAjaran !== null,
                    fn ($query) => $query->where(function ($query) use ($tahunAjaran): void {
                        $query->where('id_tahun_ajaran', $tahunAjaran->id_tahun_ajaran)
                            ->orWhereNull('id_tahun_ajaran');
                    }),
                    fn ($query) => $query->whereRaw('1 = 0'),
                );
        }

        return response()->json(
            $query
                ->with(['pembuat:id_user,nama_lengkap', 'materi:id_materi,judul', 'remedial'])
                ->withCount('soal')
                ->latest('created_at')
                ->orderByDesc('id_kuis')
                ->paginate(20)
        );
    }

    public function store(Request $request, KuisPrePostUnikService $kuisPrePostUnik): JsonResponse
    {
        $validated = $this->validatedKuis($request);
        $materi = $validated['materi'] ?? [];
        $idKuisAsal = $validated['id_kuis_asal'] ?? null;

        if (in_array($validated['kategori'], ['pre-test', 'post-test'], true)) {
            if ($materi === []) {
                throw ValidationException::withMessages([
                    'materi' => ['Pre-test dan post-test wajib dihubungkan dengan minimal satu materi.'],
                ]);
            }

            if (count($materi) > 1) {
                throw ValidationException::withMessages([
                    'materi' => ['Pre-test dan post-test hanya boleh dihubungkan ke tepat satu materi.'],
                ]);
            }

        }

        unset($validated['materi'], $validated['id_kuis_asal']);

        $kuis = DB::transaction(function () use ($validated, $materi, $idKuisAsal, $request, $kuisPrePostUnik): Kuis {
            if (in_array($validated['kategori'], ['pre-test', 'post-test'], true)) {
                $kuisPrePostUnik->pastikanUnikUntukMateri($materi, $validated['kategori']);
            }

            $kuis = Kuis::create([
                ...$validated,
                'id_kuis' => $this->nextKuisId(),
                'id_user' => $request->user()->id_user,
                'status_publikasi' => 'draft',
                'id_publisher' => null,
                'is_aktif' => true,
            ]);

            if ($kuis->kategori === 'remedial') {
                Remedial::create([
                    'id_kuis_remedial' => $kuis->id_kuis,
                    'id_kuis_asal' => $idKuisAsal,
                ]);
            } elseif ($materi !== []) {
                $kuis->materi()->sync($materi);
                $this->syncKelasDariMateri($kuis, $materi);
            }

            return $kuis;
        });

        return response()->json([
            'message' => 'Kuis berhasil dibuat sebagai draft.',
            'data' => $kuis->load(['materi', 'soal', 'remedial']),
        ], 201);
    }

    public function show(Kuis $kuis): JsonResponse
    {
        $kuis->load(['pembuat:id_user,nama_lengkap', 'materi', 'soal', 'remedial']);
        foreach ($kuis->soal as $soal) {
            $this->attachGambarUrl($soal);
        }

        return response()->json([
            'data' => $kuis,
        ]);
    }

    public function update(Request $request, Kuis $kuis, KuisPrePostUnikService $kuisPrePostUnik): JsonResponse
    {
        abort_if($kuis->status_publikasi !== 'draft', 409, 'Kuis yang sudah terbit tidak dapat diedit.');

        $validated = $this->validatedKuis($request, $kuis);
        $materi = $validated['materi'] ?? [];
        $idKuisAsal = $validated['id_kuis_asal'] ?? null;

        if (in_array($validated['kategori'], ['pre-test', 'post-test'], true)) {
            if ($materi === []) {
                throw ValidationException::withMessages([
                    'materi' => ['Pre-test dan post-test wajib dihubungkan dengan minimal satu materi.'],
                ]);
            }

            if (count($materi) > 1) {
                throw ValidationException::withMessages([
                    'materi' => ['Pre-test dan post-test hanya boleh dihubungkan ke tepat satu materi.'],
                ]);
            }

            if ($kuis->soal()->where('tipe', 'essay')->exists()) {
                throw ValidationException::withMessages([
                    'kategori' => ['Kuis yang memiliki essay tidak dapat menjadi pre-test atau post-test.'],
                ]);
            }
        }

        unset($validated['materi'], $validated['id_kuis_asal']);

        DB::transaction(function () use ($kuis, $validated, $materi, $idKuisAsal, $kuisPrePostUnik): void {
            if (in_array($validated['kategori'], ['pre-test', 'post-test'], true)) {
                $kuisPrePostUnik->pastikanUnikUntukMateri(
                    $materi,
                    $validated['kategori'],
                    $kuis->id_kuis
                );
            }

            $kuis->update($validated);

            if ($kuis->kategori === 'remedial') {
                Remedial::updateOrCreate(
                    ['id_kuis_remedial' => $kuis->id_kuis],
                    ['id_kuis_asal' => $idKuisAsal]
                );
            } else {
                $kuis->materi()->sync($materi);
                if ($materi !== []) {
                    $this->syncKelasDariMateri($kuis, $materi);
                }
                Remedial::where('id_kuis_remedial', $kuis->id_kuis)->delete();
            }
        });

        return response()->json([
            'message' => 'Kuis berhasil diperbarui.',
            'data' => $kuis->fresh()->load(['materi', 'soal', 'remedial']),
        ]);
    }

    public function destroy(Kuis $kuis): JsonResponse
    {
        $kuis->update(['is_aktif' => false]);

        return response()->json([
            'message' => 'Kuis berhasil diarsipkan.',
        ]);
    }

    public function publish(Request $request, Kuis $kuis): JsonResponse
    {
        return DB::transaction(function () use ($request, $kuis): JsonResponse {
            $kuis = Kuis::whereKey($kuis->getKey())->lockForUpdate()->firstOrFail();
            abort_if($kuis->status_publikasi !== 'draft', 409, 'Kuis ini sudah terbit.');
            abort_if(! $kuis->is_aktif, 409, 'Kuis yang sudah diarsipkan tidak dapat dipublikasikan.');

            app(KuisBobotService::class)->seimbangkan($kuis);
            $soal = $kuis->soal()->orderBy('id_soal')->get();
            $errors = [];

            if (! $kuis->judul || ! $kuis->kategori) {
                $errors[] = 'Judul dan kategori kuis wajib diisi.';
            }

            if (! $kuis->alokasi_waktu || $kuis->alokasi_waktu < 1) {
                $errors[] = 'Alokasi waktu harus lebih dari 0 menit.';
            }

            if ($kuis->kkm === null || $kuis->kkm < 0 || $kuis->kkm > 100) {
                $errors[] = 'KKM wajib diisi dengan nilai antara 0 sampai 100.';
            }

            if ($kuis->kategori === 'ulangan' && (
                ! $kuis->waktu_mulai ||
                ! $kuis->waktu_selesai ||
                $kuis->waktu_selesai->lessThanOrEqualTo($kuis->waktu_mulai)
            )) {
                $errors[] = 'Jadwal ulangan tidak valid.';
            }

            if ($soal->isEmpty()) {
                $errors[] = 'Kuis harus memiliki minimal satu soal.';
            }

            foreach ($soal as $index => $item) {
                $number = $index + 1;
                $isEssay = $item->tipe === 'essay';

                if (
                    empty(trim((string) $item->pertanyaan)) ||
                    $item->bobot === null ||
                    $item->bobot <= 0
                ) {
                    $errors[] = "Data soal nomor {$number} belum lengkap.";
                }

                if ($isEssay) {
                    if (in_array(strtolower(trim((string) $kuis->kategori)), ['pre-test', 'post-test'], true)) {
                        $errors[] = "Soal nomor {$number}: essay tidak diperbolehkan untuk pre-test atau post-test.";
                    }

                    continue;
                }

                $jawaban = strtoupper((string) $item->jawaban);
                $correctOption = 'opsi_'.strtolower($jawaban);
                if (
                    empty(trim((string) $item->opsi_a)) ||
                    empty(trim((string) $item->opsi_b)) ||
                    empty(trim((string) $item->opsi_c)) ||
                    empty(trim((string) $item->opsi_d)) ||
                    ! in_array($jawaban, ['A', 'B', 'C', 'D', 'E'], true) ||
                    empty(trim((string) ($item->$correctOption ?? '')))
                ) {
                    $errors[] = "Data soal nomor {$number} belum lengkap.";
                }
            }

            $totalBobot = round((float) $soal->sum('bobot'), 2);

            if ($soal->isNotEmpty() && $totalBobot !== 100.0) {
                $errors[] = 'Total bobot semua soal harus tepat 100.';
            }

            if ($errors !== []) {
                throw ValidationException::withMessages([
                    'publish' => $errors,
                ]);
            }

            $kuis->update([
                'status_publikasi' => 'terbit',
                'id_publisher' => $request->user()->id_user,
            ]);

            return response()->json([
                'message' => 'Kuis berhasil dipublikasikan.',
                'data' => $kuis->fresh(),
            ]);
        });
    }

    public function storeSoal(Request $request, Kuis $kuis): JsonResponse
    {
        $soal = DB::transaction(function () use ($request, $kuis): Soal {
            $kuis = Kuis::whereKey($kuis->getKey())->lockForUpdate()->firstOrFail();
            $this->ensureDraft($kuis);
            $this->ensureNoPendingEssayGrades($kuis);
            $validated = $this->validatedSoal($request, $kuis);

            $duplicate = $kuis->soal()->where('pertanyaan', $validated['pertanyaan'])->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'pertanyaan' => ['Pertanyaan tersebut sudah ada di kuis ini.'],
                ]);
            }

            if ($validated['tipe'] === 'pilihan_ganda') {
                $this->ensureCorrectOption($validated);
            }
            $gambar = $this->storeGambarSoal($request);
            unset($validated['gambar']);
            $soal = $kuis->soal()->create([
                ...$validated,
                'id_soal' => $this->nextSoalId(),
                'bobot' => 1,
                'gambar' => $gambar,
            ]);

            app(KuisBobotService::class)->seimbangkan($kuis);

            return $this->attachGambarUrl($soal->fresh());
        });

        return response()->json([
            'message' => 'Soal berhasil ditambahkan.',
            'data' => $soal,
        ], 201);
    }

    public function updateSoal(Request $request, Kuis $kuis, Soal $soal): JsonResponse
    {
        $gambarLama = null;
        $updated = DB::transaction(function () use ($request, $kuis, $soal, &$gambarLama): Soal {
            $kuis = Kuis::whereKey($kuis->getKey())->lockForUpdate()->firstOrFail();
            $soal = Soal::whereKey($soal->getKey())->firstOrFail();
            $this->ensureSoalBelongsToKuis($kuis, $soal);
            $this->ensureDraft($kuis);
            $this->ensureNoPendingEssayGrades($kuis);
            $validated = $this->validatedSoal($request, $kuis, $soal->tipe);

            $duplicate = $kuis->soal()
                ->where('pertanyaan', $validated['pertanyaan'])
                ->where('id_soal', '!=', $soal->id_soal)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'pertanyaan' => ['Pertanyaan tersebut sudah ada di kuis ini.'],
                ]);
            }

            if ($validated['tipe'] === 'pilihan_ganda') {
                $this->ensureCorrectOption($validated);
            }
            unset($validated['gambar']);
            if ($request->hasFile('gambar')) {
                $gambarLama = $soal->gambar;
                $validated['gambar'] = $this->storeGambarSoal($request);
            }
            $soal->update($validated);
            app(KuisBobotService::class)->seimbangkan($kuis);

            return $this->attachGambarUrl($soal->fresh());
        });

        if ($gambarLama !== null && Storage::disk('public')->exists($gambarLama)) {
            Storage::disk('public')->delete($gambarLama);
        }

        return response()->json([
            'message' => 'Soal berhasil diperbarui.',
            'data' => $updated,
        ]);
    }

    public function destroySoal(Kuis $kuis, Soal $soal): JsonResponse
    {
        $gambar = null;
        DB::transaction(function () use ($kuis, $soal, &$gambar): void {
            $kuis = Kuis::whereKey($kuis->getKey())->lockForUpdate()->firstOrFail();
            $soal = Soal::whereKey($soal->getKey())->firstOrFail();
            $this->ensureSoalBelongsToKuis($kuis, $soal);
            $this->ensureDraft($kuis);
            $this->ensureNoPendingEssayGrades($kuis);
            $gambar = $soal->gambar;
            $soal->delete();
            app(KuisBobotService::class)->seimbangkan($kuis);
        });

        if ($gambar !== null && Storage::disk('public')->exists($gambar)) {
            Storage::disk('public')->delete($gambar);
        }

        return response()->json([
            'message' => 'Soal berhasil dihapus.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedKuis(Request $request, ?Kuis $kuis = null): array
    {
        $supportsTahunAjaran = Schema::hasColumn('tm_kuis', 'id_tahun_ajaran');
        $idTahunAjaran = $supportsTahunAjaran ? $kuis?->id_tahun_ajaran : null;
        if ($supportsTahunAjaran && $idTahunAjaran === null && Schema::hasTable('tm_tahun_ajaran')) {
            $idTahunAjaran = TahunAjaran::aktif()?->id_tahun_ajaran;
        }

        $mapelRules = ['nullable', 'string'];
        if (Schema::hasTable('tm_mapel')) {
            $mapelRules[] = Rule::exists('tm_mapel', 'id_mapel')
                ->where(fn ($query) => $query
                    ->where('is_aktif', true)
                    ->when($kuis !== null, fn ($query) => $query->orWhere('id_mapel', $kuis->id_mapel)));
        } else {
            $mapelRules[] = 'prohibited';
        }

        $validated = $request->validate([
            'judul' => ['required', 'string', 'max:150'],
            'deskripsi' => ['nullable', 'string'],
            'kategori' => ['required', Rule::in(self::KATEGORI)],
            'id_mapel' => $mapelRules,
            'alokasi_waktu' => ['nullable', 'integer', 'min:1', 'max:300'],
            'kkm' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'waktu_mulai' => ['required_if:kategori,ulangan', 'nullable', 'date'],
            'waktu_selesai' => ['required_if:kategori,ulangan', 'nullable', 'date'],
            'materi' => ['nullable', 'array'],
            'materi.*' => ['string', 'exists:tm_materi,id_materi'],
            'id_kuis_asal' => ['required_if:kategori,remedial', 'nullable', 'string', 'exists:tm_kuis,id_kuis'],
        ]);

        $materiIds = $validated['materi'] ?? [];
        if ($materiIds !== [] &&
            isset($validated['id_mapel']) &&
            Schema::hasColumn('tm_materi', 'id_mapel') &&
            Materi::query()
                ->whereIn('id_materi', $materiIds)
                ->where('id_mapel', $validated['id_mapel'])
                ->count() !== count(array_unique($materiIds))) {
            throw ValidationException::withMessages([
                'materi' => ['Semua materi harus berasal dari mata pelajaran yang dipilih.'],
            ]);
        }

        if ($supportsTahunAjaran) {
            $validated['id_tahun_ajaran'] = $idTahunAjaran;
        }

        if ($validated['kategori'] === 'ulangan') {
            if (
                now()->greaterThan($validated['waktu_mulai']) ||
                now()->greaterThanOrEqualTo($validated['waktu_selesai']) ||
                $validated['waktu_selesai'] <= $validated['waktu_mulai']
            ) {
                throw ValidationException::withMessages([
                    'waktu_selesai' => ['Jadwal ulangan tidak valid.'],
                ]);
            }
        } else {
            $validated['waktu_mulai'] = null;
            $validated['waktu_selesai'] = null;
        }

        if ($validated['kategori'] === 'remedial') {
            $kuisAsal = Kuis::query()
                ->where('id_kuis', $validated['id_kuis_asal'])
                ->where('is_aktif', true)
                ->where('status_publikasi', 'terbit')
                ->where('kategori', '!=', 'remedial')
                ->first();

            if (! $kuisAsal) {
                throw ValidationException::withMessages([
                    'id_kuis_asal' => ['Kuis asal tidak valid untuk remedial.'],
                ]);
            }
        }

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedSoal(Request $request, Kuis $kuis, string $defaultType = 'pilihan_ganda'): array
    {
        $essay = $request->input('tipe', $defaultType) === 'essay';
        $validated = $request->validate([
            'tipe' => ['sometimes', 'required', Rule::in(['pilihan_ganda', 'essay'])],
            'pertanyaan' => ['required', 'string'],
            'opsi_a' => $essay ? 'exclude' : ['required', 'string', 'max:255'],
            'opsi_b' => $essay ? 'exclude' : ['required', 'string', 'max:255'],
            'opsi_c' => $essay ? 'exclude' : ['required', 'string', 'max:255'],
            'opsi_d' => $essay ? 'exclude' : ['required', 'string', 'max:255'],
            'opsi_e' => $essay ? 'exclude' : ['nullable', 'string', 'max:255'],
            'jawaban' => [
                Rule::excludeIf($essay),
                'required',
                Rule::in(['A', 'B', 'C', 'D', 'E']),
            ],
            'gambar' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'tingkat_kesulitan' => ['nullable', Rule::in(['mudah', 'sedang', 'sulit'])],
        ]);

        $validated['tipe'] ??= $defaultType;
        $validated['tingkat_kesulitan'] ??= 'mudah';

        if ($essay) {
            if (in_array(strtolower(trim((string) $kuis->kategori)), ['pre-test', 'post-test'], true)) {
                throw ValidationException::withMessages([
                    'tipe' => ['Soal essay tidak diperbolehkan untuk pre-test atau post-test.'],
                ]);
            }

            foreach (['opsi_a', 'opsi_b', 'opsi_c', 'opsi_d', 'opsi_e', 'jawaban'] as $field) {
                $validated[$field] = null;
            }
        }

        return $validated;
    }

    private function storeGambarSoal(Request $request): ?string
    {
        if (! $request->hasFile('gambar')) {
            return null;
        }

        $path = $request->file('gambar')->store('soal', 'public');
        if ($path === false) {
            throw new RuntimeException('Gambar soal gagal disimpan.');
        }

        return $path;
    }

    private function attachGambarUrl(Soal $soal): Soal
    {
        $path = $soal->gambar;
        $soal->setAttribute(
            'gambar_url',
            $path !== null && Storage::disk('public')->exists($path)
                ? Storage::disk('public')->url($path)
                : null
        );

        return $soal;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function ensureCorrectOption(array $validated): void
    {
        $correctOption = 'opsi_'.strtolower($validated['jawaban']);

        if (empty(trim($validated[$correctOption] ?? ''))) {
            throw ValidationException::withMessages([
                'jawaban' => ["Opsi {$validated['jawaban']} yang menjadi jawaban benar wajib diisi."],
            ]);
        }
    }

    private function ensureDraft(Kuis $kuis): void
    {
        abort_if($kuis->status_publikasi !== 'draft', 409, 'Kuis yang sudah terbit tidak dapat diubah.');
    }

    private function ensureNoPendingEssayGrades(Kuis $kuis): void
    {
        if (app(KuisPenilaianService::class)->adaPenilaianTertunda($kuis->id_kuis)) {
            throw ValidationException::withMessages([
                'kuis' => ['Kuis tidak dapat diubah selama masih ada jawaban yang menunggu penilaian.'],
            ]);
        }
    }

    private function ensureSoalBelongsToKuis(Kuis $kuis, Soal $soal): void
    {
        abort_unless($soal->id_kuis === $kuis->id_kuis, 404);
    }

    /**
     * @param  array<int, string>  $materiIds
     */
    private function syncKelasDariMateri(Kuis $kuis, array $materiIds): void
    {
        if (! Schema::hasTable('tp_materi_kelas') || ! Schema::hasTable('tp_kuis_kelas')) {
            return;
        }

        $kelasIds = DB::table('tp_materi_kelas')
            ->whereIn('id_materi', $materiIds)
            ->distinct()
            ->pluck('id_kelas')
            ->all();

        $kuis->kelas()->sync($kelasIds);
    }

    private function nextKuisId(): string
    {
        $number = Kuis::query()
            ->pluck('id_kuis')
            ->map(fn (string $id): int => (int) preg_replace('/^K/', '', $id))
            ->max() ?? 0;

        return 'K'.str_pad((string) ($number + 1), 3, '0', STR_PAD_LEFT);
    }

    private function nextSoalId(): string
    {
        $number = Soal::query()
            ->pluck('id_soal')
            ->map(fn (string $id): int => (int) preg_replace('/^S/', '', $id))
            ->max() ?? 0;

        return 'S'.str_pad((string) ($number + 1), 3, '0', STR_PAD_LEFT);
    }
}
