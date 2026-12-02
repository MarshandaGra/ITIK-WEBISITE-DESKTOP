<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Kuis;
use App\Models\Materi;
use App\Models\Mengerjakan;
use App\Models\TahunAjaran;
use App\Models\User;
use App\Services\DashboardKelasService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GuruKelasController extends Controller
{
    public function index(Request $request, DashboardKelasService $dashboard): JsonResponse
    {
        $guru = $request->user();
        abort_unless($guru instanceof User, 403);

        $kelas = $dashboard->kelasUntukGuru($guru)
            ->groupBy('id_kelas')
            ->map(function (Collection $penugasan): array {
                $kelas = $penugasan->first();
                $idKelas = $kelas->id_kelas;
                $idMapel = $penugasan->pluck('id_mapel')->unique()->all();
                $idSiswa = DB::table('tp_anggota_kelas')
                    ->where('id_kelas', $idKelas)
                    ->pluck('id_user');

                $totalMateri = Materi::query()
                    ->where('is_aktif', true)
                    ->whereIn('id_mapel', $idMapel)
                    ->whereHas('kelasTerkait', fn (Builder $query) => $query
                        ->where('tm_kelas.id_kelas', $idKelas))
                    ->count();

                $kuisAktif = Kuis::query()
                    ->where('is_aktif', true)
                    ->where('status_publikasi', 'terbit')
                    ->whereIn('id_mapel', $idMapel)
                    ->whereHas('kelas', fn (Builder $query) => $query
                        ->where('tp_kuis_kelas.id_kelas', $idKelas))
                    ->count();

                $hasilNilai = Mengerjakan::query()
                    ->whereIn('id_user', $idSiswa)
                    ->where('status_pengerjaan', 'final')
                    ->whereNotNull('nilai')
                    ->whereHas('kuis', fn (Builder $query) => $query
                        ->whereIn('id_mapel', $idMapel)
                        ->whereHas('kelas', fn (Builder $kelasQuery) => $kelasQuery
                            ->where('tp_kuis_kelas.id_kelas', $idKelas)));

                $rataNilai = (clone $hasilNilai)->avg('nilai');

                return [
                    'id_kelas' => $idKelas,
                    'nama_kelas' => $kelas->nama_kelas,
                    'tingkat' => $kelas->tingkat,
                    'total_siswa' => $idSiswa->count(),
                    'total_materi' => $totalMateri,
                    'kuis_aktif' => $kuisAktif,
                    'jumlah_nilai' => $hasilNilai->count(),
                    'rata_nilai' => $rataNilai === null ? null : round((float) $rataNilai, 1),
                ];
            })
            ->values();

        return response()->json(['data' => $kelas]);
    }

    public function tahunAjaranAktif(): JsonResponse
    {
        $tahunAjaran = TahunAjaran::aktif();

        return response()->json([
            'data' => $tahunAjaran === null
                ? null
                : [
                    'id_tahun_ajaran' => $tahunAjaran->id_tahun_ajaran,
                    'nama' => $tahunAjaran->nama,
                ],
        ]);
    }
}
