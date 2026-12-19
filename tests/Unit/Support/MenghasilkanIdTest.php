<?php

namespace Tests\Unit\Support;

use App\Support\MenghasilkanId;
use InvalidArgumentException;
use Tests\TestCase;

class MenghasilkanIdTest extends TestCase
{
    use MenghasilkanId;

    public function test_menolak_prefix_id_kosong(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->idBerikutnya('tm_kuis', 'id_kuis', '');
    }

    public function test_menolak_lebar_nomor_id_tidak_positif(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->idBerikutnya('tm_kuis', 'id_kuis', 'K', 0);
    }
}
