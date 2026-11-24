<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Kuis;
use App\Models\Mapel;
use App\Models\Materi;
use App\Models\Remedial;
use App\Models\Soal;
use App\Models\TahunAjaran;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class GuruKuisController extends Controller
{
    private const KATEGORI = ['post-test', 'pre-test', 'kuis harian', 'ulangan', 'remedial'];

    public function tahunAjaranAktif(): JsonResponse
    {
        $table = (new TahunAjaran)->getTable();
        if (! Schema::hasTable($table) && Schema::hasTable('tahun_ajaran')) {
            $table = 'tahun_ajaran';
        }

        $tahunAjaran = Schema::hasTable($table)
            ? DB::table($table)
                ->where('is_aktif', true)
                ->first(['id_tahun_ajaran', 'nama'])
            : null;

        if ($tahunAjaran === null) {
            return response()->json([
                'message' => 'Belum ada tahun ajaran aktif.',
            ], 404);
        }

        return response()->json([
            'data' => [
                'id_tahun_ajaran' => $tahunAjaran->id_tahun_ajaran,
                'nama' => $tahunAjaran->nama,
            ],
        ]);
    }

    public function index(): JsonResponse
    {
        return response()->json(
            Kuis::query()
                ->where('is_aktif', true)
                ->with(['pembuat:id_user,nama_lengkap', 'materi:id_materi,judul', 'remedial'])
                ->withCount('soal')
                ->latest('created_at')
                ->orderByDesc('id_kuis')
                ->paginate(20)
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatedKuis($request);
        $materi = $validated['materi'] ?? [];
        $idKuisAsal = $validated['id_kuis_asal'] ?? null;
        unset($validated['materi'], $validated['id_kuis_asal']);

        $kuis = DB::transaction(function () use ($validated, $materi, $idKuisAsal, $request): Kuis {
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
        return response()->json([
            'data' => $kuis->load(['pembuat:id_user,nama_lengkap', 'materi', 'soal', 'remedial']),
        ]);
    }

    public function update(Request $request, Kuis $kuis): JsonResponse
    {
        abort_if($kuis->status_publikasi !== 'draft', 409, 'Kuis yang sudah terbit tidak dapat diedit.');

        $validated = $this->validatedKuis($request, $kuis);
        $materi = $validated['materi'] ?? [];
        $idKuisAsal = $validated['id_kuis_asal'] ?? null;
        unset($validated['materi'], $validated['id_kuis_asal']);

        DB::transaction(function () use ($kuis, $validated, $materi, $idKuisAsal): void {
            $kuis->update($validated);

            if ($kuis->kategori === 'remedial') {
                Remedial::updateOrCreate(
                    ['id_kuis_remedial' => $kuis->id_kuis],
                    ['id_kuis_asal' => $idKuisAsal]
                );
            } else {
                $kuis->materi()->sync($materi);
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
        abort_if($kuis->status_publikasi !== 'draft', 409, 'Kuis ini sudah terbit.');
        abort_if(! $kuis->is_aktif, 409, 'Kuis yang sudah diarsipkan tidak dapat dipublikasikan.');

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

            if ($item->tipe_soal === 'esai') {
                if (! $item->pertanyaan || $item->bobot === null || $item->bobot <= 0) {
                    $errors[] = "Data soal nomor {$number} belum lengkap.";
                }

                continue;
            }

            $correctOption = 'opsi_'.strtolower($item->jawaban);

            if (
                ! $item->pertanyaan ||
                ! $item->opsi_a ||
                ! $item->opsi_b ||
                ! $item->opsi_c ||
                ! $item->opsi_d ||
                ! in_array($item->jawaban, ['A', 'B', 'C', 'D', 'E'], true) ||
                ! $item->$correctOption ||
                $item->bobot === null ||
                $item->bobot <= 0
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
    }

    public function storeSoal(Request $request, Kuis $kuis): JsonResponse
    {
        $this->ensureDraft($kuis);
        $validated = $this->validatedSoal($request);

        $duplicate = $kuis->soal()->where('pertanyaan', $validated['pertanyaan'])->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'pertanyaan' => ['Pertanyaan tersebut sudah ada di kuis ini.'],
            ]);
        }

        if ($validated['jawaban'] !== null) {
            $this->ensureCorrectOption($validated);
        }
        $totalBobot = (float) $kuis->soal()->sum('bobot') + (float) $validated['bobot'];

        if ($totalBobot > 100) {
            throw ValidationException::withMessages([
                'bobot' => ['Total bobot soal tidak boleh lebih dari 100.'],
            ]);
        }

        $imagePath = null;
        $questionId = $this->nextSoalId();

        try {
            if ($request->hasFile('gambar')) {
                $imagePath = $request->file('gambar')->store('soal', 'public');
                if ($imagePath === false) {
                    throw new RuntimeException('Gambar soal gagal disimpan.');
                }
                $validated['gambar_path'] = $imagePath;
            }

            unset($validated['gambar']);
            $soal = $kuis->soal()->create([
                ...$validated,
                'id_soal' => $questionId,
            ]);
        } catch (Throwable $exception) {
            if (is_string($imagePath)) {
                $this->deleteQuestionImage($imagePath, $questionId);
            }

            throw $exception;
        }

        return response()->json([
            'message' => 'Soal berhasil ditambahkan.',
            'data' => $soal,
        ], 201);
    }

    public function updateSoal(Request $request, Kuis $kuis, Soal $soal): JsonResponse
    {
        $this->ensureSoalBelongsToKuis($kuis, $soal);
        $this->ensureDraft($kuis);
        $validated = $this->validatedSoal($request);

        $duplicate = $kuis->soal()
            ->where('pertanyaan', $validated['pertanyaan'])
            ->where('id_soal', '!=', $soal->id_soal)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'pertanyaan' => ['Pertanyaan tersebut sudah ada di kuis ini.'],
            ]);
        }

        if ($validated['jawaban'] !== null) {
            $this->ensureCorrectOption($validated);
        }
        $totalBobot = (float) $kuis->soal()->sum('bobot')
            - (float) $soal->bobot
            + (float) $validated['bobot'];

        if ($totalBobot > 100) {
            throw ValidationException::withMessages([
                'bobot' => ['Total bobot soal tidak boleh lebih dari 100.'],
            ]);
        }

        $oldImagePath = $soal->gambar_path;
        $newImagePath = null;

        try {
            if ($request->hasFile('gambar')) {
                $newImagePath = $request->file('gambar')->store('soal', 'public');
                if ($newImagePath === false) {
                    throw new RuntimeException('Gambar soal gagal disimpan.');
                }
                $validated['gambar_path'] = $newImagePath;
            }

            unset($validated['gambar']);
            $soal->update($validated);
        } catch (Throwable $exception) {
            if (is_string($newImagePath)) {
                $this->deleteQuestionImage($newImagePath, $soal->id_soal);
            }

            throw $exception;
        }

        if ($newImagePath !== null && $oldImagePath && $oldImagePath !== $newImagePath) {
            $this->deleteQuestionImage($oldImagePath, $soal->id_soal);
        }

        return response()->json([
            'message' => 'Soal berhasil diperbarui.',
            'data' => $soal->fresh(),
        ]);
    }

    public function destroySoal(Kuis $kuis, Soal $soal): JsonResponse
    {
        $this->ensureSoalBelongsToKuis($kuis, $soal);
        $this->ensureDraft($kuis);
        $imagePath = $soal->gambar_path;
        $soal->delete();

        if ($imagePath) {
            $this->deleteQuestionImage($imagePath, $soal->id_soal);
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
        $kuisTable = (new Kuis)->getTable();
        if (! Schema::hasColumn($kuisTable, 'id_tahun_ajaran') &&
            Schema::hasColumn('kuis', 'id_tahun_ajaran')) {
            $kuisTable = 'kuis';
        }
        $supportsTahunAjaran = Schema::hasColumn($kuisTable, 'id_tahun_ajaran');
        $idTahunAjaran = $supportsTahunAjaran ? $kuis?->id_tahun_ajaran : null;
        $tahunAjaranTable = (new TahunAjaran)->getTable();
        if (! Schema::hasTable($tahunAjaranTable) && Schema::hasTable('tahun_ajaran')) {
            $tahunAjaranTable = 'tahun_ajaran';
        }
        if ($supportsTahunAjaran && $idTahunAjaran === null && Schema::hasTable($tahunAjaranTable)) {
            $idTahunAjaran = DB::table($tahunAjaranTable)
                ->where('is_aktif', true)
                ->value('id_tahun_ajaran');
        }
        if ($supportsTahunAjaran && $idTahunAjaran === null) {
            throw ValidationException::withMessages([
                'tahun_ajaran' => ['Belum ada tahun ajaran aktif. Hubungi admin sekolah.'],
            ]);
        }

        $mapelTable = (new Mapel)->getTable();
        if (! Schema::hasTable($mapelTable) && Schema::hasTable('mapel')) {
            $mapelTable = 'mapel';
        }
        $mapelRules = ['nullable', 'string'];
        if (Schema::hasTable($mapelTable)) {
            $mapelRules[] = Rule::exists($mapelTable, 'id_mapel')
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
            'tingkat_kesulitan' => ['nullable', Rule::in(['mudah', 'sedang', 'sulit'])],
            'alokasi_waktu' => ['nullable', 'integer', 'min:1', 'max:300'],
            'kkm' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'waktu_mulai' => ['required_if:kategori,ulangan', 'nullable', 'date'],
            'waktu_selesai' => ['required_if:kategori,ulangan', 'nullable', 'date'],
            'materi' => ['nullable', 'array'],
            'materi.*' => ['string', Rule::exists((new Materi)->getTable(), 'id_materi')],
            'id_kuis_asal' => [
                'required_if:kategori,remedial',
                'nullable',
                'string',
                Rule::exists((new Kuis)->getTable(), 'id_kuis'),
            ],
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
        $validated['tingkat_kesulitan'] ??= $kuis?->tingkat_kesulitan ?? 'mudah';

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
    private function validatedSoal(Request $request): array
    {
        $isPilihanGanda = collect($request->only([
            'opsi_a',
            'opsi_b',
            'opsi_c',
            'opsi_d',
            'opsi_e',
            'jawaban',
        ]))->contains(fn ($value): bool => filled($value));

        $validated = $request->validate([
            'pertanyaan' => ['required', 'string'],
            'tipe_soal' => ['prohibited'],
            'opsi_a' => $isPilihanGanda ? ['required', 'string', 'max:255'] : ['prohibited'],
            'opsi_b' => $isPilihanGanda ? ['required', 'string', 'max:255'] : ['prohibited'],
            'opsi_c' => $isPilihanGanda ? ['required', 'string', 'max:255'] : ['prohibited'],
            'opsi_d' => $isPilihanGanda ? ['required', 'string', 'max:255'] : ['prohibited'],
            'opsi_e' => $isPilihanGanda ? ['nullable', 'string', 'max:255'] : ['prohibited'],
            'jawaban' => $isPilihanGanda ? ['required', Rule::in(['A', 'B', 'C', 'D', 'E'])] : ['prohibited'],
            'bobot' => ['required', 'numeric', 'min:0.01', 'max:100'],
            'gambar' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:5120'],
        ]);

        if (! $isPilihanGanda) {
            $validated += [
                'opsi_a' => null,
                'opsi_b' => null,
                'opsi_c' => null,
                'opsi_d' => null,
                'opsi_e' => null,
                'jawaban' => null,
            ];
        }

        return $validated;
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

    private function ensureSoalBelongsToKuis(Kuis $kuis, Soal $soal): void
    {
        abort_unless($soal->id_kuis === $kuis->id_kuis, 404);
    }

    private function deleteQuestionImage(string $path, string $questionId): void
    {
        $disk = Storage::disk('public');
        if ($disk->exists($path) && ! $disk->delete($path)) {
            Log::warning('Gagal menghapus gambar soal.', [
                'id_soal' => $questionId,
                'path' => $path,
            ]);
        }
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
