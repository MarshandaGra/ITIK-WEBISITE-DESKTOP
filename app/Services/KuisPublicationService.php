<?php

namespace App\Services;

use App\Models\Kuis;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class KuisPublicationService
{
    public function __construct(
        private KuisBobotService $kuisBobot,
        private KuisPenilaianService $kuisPenilaian
    ) {}

    /**
     * @return array<string, list<string>> Validation errors, or an empty array after publishing.
     */
    public function publish(Kuis $kuis, User $publisher): array
    {
        return DB::transaction(function () use ($kuis, $publisher): array {
            $kuis = Kuis::query()
                ->whereKey($kuis->getKey())
                ->lockForUpdate()
                ->with('soal')
                ->firstOrFail();

            $this->pastikanTidakAdaPenilaianTertunda($kuis);

            if ($kuis->status_publikasi !== 'draft') {
                return ['kuis' => ['Kuis ini sudah terbit dan tidak dapat dipublikasikan ulang.']];
            }

            if (! $kuis->is_aktif) {
                return ['kuis' => ['Kuis yang sudah diarsipkan tidak dapat dipublikasikan.']];
            }

            $errors = $this->validasiKuisUntukPublikasi($kuis);

            if ($errors !== []) {
                return ['publish' => $errors];
            }

            $kuis->update([
                'status_publikasi' => 'terbit',
                'id_publisher' => $publisher->id_user,
            ]);

            return [];
        });
    }

    /**
     * @return array<string, list<string>> Validation errors, or an empty array after withdrawing.
     */
    public function unpublish(Kuis $kuis): array
    {
        return DB::transaction(function () use ($kuis): array {
            $kuis = Kuis::query()
                ->whereKey($kuis->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($kuis->status_publikasi !== 'terbit') {
                return ['kuis' => ['Kuis belum diterbitkan.']];
            }

            $kuis->update([
                'status_publikasi' => 'draft',
                'id_publisher' => null,
            ]);

            return [];
        });
    }

    private function pastikanTidakAdaPenilaianTertunda(Kuis $kuis): void
    {
        if ($this->kuisPenilaian->adaPenilaianTertunda($kuis->id_kuis)) {
            throw ValidationException::withMessages([
                'kuis' => 'Kuis tidak dapat diubah selama masih ada jawaban yang menunggu penilaian.',
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function validasiKuisUntukPublikasi(Kuis $kuis): array
    {
        $errors = [];

        if (empty($kuis->judul)) {
            $errors[] = 'Judul kuis wajib diisi.';
        }

        if (empty($kuis->kategori)) {
            $errors[] = 'Kategori kuis wajib diisi.';
        }

        if (empty($kuis->alokasi_waktu) || $kuis->alokasi_waktu <= 0) {
            $errors[] = 'Alokasi waktu kuis wajib diisi dan harus lebih dari 0 menit.';
        }

        if ($kuis->kkm === null || $kuis->kkm < 0 || $kuis->kkm > 100) {
            $errors[] = 'KKM wajib diisi dengan nilai antara 0 sampai 100.';
        }

        if ($kuis->kategori === 'ulangan') {
            if (empty($kuis->waktu_mulai)) {
                $errors[] = 'Waktu mulai wajib diisi untuk kategori ulangan.';
            }

            if (empty($kuis->waktu_selesai)) {
                $errors[] = 'Waktu selesai wajib diisi untuk kategori ulangan.';
            }

            if ($kuis->waktu_mulai && $kuis->waktu_selesai && $kuis->waktu_selesai <= $kuis->waktu_mulai) {
                $errors[] = 'Waktu selesai harus lebih besar dari waktu mulai.';
            }
        }

        if ($kuis->soal->isEmpty()) {
            $errors[] = 'Kuis belum memiliki soal. Tambahkan minimal 1 soal.';
        }

        $totalBobot = 0.0;

        foreach ($kuis->soal as $index => $soal) {
            $nomor = $index + 1;

            if (empty(trim((string) $soal->pertanyaan))) {
                $errors[] = "Soal nomor {$nomor}: pertanyaan wajib diisi.";
            }

            if ($soal->tipe === 'essay') {
                if (in_array(strtolower(trim((string) $kuis->kategori)), ['pre-test', 'post-test'], true)) {
                    $errors[] = "Soal nomor {$nomor}: essay tidak diperbolehkan untuk pre-test atau post-test.";
                }
            } else {
                foreach (['a', 'b', 'c', 'd'] as $opsiWajib) {
                    if (empty(trim($soal->{'opsi_'.$opsiWajib} ?? ''))) {
                        $label = strtoupper($opsiWajib);
                        $errors[] = "Soal nomor {$nomor}: opsi {$label} wajib diisi.";
                    }
                }

                if (empty($soal->jawaban)) {
                    $errors[] = "Soal nomor {$nomor}: jawaban benar wajib ditentukan.";
                } else {
                    $jawaban = strtoupper($soal->jawaban);

                    if (! in_array($jawaban, ['A', 'B', 'C', 'D', 'E'], true)) {
                        $errors[] = "Soal nomor {$nomor}: jawaban harus A, B, C, D, atau E.";
                    } else {
                        $opsiJawaban = 'opsi_'.strtolower($jawaban);

                        if (empty(trim($soal->$opsiJawaban ?? ''))) {
                            $errors[] = "Soal nomor {$nomor}: jawaban {$jawaban} dipilih tetapi opsi {$jawaban} kosong.";
                        }
                    }
                }
            }

            if ($soal->bobot === null || $soal->bobot <= 0) {
                $errors[] = "Soal nomor {$nomor}: bobot harus lebih dari 0.";
            } else {
                $totalBobot += (float) $soal->bobot;
            }
        }

        if ($kuis->soal->isNotEmpty()) {
            $this->kuisBobot->seimbangkan($kuis);
            $totalBobot = (float) $kuis->soal()->sum('bobot');
        }

        if ($kuis->soal->isNotEmpty() && round($totalBobot, 2) != 100) {
            $errors[] = 'Total bobot semua soal harus tepat 100. Total saat ini: '
                .number_format($totalBobot, 2).'.';
        }

        return $errors;
    }
}
