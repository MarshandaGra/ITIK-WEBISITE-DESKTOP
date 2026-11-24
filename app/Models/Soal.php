<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Soal extends Model
{
    protected $table = 'tm_soal';

    protected $primaryKey = 'id_soal';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = [
        'id_soal',
        'id_kuis',
        'tipe',
        'pertanyaan',
        'gambar_path',
        'opsi_a',
        'opsi_b',
        'opsi_c',
        'opsi_d',
        'opsi_e',
        'jawaban',
        'bobot',
        'tingkat_kesulitan',
    ];

    protected $casts = [
        'bobot' => 'decimal:2',
    ];

    protected $appends = ['gambar_url', 'tipe_soal'];

    public function kuis()
    {
        return $this->belongsTo(
            Kuis::class,
            'id_kuis',
            'id_kuis'
        );
    }

    public function getGambarUrlAttribute(): ?string
    {
        return $this->gambar_path
            ? route('api.question-images.show', [
                'filename' => basename($this->gambar_path),
            ])
            : null;
    }

    public function getTipeSoalAttribute(): string
    {
        return collect(['opsi_a', 'opsi_b', 'opsi_c', 'opsi_d'])
            ->every(fn (string $option): bool => blank($this->getAttribute($option)))
            ? 'esai'
            : 'pilihan_ganda';
    }
}
