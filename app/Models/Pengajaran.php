<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class Pengajaran extends Model
{
    protected $table = 'pengajaran';

    protected $primaryKey = 'id_pengajaran';

    public $timestamps = false;

    protected $fillable = [
        'id_user',
        'id_kelas',
        'id_mapel',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function guru()
    {
        return $this->belongsTo(User::class, 'id_user', 'id_user');
    }

    public function kelas()
    {
        return $this->belongsTo(Kelas::class, 'id_kelas', 'id_kelas');
    }

    public function mapel()
    {
        return $this->belongsTo(Mapel::class, 'id_mapel', 'id_mapel');
    }

    /**
     * Mengembalikan id_mapel unik dari pengajaran guru,
     * dengan join kelas dan filter id_tahun_ajaran tahun aktif.
     */
    public static function mapelUntukGuru(User $guru): Collection
    {
        $tahunAktif = TahunAjaran::aktif();

        return static::where('id_user', $guru->id_user)
            ->when($tahunAktif, fn ($query) => $query->whereHas(
                'kelas',
                fn ($kelas) => $kelas->where('id_tahun_ajaran', $tahunAktif->id_tahun_ajaran)
            ))
            ->distinct()
            ->pluck('id_mapel');
    }
}
