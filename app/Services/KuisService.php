<?php

namespace App\Services;

use App\Models\Kuis;
use App\Support\MenghasilkanId;
use Illuminate\Support\Facades\DB;

class KuisService
{
    use MenghasilkanId;

    public function __construct(private KuisPrePostUnikService $kuisPrePostUnik) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $materiIds
     * @param  list<string>  $kelasIds
     */
    public function create(
        array $attributes,
        array $materiIds,
        ?string $idKuisAsal,
        array $kelasIds
    ): Kuis {
        return DB::transaction(function () use ($attributes, $materiIds, $idKuisAsal, $kelasIds): Kuis {
            if (in_array($attributes['kategori'], ['pre-test', 'post-test'], true)) {
                $this->kuisPrePostUnik->pastikanUnikUntukMateri($materiIds, $attributes['kategori']);
            }

            $attributes['id_kuis'] = $this->idBerikutnya('tm_kuis', 'id_kuis', 'K');
            $kuis = Kuis::create($attributes);
            $kuis->kelas()->sync($kelasIds);

            if ($kuis->kategori === 'remedial') {
                $kuis->remedial()->create([
                    'id_kuis_asal' => $idKuisAsal,
                ]);
            } elseif ($materiIds !== []) {
                $kuis->materi()->sync($materiIds);
            }

            return $kuis;
        });
    }
}
