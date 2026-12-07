<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DraftJawaban;
use App\Models\Mengerjakan;
use App\Models\NilaiEssay;
use App\Models\SesiKuis;
use App\Models\Soal;
use App\Services\KuisEssayGradingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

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
            ->with(['kuis:id_kuis,judul,kategori,kkm,id_user', 'siswa:id_user,nama_lengkap,nomor_induk,kelas', 'validator:id_user,nama_lengkap', 'remedialSiswa'])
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

            $hasilPadaHalaman->each(function (Mengerjakan $hasil) use ($sesiKuis, $request): void {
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
                $hasil->setAttribute(
                    'boleh_menilai_essay',
                    $hasil->status_pengerjaan === 'final'
                        && $hasil->status_validasi === 'menunggu penilaian'
                        && $hasil->kuis?->id_user === $request->user()->id_user
                );
            });
        }

        return response()->json($nilai);
    }

    public function show(Request $request, Mengerjakan $mengerjakan): JsonResponse
    {
        abort_unless($mengerjakan->dikelolaOleh($request->user()), 403);

        $mengerjakan->load([
            'siswa:id_user,nama_lengkap,nomor_induk,kelas',
            'kuis:id_kuis,judul,kategori,kkm,id_user',
            'validator:id_user,nama_lengkap',
        ]);
        $soal = $mengerjakan->kuis->soal()->orderBy('id_soal')->get();
        $draftJawaban = DraftJawaban::query()
            ->where('id_kuis', $mengerjakan->id_kuis)
            ->where('id_user', $mengerjakan->id_user)
            ->get()
            ->keyBy('id_soal');
        $nilaiEssay = NilaiEssay::query()
            ->where('id_mengerjakan', $mengerjakan->id_mengerjakan)
            ->get()
            ->keyBy('id_soal');
        $evaluasiSoal = $soal->map(function (Soal $item) use ($draftJawaban, $nilaiEssay): array {
            $penilaian = $nilaiEssay->get($item->id_soal);
            $gambar = $item->gambar;

            return [
                'id_soal' => $item->id_soal,
                'tipe_soal' => $item->tipe,
                'pertanyaan' => $item->pertanyaan,
                'opsi_a' => $item->opsi_a,
                'opsi_b' => $item->opsi_b,
                'opsi_c' => $item->opsi_c,
                'opsi_d' => $item->opsi_d,
                'opsi_e' => $item->opsi_e,
                'jawaban_benar' => $item->tipe === 'essay' ? null : $item->jawaban,
                'jawaban_dipilih' => $draftJawaban->get($item->id_soal)?->jawaban_dipilih,
                'jawaban_teks' => $penilaian?->jawaban_teks,
                'bobot' => $item->bobot,
                'nilai_essay' => $penilaian?->nilai,
                'catatan_guru' => $penilaian?->catatan_guru,
                'penilaian_essay_tersedia' => $penilaian !== null,
                'gambar_url' => $gambar && Storage::disk('public')->exists($gambar)
                    ? Storage::disk('public')->url($gambar)
                    : null,
            ];
        });

        return response()->json([
            'data' => $mengerjakan,
            'evaluasi_soal' => $evaluasiSoal,
            'boleh_menilai_essay' => $mengerjakan->status_pengerjaan === 'final'
                && $mengerjakan->status_validasi === 'menunggu penilaian'
                && $mengerjakan->kuis->id_user === $request->user()->id_user
                && $soal->contains('tipe', 'essay'),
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
