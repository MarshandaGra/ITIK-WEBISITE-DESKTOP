<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DraftJawaban;
use App\Models\Kelas;
use App\Models\Kuis;
use App\Models\Materi;
use App\Models\Mengerjakan;
use App\Models\NilaiEssay;
use App\Models\Progress;
use App\Models\RemedialSiswa;
use App\Models\SesiKuis;
use App\Models\Soal;
use App\Models\User;
use App\Services\KuisSubmissionService;
use App\Services\MateriProgressService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SiswaController extends Controller
{
    public function __construct(
        private MateriProgressService $materiProgressService,
        private KuisSubmissionService $kuisSubmissionService,
    ) {}

    public function materi(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Schema::hasTable('tp_materi_kelas'), 503, 'Relasi kelas materi belum tersedia.');
        $idKelas = Kelas::kelasAktifSiswa($user);

        $materi = Materi::query()
            ->where('is_aktif', true)
            ->when(
                $idKelas !== null,
                fn (Builder $query) => $query->whereHas(
                    'kelasTerkait',
                    fn (Builder $kelasQuery) => $kelasQuery->where('tm_kelas.id_kelas', $idKelas),
                ),
                fn (Builder $query) => $query->whereRaw('1 = 0'),
            )
            ->with([
                'progress' => fn ($query) => $query->where('id_user', $user->id_user),
                'kelasTerkait:id_kelas,nama_kelas,tingkat',
                'mapel:id_mapel,kode_mapel,nama_mapel',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id_materi')
            ->paginate(20);

        $materi->getCollection()->transform(fn (Materi $item): array => $this->materiPayload($item));

        return response()->json($materi);
    }

    public function showMateri(Request $request, Materi $materi): JsonResponse
    {
        $this->ensureMateriAccessible($materi, $request->user());

        $progress = Progress::firstOrCreate(
            [
                'id_materi' => $materi->id_materi,
                'id_user' => $request->user()->id_user,
            ],
            [
                'id_progress' => 'P'.Str::upper(Str::random(10)),
                'status' => 'sedang belajar',
                'tanggal' => now()->toDateString(),
            ]
        );

        return response()->json([
            'data' => [
                ...$this->materiPayload($materi),
            ],
            'progress' => $progress,
        ]);
    }

    public function pdf(Request $request, Materi $materi): StreamedResponse
    {
        $this->ensureMateriAccessible($materi, $request->user());

        abort_unless(
            $materi->isi_materi && Storage::disk('public')->exists($materi->isi_materi),
            404,
            'File PDF tidak ditemukan.',
        );

        return Storage::disk('public')->download(
            $materi->isi_materi,
            basename($materi->isi_materi),
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function selesaikanMateri(Request $request, Materi $materi): JsonResponse
    {
        $this->ensureMateriAccessible($materi, $request->user());

        if ($this->materiProgressService->hasPostTestBelumDikerjakan($materi, $request->user()->id_user)) {
            throw ValidationException::withMessages([
                'materi' => ['Selesaikan Post-test terlebih dahulu sebelum menandai materi selesai.'],
            ]);
        }

        $progress = Progress::firstOrCreate(
            [
                'id_materi' => $materi->id_materi,
                'id_user' => $request->user()->id_user,
            ],
            [
                'id_progress' => 'P'.Str::upper(Str::random(10)),
                'status' => 'selesai',
                'tanggal' => now()->toDateString(),
            ]
        );

        $progress->update([
            'status' => 'selesai',
            'tanggal' => now()->toDateString(),
        ]);

        return response()->json([
            'message' => 'Materi berhasil ditandai selesai.',
            'data' => $progress->fresh(),
        ]);
    }

    public function kuis(Request $request): JsonResponse
    {
        $user = $request->user();
        $idKelas = (Schema::hasTable('tp_anggota_kelas') && Schema::hasTable('tp_kuis_kelas'))
            ? Kelas::kelasAktifSiswa($user)
            : null;
        $materiKelasFallback = Schema::hasTable('tp_materi_kuis')
            && Schema::hasTable('tp_materi_kelas')
            && Schema::hasTable('tp_kuis_kelas');

        $kuis = Kuis::query()
            ->where('status_publikasi', 'terbit')
            ->where('is_aktif', true)
            ->whereHas('soal')
            ->where(function (Builder $query) use ($user, $idKelas, $materiKelasFallback): void {
                $query->where(function (Builder $subQ) use ($idKelas, $materiKelasFallback): void {
                    $subQ->where('kategori', '!=', 'remedial');
                    if (Schema::hasTable('tp_kuis_kelas')) {
                        if ($idKelas) {
                            $subQ->where(function (Builder $assignment) use ($idKelas, $materiKelasFallback): void {
                                $assignment->whereHas('kelas', fn (Builder $kelas) => $kelas
                                    ->where('tp_kuis_kelas.id_kelas', $idKelas));

                                if ($materiKelasFallback) {
                                    $assignment->orWhere(function (Builder $fallback) use ($idKelas): void {
                                        $fallback->whereDoesntHave('kelas')
                                            ->whereHas('materi', fn (Builder $materi) => $materi
                                                ->whereHas('kelasTerkait', fn (Builder $kelas) => $kelas
                                                    ->where('tp_materi_kelas.id_kelas', $idKelas)));
                                    });
                                }
                            });
                        } else {
                            $subQ->whereDoesntHave('kelas');
                        }
                    }
                })
                    ->orWhereHas('remedialSiswa', function (Builder $query) use ($user): void {
                        $query->where('status', 'ditugaskan')
                            ->whereHas('mengerjakanAsal', function (Builder $query) use ($user): void {
                                $query->where('id_user', $user->id_user);
                            });
                    });
            })
            ->with([
                'materi:id_materi,judul,bab',
                'materi.kelasTerkait:id_kelas,nama_kelas,tingkat',
                'mapel:id_mapel,kode_mapel,nama_mapel',
            ])
            ->withCount('soal')
            ->orderByDesc('created_at')
            ->orderByDesc('id_kuis')
            ->paginate(20);

        $kuis->getCollection()->transform(function (Kuis $item): array {
            return [
                ...$item->toArray(),
                'kode_mapel' => $item->mapel?->kode_mapel,
                'nama_mapel' => $item->mapel?->nama_mapel,
            ];
        });

        return response()->json($kuis);
    }

    /**
     * @return array<string, mixed>
     */
    private function materiPayload(Materi $materi): array
    {
        $payload = $materi->toArray();
        unset($payload['kelas']);

        $kelas = $materi->kelasTerkait;

        return [
            ...$payload,
            'id_kelas' => $kelas->pluck('id_kelas')->all(),
            'kelas' => $kelas->pluck('nama_kelas')->all(),
            'kode_mapel' => $materi->mapel?->kode_mapel,
            'nama_mapel' => $materi->mapel?->nama_mapel,
            'mata_pelajaran' => $materi->mapel?->nama_mapel,
            'pdf_url' => $materi->pdfUrl(),
        ];
    }

    public function mulaiKuis(Request $request, Kuis $kuis): JsonResponse
    {
        $user = $request->user();
        $this->ensureKuisIsAvailable($kuis, $user);

        if (! $kuis->alokasi_waktu || $kuis->alokasi_waktu < 1) {
            throw ValidationException::withMessages([
                'alokasi_waktu' => ['Alokasi waktu kuis belum diatur.'],
            ]);
        }

        if ($kuis->kategori === 'ulangan') {
            if ($kuis->waktu_mulai && now()->lt($kuis->waktu_mulai)) {
                throw ValidationException::withMessages([
                    'kuis' => ['Kuis belum dapat dikerjakan.'],
                ]);
            }

            if ($kuis->waktu_selesai && now()->gte($kuis->waktu_selesai)) {
                throw ValidationException::withMessages([
                    'kuis' => ['Waktu pengerjaan kuis sudah berakhir.'],
                ]);
            }
        }

        $sesi = DB::transaction(function () use ($kuis, $user): SesiKuis {
            $sesi = SesiKuis::query()
                ->where('id_kuis', $kuis->id_kuis)
                ->where('id_user', $user->id_user)
                ->whereNull('waktu_selesai')
                ->latest('id_sesi')
                ->lockForUpdate()
                ->first();

            if ($sesi) {
                return $sesi;
            }

            $percobaanTerakhir = SesiKuis::query()
                ->where('id_kuis', $kuis->id_kuis)
                ->where('id_user', $user->id_user)
                ->max('percobaan_ke');

            DraftJawaban::query()
                ->where('id_kuis', $kuis->id_kuis)
                ->where('id_user', $user->id_user)
                ->delete();

            return SesiKuis::create([
                'id_kuis' => $kuis->id_kuis,
                'id_user' => $user->id_user,
                'percobaan_ke' => ($percobaanTerakhir ?? 0) + 1,
                'waktu_mulai' => now(),
            ]);
        });

        $batasWaktu = $this->batasWaktu($kuis, $sesi);

        if (now()->greaterThanOrEqualTo($batasWaktu)) {
            throw ValidationException::withMessages([
                'kuis' => ['Waktu pengerjaan kuis sudah habis.'],
            ]);
        }

        return response()->json([
            'message' => 'Sesi kuis siap dikerjakan.',
            'data' => [
                'id_sesi' => $sesi->id_sesi,
                'percobaan_ke' => $sesi->percobaan_ke,
                'waktu_mulai' => $sesi->waktu_mulai,
                'batas_waktu' => $batasWaktu,
            ],
        ]);
    }

    public function detailKuis(Request $request, Kuis $kuis): JsonResponse
    {
        $user = $request->user();
        $this->ensureKuisIsAvailable($kuis, $user);

        $sesi = SesiKuis::query()
            ->where('id_kuis', $kuis->id_kuis)
            ->where('id_user', $user->id_user)
            ->whereNull('waktu_selesai')
            ->latest('id_sesi')
            ->firstOrFail();

        $batasWaktu = $this->batasWaktu($kuis, $sesi);

        if (now()->greaterThanOrEqualTo($batasWaktu)) {
            throw ValidationException::withMessages([
                'kuis' => ['Waktu pengerjaan kuis sudah habis.'],
            ]);
        }

        $soal = $kuis->soal()
            ->select([
                'id_soal',
                'id_kuis',
                'pertanyaan',
                'opsi_a',
                'opsi_b',
                'opsi_c',
                'opsi_d',
                'opsi_e',
                'tipe',
                'gambar',
            ])
            ->orderBy('id_soal')
            ->get();

        $draftJawaban = DraftJawaban::query()
            ->where('id_kuis', $kuis->id_kuis)
            ->where('id_user', $user->id_user)
            ->get(['id_soal', 'jawaban_dipilih', 'jawaban_teks'])
            ->keyBy('id_soal');
        $soal->each(function (Soal $item): void {
            $item->setAttribute(
                'gambar_url',
                $item->gambar && Storage::disk('public')->exists($item->gambar)
                    ? Storage::disk('public')->url($item->gambar)
                    : null,
            );
        });

        return response()->json([
            'data' => [
                'id_kuis' => $kuis->id_kuis,
                'judul' => $kuis->judul,
                'alokasi_waktu' => $kuis->alokasi_waktu,
                'sesi' => $sesi,
                'batas_waktu' => $batasWaktu,
                'soal' => $soal,
                'draft_jawaban' => $draftJawaban,
            ],
        ]);
    }

    public function simpanJawaban(Request $request, Kuis $kuis): JsonResponse
    {
        $validated = $request->validate([
            'id_soal' => ['required', 'string'],
            'jawaban' => ['nullable', 'in:A,B,C,D,E'],
            'jawaban_teks' => ['nullable', 'string', 'max:10000'],
        ]);
        $user = $request->user();
        $this->ensureKuisIsAvailable($kuis, $user);

        $sesi = SesiKuis::query()
            ->where('id_kuis', $kuis->id_kuis)
            ->where('id_user', $user->id_user)
            ->whereNull('waktu_selesai')
            ->latest('id_sesi')
            ->first();

        if (! $sesi) {
            return response()->json([
                'message' => 'Sesi kuis tidak ditemukan.',
            ], 404);
        }

        if (now()->greaterThanOrEqualTo($this->batasWaktu($kuis, $sesi))) {
            throw ValidationException::withMessages([
                'kuis' => ['Waktu pengerjaan sudah habis.'],
            ]);
        }

        $soal = Soal::query()
            ->where('id_soal', $validated['id_soal'])
            ->where('id_kuis', $kuis->id_kuis)
            ->first();

        if (! $soal) {
            return response()->json([
                'message' => 'Soal tidak ditemukan dalam kuis ini.',
            ], 404);
        }

        if ($soal->tipe === 'essay' && $request->filled('jawaban')) {
            throw ValidationException::withMessages([
                'jawaban' => ['Soal essay hanya menerima jawaban berupa teks.'],
            ]);
        }

        if ($soal->tipe !== 'essay' && $request->filled('jawaban_teks')) {
            throw ValidationException::withMessages([
                'jawaban_teks' => ['Jawaban teks hanya dapat dikirim untuk soal essay.'],
            ]);
        }

        $draft = DraftJawaban::updateOrCreate(
            [
                'id_kuis' => $kuis->id_kuis,
                'id_user' => $user->id_user,
                'id_soal' => $soal->id_soal,
            ],
            [
                'jawaban_dipilih' => $soal->tipe === 'essay' ? null : ($validated['jawaban'] ?? null),
                'jawaban_teks' => $soal->tipe === 'essay' ? ($validated['jawaban_teks'] ?? null) : null,
                'updated_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Jawaban tersimpan.',
            'data' => [
                'id_draft' => $draft->id_draft,
                'id_soal' => $draft->id_soal,
                'jawaban_dipilih' => $draft->jawaban_dipilih,
                'jawaban_teks' => $draft->jawaban_teks,
            ],
        ]);
    }

    public function submitKuis(Request $request, Kuis $kuis): JsonResponse
    {
        $user = $request->user();
        $this->ensureKuisIsAvailable($kuis, $user);

        $sesi = $this->kuisSubmissionService->sesiAktif($kuis->id_kuis, $user->id_user);
        if (! $sesi) {
            return response()->json([
                'message' => 'Pengerjaan kuis ini sudah selesai atau belum dimulai.',
            ], 409);
        }

        $validated = $request->validate([
            'jawaban_teks' => ['sometimes', 'array'],
            'jawaban_teks.*' => ['nullable', 'string', 'max:10000'],
        ]);
        $jawabanEssay = $validated['jawaban_teks'] ?? [];

        if ($jawabanEssay !== []) {
            $idSoalEssay = $kuis->soal()
                ->where('tipe', 'essay')
                ->pluck('id_soal')
                ->all();

            if (array_diff(array_keys($jawabanEssay), $idSoalEssay) !== []) {
                throw ValidationException::withMessages([
                    'jawaban_teks' => ['Jawaban teks hanya boleh dikirim untuk soal essay dalam kuis ini.'],
                ]);
            }

            foreach ($jawabanEssay as $idSoal => $jawabanTeks) {
                DB::table('tr_draft_jawaban')->updateOrInsert(
                    [
                        'id_kuis' => $kuis->id_kuis,
                        'id_user' => $user->id_user,
                        'id_soal' => $idSoal,
                    ],
                    [
                        'jawaban_dipilih' => null,
                        'jawaban_teks' => $jawabanTeks,
                        'updated_at' => now(),
                    ],
                );
            }
        }

        $hasil = $this->kuisSubmissionService->submit($sesi);

        if (! $hasil) {
            return response()->json([
                'message' => 'Pengerjaan kuis ini sudah selesai atau belum dimulai.',
            ], 409);
        }

        if ($hasil->nilai !== null) {
            $hasil->update([
                'status_validasi' => $kuis->kkm !== null && (float) $hasil->nilai >= (float) $kuis->kkm
                    ? 'sudah divalidasi'
                    : 'belum divalidasi',
                'id_validator' => null,
            ]);
        }

        return response()->json([
            'message' => 'Kuis berhasil dikumpulkan.',
            'data' => $hasil->fresh(),
        ], 201);
    }

    public function nilai(Request $request): JsonResponse
    {
        Mengerjakan::query()
            ->where('id_user', $request->user()->id_user)
            ->where('status_pengerjaan', 'final')
            ->where(function (Builder $query): void {
                $query->whereNull('status_validasi')
                    ->orWhere('status_validasi', '!=', 'sudah divalidasi');
            })
            ->whereNotNull('nilai')
            ->whereHas('kuis', function (Builder $query): void {
                $query->whereNotNull('kkm')
                    ->whereColumn('tm_kuis.kkm', '<=', 'tr_mengerjakan.nilai');
            })
            ->update([
                'status_validasi' => 'sudah divalidasi',
                'id_validator' => null,
            ]);

        $nilai = Mengerjakan::query()
            ->with([
                'kuis:id_kuis,judul,kategori,kkm',
                'remedialSiswa' => fn ($query) => $query
                    ->with('kuisRemedial:id_kuis,judul,deskripsi,alokasi_waktu,kkm,status_publikasi,is_aktif')
                    ->orderByDesc('tanggal_ditugaskan'),
            ])
            ->where('id_user', $request->user()->id_user)
            ->where('status_pengerjaan', 'final')
            ->orderByDesc('tanggal')
            ->orderByDesc('id_mengerjakan')
            ->paginate(20);

        $hasilPadaHalaman = $nilai->getCollection();
        if ($hasilPadaHalaman->isNotEmpty()) {
            $sesiKuis = SesiKuis::query()
                ->where('id_user', $request->user()->id_user)
                ->where(function ($query) use ($hasilPadaHalaman): void {
                    foreach ($hasilPadaHalaman as $hasil) {
                        $query->orWhere(function ($query) use ($hasil): void {
                            $query->where('id_kuis', $hasil->id_kuis)
                                ->where('percobaan_ke', $hasil->percobaan_ke);
                        });
                    }
                })
                ->get(['id_kuis', 'percobaan_ke', 'waktu_mulai', 'waktu_selesai'])
                ->keyBy(fn (SesiKuis $sesi): string => $sesi->id_kuis.'|'.$sesi->percobaan_ke);

            $hasilPadaHalaman->each(function (Mengerjakan $hasil) use ($sesiKuis): void {
                $sesi = $sesiKuis->get($hasil->id_kuis.'|'.$hasil->percobaan_ke);
                $durasi = $sesi?->waktu_mulai && $sesi->waktu_selesai
                    ? max(0, $sesi->waktu_selesai->getTimestamp() - $sesi->waktu_mulai->getTimestamp())
                    : null;

                $hasil->setAttribute('durasi_detik', $durasi);
            });
        }

        return response()->json($nilai);
    }

    public function evaluasi(Request $request, Mengerjakan $mengerjakan): JsonResponse
    {
        abort_unless(
            $mengerjakan->id_user === $request->user()->id_user
                && $mengerjakan->status_pengerjaan === 'final',
            404,
        );

        $kuis = $mengerjakan->kuis;
        abort_unless($kuis, 404);

        $soal = $kuis->soal()->orderBy('id_soal')->get();
        $tampilJawaban = $kuis->tampil_jawaban ?? 'setelah_submit';
        $tampilEvaluasi = match ($tampilJawaban) {
            'tidak' => false,
            'setelah_kkm' => $mengerjakan->nilai !== null
                && $kuis->kkm !== null
                && (float) $mengerjakan->nilai >= (float) $kuis->kkm,
            default => true,
        };

        if (! $tampilEvaluasi) {
            return response()->json([
                'data' => [
                    'tampil_evaluasi' => false,
                    'jawaban_tersedia' => false,
                    'soal' => [],
                ],
            ]);
        }

        $percobaanTerakhir = SesiKuis::query()
            ->where('id_kuis', $kuis->id_kuis)
            ->where('id_user', $mengerjakan->id_user)
            ->max('percobaan_ke');
        $draftJawaban = DraftJawaban::query()
            ->where('id_kuis', $kuis->id_kuis)
            ->where('id_user', $mengerjakan->id_user)
            ->get()
            ->keyBy('id_soal');
        $nilaiEssay = NilaiEssay::query()
            ->where('id_mengerjakan', $mengerjakan->id_mengerjakan)
            ->get()
            ->keyBy('id_soal');
        $jawabanTersedia = (int) $percobaanTerakhir === (int) $mengerjakan->percobaan_ke;

        if (! $jawabanTersedia) {
            return response()->json([
                'data' => [
                    'tampil_evaluasi' => true,
                    'jawaban_tersedia' => false,
                    'jumlah_soal' => $soal->count(),
                    'soal' => [],
                ],
            ]);
        }

        $jumlahBenar = 0;
        $jumlahSalah = 0;
        $soalEvaluasi = $soal->map(function (Soal $item) use (
            $draftJawaban,
            $nilaiEssay,
            &$jumlahBenar,
            &$jumlahSalah
        ): array {
            $draft = $draftJawaban->get($item->id_soal);
            $nilaiEssayItem = $nilaiEssay->get($item->id_soal);
            $jawabanDipilih = $draft?->jawaban_dipilih;
            $benar = $item->tipe !== 'essay'
                && $jawabanDipilih !== null
                && strtoupper($jawabanDipilih) === strtoupper((string) $item->jawaban);

            if ($item->tipe !== 'essay') {
                $benar ? $jumlahBenar++ : $jumlahSalah++;
            }

            return [
                'pertanyaan' => $item->pertanyaan,
                'tipe_soal' => $item->tipe,
                'opsi_a' => $item->opsi_a,
                'opsi_b' => $item->opsi_b,
                'opsi_c' => $item->opsi_c,
                'opsi_d' => $item->opsi_d,
                'opsi_e' => $item->opsi_e,
                'jawaban_benar' => $item->tipe === 'essay' ? null : $item->jawaban,
                'jawaban_dipilih' => $jawabanDipilih,
                'jawaban_teks' => $nilaiEssayItem?->jawaban_teks ?? $draft?->jawaban_teks,
                'bobot' => $item->bobot,
                'nilai_essay' => $nilaiEssayItem?->nilai,
                'catatan_guru' => $nilaiEssayItem?->catatan_guru,
                'gambar_url' => $item->gambar && Storage::disk('public')->exists($item->gambar)
                    ? Storage::disk('public')->url($item->gambar)
                    : null,
            ];
        });

        return response()->json([
            'data' => [
                'tampil_evaluasi' => true,
                'jawaban_tersedia' => true,
                'jumlah_benar' => $jumlahBenar,
                'jumlah_salah' => $jumlahSalah,
                'jumlah_soal' => $soal->count(),
                'soal' => $soalEvaluasi,
            ],
        ]);
    }

    private function ensureMateriAccessible(Materi $materi, User $siswa): void
    {
        abort_unless(Schema::hasTable('tp_materi_kelas'), 503, 'Relasi kelas materi belum tersedia.');

        $idKelas = Kelas::kelasAktifSiswa($siswa);
        abort_unless(
            $materi->is_aktif
                && $idKelas !== null
                && $materi->kelasTerkait()->where('tm_kelas.id_kelas', $idKelas)->exists(),
            404,
        );
    }

    public function remedial(Request $request): JsonResponse
    {
        $tugas = RemedialSiswa::query()
            ->with([
                'kuisRemedial:id_kuis,judul,deskripsi,alokasi_waktu,kkm,status_publikasi,is_aktif',
                'mengerjakanAsal.kuis:id_kuis,judul,kategori,kkm',
            ])
            ->whereHas('mengerjakanAsal', function (Builder $query) use ($request): void {
                $query->where('id_user', $request->user()->id_user);
            })
            ->orderByDesc('tanggal_ditugaskan')
            ->paginate(20);

        return response()->json($tugas);
    }

    private function ensureKuisIsAvailable(Kuis $kuis, User $user): void
    {
        abort_unless($kuis->status_publikasi === 'terbit' && $kuis->is_aktif, 404);

        if (strtolower(trim($kuis->kategori ?? '')) === 'post-test') {
            $materiBelumDibaca = $this->materiProgressService->findMateriBelumDibacaUntukPostTest(
                $kuis,
                $user->id_user
            );

            if ($materiBelumDibaca) {
                throw ValidationException::withMessages([
                    'kuis' => ['Buka materi "'.$materiBelumDibaca->judul.'" terlebih dahulu.'],
                ]);
            }
        }

        if ($kuis->kategori !== 'remedial') {
            if (Schema::hasTable('tp_kuis_kelas') && Schema::hasTable('tp_anggota_kelas')) {
                $idKelas = Kelas::kelasAktifSiswa($user);
                if ($idKelas) {
                    $ditugaskanKeKelas = $kuis->kelas()
                        ->where('tp_kuis_kelas.id_kelas', $idKelas)
                        ->exists();

                    if (! $ditugaskanKeKelas && ! $kuis->kelas()->exists()
                        && Schema::hasTable('tp_materi_kuis')
                        && Schema::hasTable('tp_materi_kelas')) {
                        $ditugaskanKeKelas = $kuis->materi()
                            ->whereHas('kelasTerkait', fn (Builder $kelas) => $kelas
                                ->where('tp_materi_kelas.id_kelas', $idKelas))
                            ->exists();
                    }

                    abort_unless($ditugaskanKeKelas, 403, 'Kuis ini tidak ditugaskan untuk kelas Anda.');
                } elseif ($kuis->kelas()->exists()) {
                    abort(403, 'Kuis ini tidak ditugaskan untuk kelas Anda.');
                }
            }

            return;
        }

        $hasAssignment = RemedialSiswa::query()
            ->where('id_kuis_remedial', $kuis->id_kuis)
            ->where('status', 'ditugaskan')
            ->whereHas('mengerjakanAsal', fn (Builder $query) => $query->where('id_user', $user->id_user))
            ->exists();

        abort_unless($hasAssignment, 403, 'Kamu tidak memiliki tugas remedial untuk kuis ini.');
    }

    private function batasWaktu(Kuis $kuis, SesiKuis $sesi): Carbon
    {
        $batasWaktu = $sesi->waktu_mulai->copy()->addMinutes($kuis->alokasi_waktu);

        if (
            $kuis->kategori === 'ulangan' &&
            $kuis->waktu_selesai &&
            $kuis->waktu_selesai->lessThan($batasWaktu)
        ) {
            return $kuis->waktu_selesai->copy();
        }

        return $batasWaktu;
    }
}
