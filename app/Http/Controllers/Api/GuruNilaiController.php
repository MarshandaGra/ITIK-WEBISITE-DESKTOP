<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Mengerjakan;
use App\Models\Soal;
use App\Services\KuisEssayGradingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GuruNilaiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Mengerjakan::query()
            ->where('status_pengerjaan', 'final')
            ->where(function ($query): void {
                $query->whereNull('status_validasi')
                    ->orWhere('status_validasi', '!=', 'sudah divalidasi');
            })
            ->whereNotNull('nilai')
            ->whereDoesntHave('nilaiEssay', fn ($query) => $query->whereNull('nilai'))
            ->whereHas('kuis', function ($query): void {
                $query->whereNotNull('kkm')
                    ->whereColumn('tm_kuis.kkm', '<=', 'tr_mengerjakan.nilai');
            })
            ->update([
                'status_validasi' => 'sudah divalidasi',
                'id_validator' => null,
            ]);

        $query = Mengerjakan::query()
            ->dikelolaOlehGuru($request->user())
            ->with(['kuis:id_kuis,judul,kategori,kkm', 'siswa:id_user,nama_lengkap,nomor_induk,kelas', 'validator:id_user,nama_lengkap'])
            ->where('status_pengerjaan', 'final')
            ->orderBy('status_validasi')
            ->orderByDesc('tanggal');

        if ($request->filled('status_validasi')) {
            $validated = $request->validate([
                'status_validasi' => ['string', 'in:belum divalidasi,sudah divalidasi'],
            ]);
            $query->where('status_validasi', $validated['status_validasi']);
        }

        $nilai = $query->paginate(20);
        $hasilPadaHalaman = $nilai->getCollection();

        if ($hasilPadaHalaman->isNotEmpty()) {
            $sesiKuis = SesiKuis::query()
                ->where(function ($query) use ($hasilPadaHalaman): void {
                    foreach ($hasilPadaHalaman as $hasil) {
                        $query->orWhere(function ($query) use ($hasil): void {
                            $query->where('id_kuis', $hasil->id_kuis)
                                ->where('id_user', $hasil->id_user)
                                ->where('percobaan_ke', $hasil->percobaan_ke);
                        });
                    }
                })
                ->get(['id_kuis', 'id_user', 'percobaan_ke', 'waktu_mulai', 'waktu_selesai'])
                ->keyBy(fn (SesiKuis $sesi): string => implode('|', [
                    $sesi->id_kuis,
                    $sesi->id_user,
                    $sesi->percobaan_ke,
                ]));

            $hasilPadaHalaman->each(function (Mengerjakan $hasil) use ($sesiKuis): void {
                $key = implode('|', [
                    $hasil->id_kuis,
                    $hasil->id_user,
                    $hasil->percobaan_ke,
                ]);
                $sesi = $sesiKuis->get($key);
                $durasi = $sesi?->waktu_mulai && $sesi->waktu_selesai
                    ? max(
                        0,
                        $sesi->waktu_selesai->getTimestamp()
                            - $sesi->waktu_mulai->getTimestamp()
                    )
                    : null;

                $hasil->setAttribute('durasi_detik', $durasi);
            });
        }

        return response()->json($nilai);
    }

    public function show(Request $request, Mengerjakan $mengerjakan): JsonResponse
    {
        abort_unless($mengerjakan->dikelolaOleh($request->user()), 403);

        return response()->json([
            'data' => $mengerjakan->load([
                'siswa:id_user,nama_lengkap,nomor_induk,kelas',
                'kuis:id_kuis,judul,kategori,kkm',
                'validator:id_user,nama_lengkap',
                'jawabanSiswa.soal',
                'nilaiEssay.soal',
                'nilaiEssay.penilai:id_user,nama_lengkap',
            ]),
        ]);
    }

    public function nilaiEssay(
        Request $request,
        Mengerjakan $mengerjakan,
        Soal $soal,
        KuisEssayGradingService $penilaian
    ): JsonResponse {
        $hasil = $penilaian->nilaiEssay($mengerjakan, $soal, $request->user(), $request->all());

        return response()->json([
            'message' => 'Penilaian essay berhasil disimpan.',
            'data' => $hasil->load('validator:id_user,nama_lengkap'),
        ]);
    }

    public function nilaiEsai(Request $request, Mengerjakan $mengerjakan): JsonResponse
    {
        abort_unless($mengerjakan->dikelolaOleh($request->user()), 403);

        if ($mengerjakan->status_pengerjaan !== 'final') {
            abort(409, 'Pengerjaan ini belum final.');
        }

        if ($mengerjakan->status_validasi !== 'belum divalidasi') {
            abort(409, 'Nilai ini tidak menunggu validasi.');
        }

        $validated = $request->validate([
            'jawaban_esai' => ['required', 'array', 'min:1'],
            'jawaban_esai.*.id_soal' => ['required', 'string', 'distinct'],
            'jawaban_esai.*.nilai' => ['required', 'numeric', 'min:0'],
            'jawaban_esai.*.catatan_guru' => ['nullable', 'string'],
        ]);

        $mengerjakan->loadMissing(['kuis.soal', 'jawabanSiswa', 'nilaiEssay']);
        $soal = $mengerjakan->kuis->soal;
        $soalEsai = $soal->where('tipe_soal', 'esai')->keyBy('id_soal');

        if ($soalEsai->isEmpty()) {
            throw ValidationException::withMessages([
                'jawaban_esai' => ['Kuis ini tidak memiliki soal esai untuk dinilai.'],
            ]);
        }

        $nilaiEsai = collect($validated['jawaban_esai'])->keyBy('id_soal');
        if ($nilaiEsai->keys()->sort()->values()->all() !== $soalEsai->keys()->sort()->values()->all()) {
            throw ValidationException::withMessages([
                'jawaban_esai' => ['Nilai harus diberikan untuk seluruh soal esai pada kuis ini.'],
            ]);
        }

        $jawabanSiswa = $mengerjakan->jawabanSiswa->keyBy('id_soal');
        $nilaiEssay = $mengerjakan->nilaiEssay->keyBy('id_soal');
        foreach ($soalEsai as $idSoal => $item) {
            if (! $nilaiEssay->has($idSoal)) {
                throw ValidationException::withMessages([
                    'jawaban_esai' => ['Jawaban siswa untuk soal esai tidak ditemukan.'],
                ]);
            }

            if ((float) $nilaiEsai->get($idSoal)['nilai'] > (float) $item->bobot) {
                throw ValidationException::withMessages([
                    'jawaban_esai' => ["Nilai soal {$idSoal} tidak boleh melebihi bobot soal."],
                ]);
            }
        }

        $hasil = DB::transaction(function () use ($mengerjakan, $soal, $jawabanSiswa, $nilaiEssay, $nilaiEsai, $request): Mengerjakan {
            $bobotBenar = 0.0;

            foreach ($soal as $item) {
                if ($item->tipe_soal === 'esai') {
                    $nilaiJawaban = $nilaiEssay->get($item->id_soal);
                    $nilai = (float) $nilaiEsai->get($item->id_soal)['nilai'];
                    $nilaiJawaban->update([
                        'nilai' => $nilai,
                        'catatan_guru' => $nilaiEsai->get($item->id_soal)['catatan_guru'] ?? null,
                        'id_penilai' => $request->user()->id_user,
                        'dinilai_at' => now(),
                    ]);
                    $bobotBenar += $nilai;

                    continue;
                }

                $jawaban = $jawabanSiswa->get($item->id_soal)?->jawaban_dipilih;
                if ($jawaban && strtoupper($jawaban) === strtoupper((string) $item->jawaban)) {
                    $bobotBenar += (float) $item->bobot;
                }
            }

            $totalBobot = (float) $soal->sum('bobot');
            $nilaiAkhir = $totalBobot > 0
                ? round(($bobotBenar / $totalBobot) * 100, 2)
                : 0;
            $lulusOtomatis = $mengerjakan->kuis->kkm !== null
                && $nilaiAkhir >= (float) $mengerjakan->kuis->kkm;

            $mengerjakan->update([
                'nilai' => $nilaiAkhir,
                'status_validasi' => $lulusOtomatis ? 'sudah divalidasi' : 'belum divalidasi',
                'id_validator' => null,
            ]);

            return $mengerjakan->fresh();
        });

        return response()->json([
            'message' => 'Nilai soal esai berhasil disimpan.',
            'data' => $hasil->load([
                'kuis',
                'jawabanSiswa.soal',
                'nilaiEssay.soal',
                'nilaiEssay.penilai',
            ]),
        ]);
    }

    public function nilaiEssay(
        Request $request,
        Mengerjakan $mengerjakan,
        Soal $soal,
        KuisEssayGradingService $penilaian
    ): JsonResponse {
        $hasil = $penilaian->nilaiEssay($mengerjakan, $soal, $request->user(), $request->all());

        return response()->json([
            'message' => 'Penilaian essay berhasil disimpan.',
            'data' => $hasil->load('validator:id_user,nama_lengkap'),
        ]);
    }

    public function validasi(Request $request, Mengerjakan $mengerjakan): JsonResponse
    {
        abort_unless($mengerjakan->dikelolaOleh($request->user()), 403);

        if ($mengerjakan->status_pengerjaan !== 'final') {
            abort(409, 'Pengerjaan ini belum final.');
        }

        if ($mengerjakan->status_validasi !== 'belum divalidasi') {
            abort(409, 'Nilai ini tidak menunggu validasi.');
        }

        $adaEsaiBelumDinilai = NilaiEssay::query()
            ->where('id_mengerjakan', $mengerjakan->id_mengerjakan)
            ->whereNull('nilai')
            ->exists();

        abort_if($adaEsaiBelumDinilai, 409, 'Nilai seluruh soal esai harus diisi sebelum validasi.');

        $mengerjakan->loadMissing('kuis:id_kuis,kkm');
        if (
            $mengerjakan->nilai !== null
            && $mengerjakan->kuis?->kkm !== null
            && (float) $mengerjakan->nilai >= (float) $mengerjakan->kuis->kkm
        ) {
            abort(409, 'Nilai sudah mencapai KKM dan otomatis dinyatakan lulus.');
        }

        $mengerjakan->update([
            'status_validasi' => 'sudah divalidasi',
            'id_validator' => $request->user()->id_user,
        ]);

        return response()->json([
            'message' => 'Nilai siswa berhasil divalidasi.',
            'data' => $mengerjakan->fresh()->load('validator:id_user,nama_lengkap'),
        ]);
    }
}
