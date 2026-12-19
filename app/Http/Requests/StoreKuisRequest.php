<?php

namespace App\Http\Requests;

use App\Models\Pengajaran;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreKuisRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->role === 'guru';
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = $this->user();
        $mapelIds = $user instanceof User
            ? Pengajaran::mapelUntukGuru($user)->all()
            : [];

        return [
            'judul' => ['required', 'string', 'max:150'],
            'deskripsi' => ['nullable', 'string'],
            'kategori' => ['required', Rule::in(['post-test', 'pre-test', 'kuis harian', 'ulangan', 'remedial'])],
            'id_mapel' => [
                'required',
                'string',
                Rule::exists('tm_mapel', 'id_mapel')->where(function (Builder $query) use ($mapelIds): void {
                    $query->where('is_aktif', true)
                        ->whereIn('id_mapel', $mapelIds);
                }),
            ],
            'kelas' => ['required', 'array', 'min:1'],
            'kelas.*' => ['required', 'string', 'distinct'],
            'tingkat_kesulitan' => ['required', Rule::in(['mudah', 'sedang', 'sulit'])],
            'alokasi_waktu' => ['nullable', 'integer', 'min:1', 'max:300'],
            'kkm' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'waktu_mulai' => ['nullable', 'date'],
            'waktu_selesai' => ['nullable', 'date'],
            'materi' => ['nullable', 'array'],
            'materi.*' => ['string', 'exists:tm_materi,id_materi'],
            'id_kuis_asal' => ['nullable', 'string', 'exists:tm_kuis,id_kuis'],
            'soal' => ['prohibited'],
            'tampil_jawaban' => ['nullable', Rule::in(['tidak', 'setelah_submit', 'setelah_kkm'])],
            'izinkan_perulangan' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'judul.required' => 'Judul kuis wajib diisi.',
            'judul.max' => 'Judul kuis tidak boleh lebih dari 150 karakter.',
            'kategori.required' => 'Kategori kuis wajib dipilih.',
            'kategori.in' => 'Kategori kuis tidak valid. Pilih salah satu dari: post-test, pre-test, kuis harian, ulangan, atau remedial.',
            'id_mapel.required' => 'Mata pelajaran wajib dipilih.',
            'id_mapel.exists' => 'Mata pelajaran tidak tersedia atau di luar penugasan Anda.',
            'kelas.required' => 'Pilih minimal satu kelas untuk kuis ini.',
            'kelas.min' => 'Pilih minimal satu kelas untuk kuis ini.',
            'tingkat_kesulitan.required' => 'Tingkat kesulitan wajib dipilih.',
            'tingkat_kesulitan.in' => 'Tingkat kesulitan tidak valid. Pilih "mudah", "sedang", atau "sulit".',
            'alokasi_waktu.integer' => 'Alokasi waktu harus berupa angka menit.',
            'alokasi_waktu.min' => 'Alokasi waktu minimal 1 menit.',
            'alokasi_waktu.max' => 'Alokasi waktu maksimal 300 menit.',
            'kkm.numeric' => 'Nilai KKM harus berupa angka.',
            'kkm.min' => 'Nilai KKM minimal 0.',
            'kkm.max' => 'Nilai KKM maksimal 100.',
            'waktu_mulai.date' => 'Format waktu mulai tidak valid.',
            'waktu_selesai.date' => 'Format waktu selesai tidak valid.',
            'materi.*.exists' => 'Materi yang dipilih tidak ditemukan.',
            'soal.prohibited' => 'Gunakan endpoint soal untuk mengelola soal kuis.',
        ];
    }
}
