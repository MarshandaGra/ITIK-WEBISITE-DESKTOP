<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DropMaterisTableMigrationTest extends TestCase
{
    public function test_drops_empty_tm_materis_table(): void
    {
        Schema::create('tm_materis', function (Blueprint $table): void {
            $table->string('id_materi', 50)->primary();
        });

        $this->runMigrationMethod('up');

        $this->assertFalse(Schema::hasTable('tm_materis'));
    }

    public function test_preserves_tm_materis_and_aborts_when_data_exists(): void
    {
        Schema::create('tm_materis', function (Blueprint $table): void {
            $table->string('id_materi', 50)->primary();
        });
        DB::table('tm_materis')->insert(['id_materi' => 'M001']);

        try {
            $this->runMigrationMethod('up');
            self::fail('Migration seharusnya menolak penghapusan tabel yang berisi data.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Migration dibatalkan: tm_materis masih berisi data. Arsipkan atau pindahkan data sebelum menghapus tabel.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseHas('tm_materis', ['id_materi' => 'M001']);
    }

    public function test_down_recreates_empty_tm_materis_schema(): void
    {
        $this->runMigrationMethod('down');

        $this->assertSame([
            'id_materi',
            'judul',
            'bab',
            'kelas',
            'deskripsi',
            'isi_materi',
            'link_youtube',
            'id_user',
            'created_at',
            'updated_at',
        ], Schema::getColumnListing('tm_materis'));
    }

    private function migration(): Migration
    {
        return require base_path('database/migrations/2026_11_30_220030_drop_tm_materis_table.php');
    }

    /**
     * @param  'up'|'down'  $method
     */
    private function runMigrationMethod(string $method): void
    {
        $migration = $this->migration();
        $migration->{$method}();
    }
}
