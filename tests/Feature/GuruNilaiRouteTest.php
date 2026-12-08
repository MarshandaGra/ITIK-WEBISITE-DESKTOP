<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GuruNilaiRouteTest extends TestCase
{
    public function test_web_and_api_guru_nilai_routes_have_distinct_names(): void
    {
        $this->assertSame('/guru/nilai', route('guru.nilai.index', [], false));
        $this->assertSame('/guru/nilai/123', route('guru.nilai.show', ['mengerjakan' => '123'], false));
        $this->assertSame('/guru/nilai/123/validasi', route('guru.nilai.validasi', ['mengerjakan' => '123'], false));

        $this->assertSame('/api/guru/nilai', route('api.guru.nilai.index', [], false));
        $this->assertSame('/api/guru/nilai/123', route('api.guru.nilai.show', ['mengerjakan' => '123'], false));
        $this->assertSame('/api/guru/nilai/123/validasi', route('api.guru.nilai.validasi', ['mengerjakan' => '123'], false));
    }

    public function test_mobile_class_year_and_material_routes_are_registered_in_api_group(): void
    {
        $routes = Route::getRoutes();

        foreach ([
            ['GET', '/api/guru/kelas', 'api/guru/kelas'],
            ['GET', '/api/guru/tahun-ajaran/aktif', 'api/guru/tahun-ajaran/aktif'],
            ['GET', '/api/siswa/materi/M001/pdf', 'api/siswa/materi/{materi}/pdf'],
            ['POST', '/api/siswa/materi/M001/selesai', 'api/siswa/materi/{materi}/selesai'],
        ] as [$method, $requestUri, $routeUri]) {
            $this->assertSame(
                $routeUri,
                $routes->match(Request::create($requestUri, $method))->uri(),
            );
        }
    }
}
