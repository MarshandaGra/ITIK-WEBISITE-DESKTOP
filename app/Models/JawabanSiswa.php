<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JawabanSiswa extends Model
{
    protected $table = 'tr_jawaban_siswa';

    protected $primaryKey = 'id_jawaban_siswa';

    public $timestamps = false;

    protected $fillable = [
        'id_mengerjakan',
        'id_soal',
        'jawaban_dipilih',
    ];

    public function mengerjakan()
    {
        return $this->belongsTo(Mengerjakan::class, 'id_mengerjakan', 'id_mengerjakan');
    }

    public function soal()
    {
        return $this->belongsTo(Soal::class, 'id_soal', 'id_soal');
    }
}
