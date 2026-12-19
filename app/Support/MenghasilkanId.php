<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

trait MenghasilkanId
{
    /**
     * Menghasilkan ID berikutnya dari nomor urut tertinggi yang sudah digunakan.
     *
     * @param  non-empty-string  $awalan
     * @param  int<1, max>  $lebarNomor
     * @return non-empty-string
     *
     * @throws InvalidArgumentException Jika identifier atau lebar nomor tidak valid.
     */
    protected function idBerikutnya(
        string $namaTabel,
        string $namaKolom,
        string $awalan,
        int $lebarNomor = 3
    ): string {
        foreach ([$namaTabel, $namaKolom] as $namaIdentifier) {
            if (preg_match('/^[a-z_][a-z0-9_]*\z/i', $namaIdentifier) !== 1) {
                throw new InvalidArgumentException("Identifier tidak valid: {$namaIdentifier}");
            }
        }

        if (preg_match('/^[a-z0-9]+\z/i', $awalan) !== 1) {
            throw new InvalidArgumentException('Prefix ID harus berupa teks alfanumerik dan tidak boleh kosong.');
        }

        if ($lebarNomor < 1) {
            throw new InvalidArgumentException('Panjang nomor ID harus lebih besar dari 0.');
        }

        $posisiNomor = strlen($awalan) + 1;

        $nomorTerakhir = (int) DB::table($namaTabel)
            ->where($namaKolom, 'like', $awalan.'%')
            ->selectRaw(
                "MAX(CAST(SUBSTRING(`{$namaKolom}`, {$posisiNomor}) AS UNSIGNED)) AS nomor"
            )
            ->value('nomor');

        return $awalan.str_pad((string) ($nomorTerakhir + 1), $lebarNomor, '0', STR_PAD_LEFT);
    }
}
