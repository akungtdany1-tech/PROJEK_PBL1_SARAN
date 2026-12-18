<?php

namespace Tests\Unit\TugasKelompok;

use App\Http\Controllers\LaporanController;
use App\Models\LaporanPembelian;
use App\Models\Transaksi;
use Illuminate\Http\Request;

class LaporanControllerTest extends BaseTugasTest
{
    private LaporanController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->pemilik);
        $this->controller = app(LaporanController::class);
    }

    private function request(array $params = []): Request
    {
        return Request::create('/', 'GET', $params);
    }

    public function test_index_laporan_penjualan_dan_pembelian(): void
    {
        $penjualan = $this->controller->index($this->request());
        $pembelian = $this->controller->index($this->request(['tab' => 'pembelian']));

        $this->assertSame('laporan.index', $penjualan->name());
        $this->assertSame('laporan.index', $pembelian->name());
        $this->assertSame('penjualan', $penjualan->getData()['tab']);
        $this->assertSame('pembelian', $pembelian->getData()['tab']);
    }

    public function test_index_menghitung_statistik_penjualan(): void
    {
        $hari = now()->toDateString();
        Transaksi::create(['jenis' => 'penjualan', 'tanggal' => $hari, 'id_user' => $this->pemilik->id, 'total' => 500]);

        $view = $this->controller->index($this->request(['dari' => $hari, 'sampai' => $hari]));

        $this->assertSame(500, $view->getData()['totalPenjualan']);
        $this->assertSame(1, $view->getData()['totalTransaksi']);
    }

    public function test_index_kosong_di_luar_range(): void
    {
        Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->addYear()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 500]);

        $view = $this->controller->index($this->request([
            'dari' => now()->subYear()->toDateString(),
            'sampai' => now()->toDateString(),
        ]));

        $this->assertSame(0, $view->getData()['totalPenjualan']);
        $this->assertSame(0, $view->getData()['totalTransaksi']);
    }

    public function test_index_pembelian_pemilik_menghitung_total(): void
    {
        $hari = now()->toDateString();
        $pembelian = Transaksi::create([
            'jenis' => 'pembelian',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 100,
        ]);
        LaporanPembelian::create([
            'id_pembelian' => $pembelian->id_transaksi,
            'tanggal' => $hari,
            'total' => 100,
            'id_user' => $this->pemilik->id,
        ]);

        $view = $this->controller->index($this->request(['tab' => 'pembelian', 'dari' => $hari, 'sampai' => $hari]));
        $this->assertSame(100, $view->getData()['totalPembelian']);

        $pembelian->delete();
        $view = $this->controller->index($this->request(['tab' => 'pembelian', 'dari' => $hari, 'sampai' => $hari]));
        $this->assertSame(0, $view->getData()['totalPembelian']);
        $this->assertSame(0, $view->getData()['labaBersih']);
    }

    public function test_laporan_pembelian_kosong_setelah_pembelian_dihapus(): void
    {
        $hari = now()->toDateString();
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 100]);
        $pembelian = Transaksi::create([
            'jenis' => 'pembelian',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 21000,
        ]);
        \App\Models\DetailTransaksi::create([
            'id_transaksi' => $pembelian->id_transaksi,
            'id_produk' => $produk->id_produk,
            'jumlah' => 3,
            'harga_beli' => 7000,
            'subtotal' => 21000,
            'tipe_stok' => 'gudang',
        ]);
        $produk->increment('stok_gudang', 3);
        $pembelian->delete();

        $view = $this->controller->index($this->request([
            'tab' => 'pembelian', 'dari' => $hari, 'sampai' => $hari,
        ]));

        $this->assertSame(0, $view->getData()['totalPembelian']);
        $this->assertSame(0, $view->getData()['labaBersih']);
        $this->assertCount(0, $view->getData()['transaksi']);
    }

    public function test_laporan_hanya_menghitung_pembelian_aktif(): void
    {
        $hari = now()->toDateString();
        Transaksi::create([
            'jenis' => 'penjualan',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 50000,
        ]);

        $terhapus = Transaksi::create([
            'jenis' => 'pembelian',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 21000,
        ]);
        LaporanPembelian::create([
            'id_pembelian' => $terhapus->id_transaksi,
            'tanggal' => $hari,
            'total' => 21000,
            'id_user' => $this->pemilik->id,
        ]);

        $aktif = Transaksi::create([
            'jenis' => 'pembelian',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 10000,
        ]);
        LaporanPembelian::create([
            'id_pembelian' => $aktif->id_transaksi,
            'tanggal' => $hari,
            'total' => 10000,
            'id_user' => $this->pemilik->id,
        ]);

        $terhapus->delete();

        $view = $this->controller->index($this->request([
            'tab' => 'pembelian', 'dari' => $hari, 'sampai' => $hari,
        ]));

        $this->assertSame(10000, $view->getData()['totalPembelian']);
        $this->assertSame(40000, $view->getData()['labaBersih']);
        $this->assertCount(1, $view->getData()['transaksi']);
        $this->assertSame($aktif->id_transaksi, $view->getData()['transaksi']->first()->id_transaksi);
    }

    public function test_laporan_periode_kosong_mengabaikan_penjualan_terhapus(): void
    {
        $hari = now()->toDateString();
        $produk = $this->createProduk();
        $penjualan = Transaksi::create([
            'jenis' => 'penjualan',
            'tanggal' => $hari,
            'id_user' => $this->pemilik->id,
            'total' => 20000,
        ]);
        \App\Models\DetailTransaksi::create([
            'id_transaksi' => $penjualan->id_transaksi,
            'id_produk' => $produk->id_produk,
            'jumlah' => 2,
            'harga' => 10000,
            'subtotal' => 20000,
            'tipe_stok' => 'toko',
        ]);
        $penjualan->delete();

        $view = $this->controller->index($this->request([
            'dari' => $hari,
            'sampai' => $hari,
        ]));
        $produkTerlaris = $view->getData()['produkTerlaris'];

        $this->assertSame(0, $view->getData()['totalTransaksi']);
        $this->assertSame(0, $produkTerlaris->sum('total_terjual'));
    }

    public function test_produk_terlaris_hanya_menghitung_penjualan_aktif(): void
    {
        $hari = now()->toDateString();
        $produk = $this->createProduk();
        $dua = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => $hari, 'id_user' => $this->pemilik->id, 'total' => 20000]);
        \App\Models\DetailTransaksi::create(['id_transaksi' => $dua->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 2, 'harga' => 10000, 'subtotal' => 20000, 'tipe_stok' => 'toko']);
        $lima = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => $hari, 'id_user' => $this->pemilik->id, 'total' => 50000]);
        \App\Models\DetailTransaksi::create(['id_transaksi' => $lima->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 5, 'harga' => 10000, 'subtotal' => 50000, 'tipe_stok' => 'toko']);
        $dua->delete();

        $view = $this->controller->index($this->request(['dari' => $hari, 'sampai' => $hari]));
        $produkTerlaris = $view->getData()['produkTerlaris']->first();

        $this->assertSame(1, $view->getData()['totalTransaksi']);
        $this->assertSame(5, (int) $produkTerlaris->total_terjual);
    }

    public function test_produk_terlaris_mengabaikan_penjualan_terhapus(): void
    {
        $hari = now()->toDateString();
        $produk = $this->createProduk();
        $aktif = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => $hari, 'id_user' => $this->pemilik->id, 'total' => 100]);
        \App\Models\DetailTransaksi::create(['id_transaksi' => $aktif->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 1, 'harga' => 100, 'subtotal' => 100, 'tipe_stok' => 'toko']);
        $terhapus = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => $hari, 'id_user' => $this->pemilik->id, 'total' => 200]);
        \App\Models\DetailTransaksi::create(['id_transaksi' => $terhapus->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 2, 'harga' => 100, 'subtotal' => 200, 'tipe_stok' => 'toko']);
        $terhapus->delete();

        $view = $this->controller->index($this->request(['dari' => $hari, 'sampai' => $hari]));
        $terlaris = $view->getData()['produkTerlaris']->first();

        $this->assertSame(1, (int) $terlaris->total_terjual);
        $this->assertSame(100, (int) $terlaris->total_pendapatan);
    }

    public function test_index_kasir_tidak_menghitung_total_pembelian(): void
    {
        $this->actingAs($this->kasir);
        $view = $this->controller->index($this->request(['tab' => 'pembelian']));

        $this->assertSame(0, $view->getData()['totalPembelian']);
    }

    public function test_export_penjualan_csv_mengembalikan_stream(): void
    {
        $response = $this->controller->exportExcel($this->request(['dari' => '2026-01-01', 'sampai' => '2026-12-31']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('laporan_penjualan_2026-01-01_sd_2026-12-31.csv', $response->headers->get('Content-Disposition'));
    }

    public function test_export_pembelian_csv_mengembalikan_stream(): void
    {
        $response = $this->controller->exportExcel($this->request(['tab' => 'pembelian']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('laporan_pembelian_', $response->headers->get('Content-Disposition'));
    }

    public function test_export_tanpa_data_tetap_mengembalikan_header(): void
    {
        $response = $this->controller->exportExcel($this->request(['dari' => '2000-01-01', 'sampai' => '2000-01-31']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
    }
}
