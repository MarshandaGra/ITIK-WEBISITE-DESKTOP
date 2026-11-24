<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Mengerjakan extends Model
{
    protected $table = 'tr_mengerjakan';

    protected $primaryKey = 'id_mengerjakan';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = [
        'id_kuis',
        'id_user',
        'nilai',
        'tanggal',
        'percobaan_ke',
        'status_pengerjaan',
        'status_validasi',
        'id_validator',
    ];

    protected $casts = [
        'nilai' => 'decimal:2',
        'tanggal' => 'date',
    ];

    public function kuis()
    {
        return $this->belongsTo(Kuis::class, 'id_kuis', 'id_kuis');
    }

    public function siswa()
    {
        return $this->belongsTo(User::class, 'id_user', 'id_user');
    }

    public function validator()
    {
        return $this->belongsTo(User::class, 'id_validator', 'id_user');
    }

    public function remedialSiswa()
    {
        return $this->hasMany(RemedialSiswa::class, 'id_mengerjakan_asal', 'id_mengerjakan');
    }

    public function jawabanSiswa()
    {
        return $this->hasMany(JawabanSiswa::class, 'id_mengerjakan', 'id_mengerjakan');
    }

    public function nilaiEssay()
    {
        return $this->hasMany(NilaiEssay::class, 'id_mengerjakan', 'id_mengerjakan');
    }

    public function scopeDikelolaOlehGuru(Builder $query, User $guru): Builder
    {
        return $query->where(function (Builder $query) use ($guru): void {
            $query->whereHas('kuis', fn (Builder $kuis): Builder => $kuis->where('id_user', $guru->id_user));

            if (! Schema::hasTable((new Pengajaran)->getTable())) {
                return;
            }

            $query->orWhereHas(
                'kuis.mapel.pengajaran',
                fn (Builder $pengajaran): Builder => $pengajaran
                    ->where('id_user', $guru->id_user)
                    ->whereNull('id_kelas')
            );
            $query->orWhereHas('kuis.mapel.kelas', function (Builder $kelas) use ($guru): void {
                $kelas->whereHas(
                    'pengajaran',
                    fn (Builder $pengajaran): Builder => $pengajaran->where('id_user', $guru->id_user)
                )->whereHas(
                    'siswa',
                    fn (Builder $siswa): Builder => $siswa->whereColumn(
                        'tm_user.id_user',
                        'tr_mengerjakan.id_user'
                    )
                );
            });
        });
    }

    public function dikelolaOleh(User $guru): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->dikelolaOlehGuru($guru)
            ->exists();
    }
}
