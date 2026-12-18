<?php

namespace Tests\Unit\TugasKelompok;

use App\Http\Controllers\TransaksiController;
use App\Models\DetailTransaksi;
use App\Models\Diskon;
use App\Models\Produk;
use App\Models\Suplier;
use App\Models\Transaksi;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

class TransaksiControllerTest extends BaseTugasTest
{
    private TransaksiController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->pemilik);
        $this->controller = app(TransaksiController::class);
    }

    private function request(array $params = []): Request
    {
        $request = Request::create('/', 'POST', $params);
        $request->setUserResolver(fn () => auth()->user());
        $request->setLaravelSession(app('session')->driver());
        return $request;
    }

    private function salePayload(Produk $produk, int $jumlah = 1, string $tipe = 'eceran', int $bayar = 10000): array
    {
        return [
            'keranjang' => [['id_produk' => $produk->id_produk, 'jumlah' => $jumlah, 'tipe' => $tipe]],
            'metode_pembayaran' => 'tunai',
            'bayar' => $bayar,
        ];
    }

    public function test_index_penjualan_menampilkan_transaksi_user_aktif(): void
    {
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 25000]);
        Transaksi::create(['jenis' => 'pembelian', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 30000]);

        $view = $this->controller->index();
        $this->assertSame('transaksi.index', $view->name());
        $this->assertTrue($view->getData()['transaksi']->contains($sale));
    }

    public function test_create_menampilkan_data(): void
    {
        $view = $this->controller->create();
        $this->assertSame('transaksi.create', $view->name());
        $this->assertArrayHasKey('produk', $view->getData());
        $this->assertArrayHasKey('kategori', $view->getData());
        $this->assertArrayHasKey('pelanggan', $view->getData());
    }

    public function test_stok_terkini_mengembalikan_produk_aktif_dan_terhapus(): void
    {
        $active = $this->createProduk();
        $deleted = $this->createProduk();
        $deleted->delete();

        $response = $this->controller->stokTerkini();
        $data = $response->getData(true);

        $this->assertFalse($data[$active->id_produk]['deleted']);
        $this->assertTrue($data[$deleted->id_produk]['deleted']);
    }

    public static function tipeStokProvider(): array
    {
        return ['eceran' => ['eceran', 'stok_toko', 10000], 'grosir' => ['grosir', 'stok_gudang', 9000]];
    }

    #[DataProvider('tipeStokProvider')]
    public function test_store_penjualan_tipe_stok_valid(string $tipe, string $stokColumn, int $harga): void
    {
        $produk = $this->createProduk();
        $produk->update([$stokColumn => 10, 'harga_satuan' => 10000, 'harga_grosir' => $harga]);

        $this->controller->store($this->request($this->salePayload($produk, 1, $tipe, $harga)));

        $this->assertDatabaseHas('detail_transaksi', ['id_produk' => $produk->id_produk, 'tipe' => $tipe, 'jumlah' => 1]);
    }

    public function test_store_penjualan_validasi_keranjang_kosong(): void
    {
        $this->expectException(ValidationException::class);
        $this->controller->store($this->request(['keranjang' => [], 'metode_pembayaran' => 'tunai', 'bayar' => 1]));
    }

    public function test_store_penjualan_tipe_invalid(): void
    {
        $produk = $this->createProduk();
        $this->expectException(ValidationException::class);
        $this->controller->store($this->request($this->salePayload($produk, 1, 'invalid')));
    }

    public function test_store_penjualan_stok_tidak_cukup(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_toko' => 0]);
        $response = $this->controller->store($this->request($this->salePayload($produk, 1, 'eceran')));
        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(0, $produk->fresh()->stok_toko);
    }

    public function test_store_penjualan_grosir_di_bawah_minimum(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 10, 'harga_satuan' => 10000, 'harga_grosir' => 8000, 'minimal_grosir' => 5]);

        $response = $this->controller->store($this->request($this->salePayload($produk, 1, 'grosir', 8000)));

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(10, $produk->fresh()->stok_gudang);
        $this->assertSame(0, Transaksi::count());
    }

    public function test_store_penjualan_grosir_di_bawah_minimum_menolak_satu_dan_empat_dus(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 10, 'harga_satuan' => 10000, 'harga_grosir' => 8000, 'minimal_grosir' => 5]);

        foreach ([1, 4] as $jumlah) {
            $response = $this->controller->store($this->request($this->salePayload($produk, $jumlah, 'grosir', $jumlah * 8000)));

            $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
            $this->assertSame(10, $produk->fresh()->stok_gudang);
            $this->assertSame(0, Transaksi::count());
            $this->assertStringContainsString('Minimal pembelian grosir', (string) $response->getSession()->get('errors')->first('stok'));
            $this->assertStringContainsString('5 pcs', (string) $response->getSession()->get('errors')->first('stok'));
        }
    }

    public function test_store_penjualan_grosir_valid_dan_eceran_memakai_stok_berbeda(): void
    {
        $produk = $this->createProduk();
        $produk->update([
            'stok_gudang' => 100,
            'stok_toko' => 50,
            'harga_satuan' => 10000,
            'harga_grosir' => 8000,
            'minimal_grosir' => 5,
        ]);

        foreach ([[5, 40000], [6, 48000]] as [$jumlah, $total]) {
            $this->controller->store($this->request($this->salePayload($produk, $jumlah, 'grosir', $total)));
            $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();
            $this->assertSame($total, (int) $transaksi->total);
        }

        $this->assertSame(89, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(50, (int) $produk->fresh()->stok_toko);

        $this->controller->store($this->request($this->salePayload($produk, 1, 'eceran', 10000)));
        $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();

        $this->assertSame(10000, (int) $transaksi->total);
        $this->assertSame(89, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(49, (int) $produk->fresh()->stok_toko);
    }

    public function test_store_penjualan_produk_terhapus(): void
    {
        $produk = $this->createProduk();
        $produk->delete();
        $response = $this->controller->store($this->request($this->salePayload($produk)));
        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
    }


    public function test_store_penjualan_bayar_kurang(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 10]);

        $payload = $this->salePayload($produk, 2, 'eceran', 1000);
        $request = $this->request($payload);
        $response = $this->controller->store($request);

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $this->assertSame('Uang bayar tidak cukup.', $response->getSession()->get('errors')->first('bayar'));
        $this->assertSame(0, Transaksi::count());
    }

    public function test_store_penjualan_diskon_aktif_minimum_terpenuhi(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 10]);
        $diskon = Diskon::create(['kode_diskon' => 'D' . uniqid(), 'nama_diskon' => 'Diskon 10 persen', 'besar_diskon' => 10, 'minimal_beli' => 1, 'is_aktif' => true, 'mulai_tgl' => now()->subDay()->toDateString(), 'selesai_tgl' => now()->addDay()->toDateString(), 'lokasi_berlaku' => 'semua']);
        $diskonLebihBesar = Diskon::create(['kode_diskon' => 'D' . uniqid(), 'nama_diskon' => 'Diskon 20 persen', 'besar_diskon' => 20, 'minimal_beli' => 5, 'is_aktif' => true, 'mulai_tgl' => now()->subDay()->toDateString(), 'selesai_tgl' => now()->addDay()->toDateString(), 'lokasi_berlaku' => 'semua']);
        $produk->diskon()->attach([$diskon->id_diskon, $diskonLebihBesar->id_diskon]);

        $this->controller->store($this->request($this->salePayload($produk, 1, 'eceran', 10000)));

        $this->assertDatabaseHas('transaksi', ['total_diskon' => 1000, 'total' => 9000, 'kembalian' => 1000]);
        $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();
        $this->assertSame(9000, (int) $transaksi->total);
        $this->assertSame(1000, (int) $transaksi->kembalian);
        $this->assertSame(9000, (int) $transaksi->detail->first()->subtotal);
    }

    public function test_store_penjualan_promo_aktif_hari_ini(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 10]);
        $hariIni = now()->toDateString();
        $diskon = Diskon::create([
            'kode_diskon' => 'D' . uniqid(),
            'nama_diskon' => 'Diskon hari ini',
            'besar_diskon' => 10,
            'minimal_beli' => 1,
            'is_aktif' => true,
            'mulai_tgl' => $hariIni,
            'selesai_tgl' => $hariIni,
            'lokasi_berlaku' => 'semua',
        ]);
        $produk->diskon()->attach($diskon->id_diskon);

        $response = $this->controller->store($this->request($this->salePayload($produk, 1, 'eceran', 10000)));
        $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertTrue($diskon->fresh()->is_aktif);
        $this->assertSame(9000, (int) $transaksi->total);
        $this->assertSame(9000, (int) $transaksi->detail->first()->subtotal);
    }

    public function test_store_penjualan_hanya_menerapkan_promo_yang_berlaku_hari_ini(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 10]);
        $hariIni = now()->toDateString();
        $kasus = [
            ['selesai_tgl' => $hariIni, 'mulai_tgl' => $hariIni, 'is_aktif' => true, 'total' => 9000],
            ['selesai_tgl' => now()->addDay()->toDateString(), 'mulai_tgl' => now()->addDay()->toDateString(), 'is_aktif' => true, 'total' => 10000],
            ['selesai_tgl' => now()->subDay()->toDateString(), 'mulai_tgl' => now()->subDays(2)->toDateString(), 'is_aktif' => true, 'total' => 10000],
            ['selesai_tgl' => $hariIni, 'mulai_tgl' => $hariIni, 'is_aktif' => false, 'total' => 10000],
        ];

        foreach ($kasus as $index => $data) {
            $diskon = Diskon::create([
                'kode_diskon' => 'D' . uniqid(),
                'nama_diskon' => 'Kasus ' . ($index + 1),
                'besar_diskon' => 10,
                'minimal_beli' => 1,
                'is_aktif' => $data['is_aktif'],
                'mulai_tgl' => $data['mulai_tgl'],
                'selesai_tgl' => $data['selesai_tgl'],
                'lokasi_berlaku' => 'semua',
            ]);
            $produk->diskon()->attach($diskon->id_diskon);

            $this->controller->store($this->request($this->salePayload($produk, 1, 'eceran', 10000)));
            $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();
            $this->assertSame($data['total'], (int) $transaksi->total, 'Kasus promo ' . ($index + 1));
            $produk->diskon()->detach($diskon->id_diskon);
        }
    }

    public function test_store_penjualan_memilih_promo_20_persen_untuk_lima_pcs(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 10]);
        $promoSepuluh = Diskon::create(['kode_diskon' => 'D' . uniqid(), 'nama_diskon' => 'Diskon 10 persen', 'besar_diskon' => 10, 'minimal_beli' => 1, 'is_aktif' => true, 'mulai_tgl' => now()->subDay()->toDateString(), 'selesai_tgl' => now()->addDay()->toDateString(), 'lokasi_berlaku' => 'semua']);
        $promoDuaPuluh = Diskon::create(['kode_diskon' => 'D' . uniqid(), 'nama_diskon' => 'Diskon 20 persen', 'besar_diskon' => 20, 'minimal_beli' => 5, 'is_aktif' => true, 'mulai_tgl' => now()->subDay()->toDateString(), 'selesai_tgl' => now()->addDay()->toDateString(), 'lokasi_berlaku' => 'semua']);
        $produk->diskon()->attach([$promoSepuluh->id_diskon, $promoDuaPuluh->id_diskon]);

        $response = $this->controller->store($this->request($this->salePayload($produk, 5, 'eceran', 50000)));
        $transaksi = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();

        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $response);
        $this->assertSame(40000, (int) $transaksi->total);
        $this->assertSame(10000, (int) $transaksi->kembalian);
        $this->assertSame(10000, (int) $transaksi->total_diskon);
        $this->assertSame(40000, (int) $transaksi->detail->first()->subtotal);
        $this->assertSame(5, (int) $produk->fresh()->stok_toko);
    }

    public function test_store_penjualan_multi_items(): void
    {
        $one = $this->createProduk();
        $two = $this->createProduk();
        $one->update(['harga_satuan' => 10000, 'stok_toko' => 10]);
        $two->update(['harga_satuan' => 5000, 'stok_toko' => 10]);
        $request = $this->request(['keranjang' => [
            ['id_produk' => $one->id_produk, 'jumlah' => 1, 'tipe' => 'eceran'],
            ['id_produk' => $two->id_produk, 'jumlah' => 1, 'tipe' => 'eceran'],
        ], 'metode_pembayaran' => 'tunai', 'bayar' => 15000]);

        $this->controller->store($request);

        $this->assertDatabaseHas('transaksi', ['total' => 15000]);
        $this->assertSame(9, $one->fresh()->stok_toko);
        $this->assertSame(9, $two->fresh()->stok_toko);
    }

    public function test_show_penjualan_dan_missing(): void
    {
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        $view = $this->controller->show($sale->id_transaksi);
        $this->assertSame('transaksi.show', $view->name());

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->controller->show(999999);
    }

    public function test_destroy_penjualan_mengembalikan_stok_dan_soft_delete(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_toko' => 10]);
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        DetailTransaksi::create(['id_transaksi' => $sale->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 5, 'harga' => 20, 'subtotal' => 100, 'tipe_stok' => 'toko']);

        $this->controller->destroy($sale->id_transaksi);

        $this->assertSoftDeleted('transaksi', ['id_transaksi' => $sale->id_transaksi]);
        $this->assertSame(15, $produk->fresh()->stok_toko);
    }

    public function test_pemilik_melihat_sampah_penjualan_yang_dihapus(): void
    {
        $sale = Transaksi::create([
            'jenis' => 'penjualan',
            'tanggal' => now()->toDateString(),
            'id_user' => $this->pemilik->id,
            'total' => 10000,
        ]);
        $sale->delete();

        $response = $this->get('/transaksi/sampah');

        $response->assertOk();
        $response->assertViewIs('transaksi.sampah');
        $response->assertViewHas('transaksi', fn ($transaksi) => $transaksi->contains('id_transaksi', $sale->id_transaksi));
    }

    public function test_sampah_kosong_detail_aktif_dan_kasir_ditolak(): void
    {
        $response = $this->get('/transaksi/sampah');
        $response->assertOk();
        $response->assertViewIs('transaksi.sampah');
        $response->assertViewHas('transaksi', fn ($transaksi) => $transaksi->isEmpty());

        $sale = Transaksi::create([
            'jenis' => 'penjualan',
            'tanggal' => now()->toDateString(),
            'id_user' => $this->pemilik->id,
            'total' => 25000,
        ]);
        $detail = $this->get('/transaksi/' . $sale->id_transaksi);
        $detail->assertOk();
        $detail->assertViewIs('transaksi.show');
        $detail->assertViewHas('transaksi', fn ($transaksi) => (int) $transaksi->total === 25000);

        $this->actingAs($this->kasir);
        $this->get('/transaksi/sampah')->assertStatus(302);
    }

    public function test_restore_penjualan_mengurangi_stok_satu_kali(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_satuan' => 10000, 'stok_toko' => 50]);
        $this->controller->store($this->request($this->salePayload($produk, 2, 'eceran', 20000)));
        $sale = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();
        $this->assertSame(48, (int) $produk->fresh()->stok_toko);

        $this->controller->destroy($sale->id_transaksi);
        $this->assertSame(50, (int) $produk->fresh()->stok_toko);

        $this->controller->pulihkan($sale->id_transaksi);
        $this->assertSame(48, (int) $produk->fresh()->stok_toko);
        $this->assertSame(1, Transaksi::penjualan()->count());
        $this->assertSame(1, Transaksi::whereNull('deleted_at')->where('jenis', 'penjualan')->count());
    }

    public function test_restore_grosir_idempotent_dan_stok_toko_tetap(): void
    {
        $produk = $this->createProduk();
        $produk->update(['harga_grosir' => 8000, 'minimal_grosir' => 5, 'stok_gudang' => 100, 'stok_toko' => 50]);
        $this->controller->store($this->request($this->salePayload($produk, 5, 'grosir', 40000)));
        $sale = Transaksi::where('jenis', 'penjualan')->latest('id_transaksi')->first();

        $this->assertSame(95, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(50, (int) $produk->fresh()->stok_toko);
        $this->controller->destroy($sale->id_transaksi);
        $this->assertSame(100, (int) $produk->fresh()->stok_gudang);

        $this->controller->pulihkan($sale->id_transaksi);
        $this->assertSame(95, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(50, (int) $produk->fresh()->stok_toko);

        $this->controller->pulihkan($sale->id_transaksi);
        $this->assertSame(95, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(50, (int) $produk->fresh()->stok_toko);
    }

    public function test_sampah_pulihkan_hapus_permanen(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_toko' => 48]);
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        DetailTransaksi::create(['id_transaksi' => $sale->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 2, 'harga' => 20, 'subtotal' => 40, 'tipe_stok' => 'toko']);
        $sale->delete();
        $produk->update(['stok_toko' => 50]);
        $view = $this->controller->sampah();
        $this->assertSame('transaksi.sampah', $view->name());
        $this->controller->pulihkan($sale->id_transaksi);
        $this->assertDatabaseHas('transaksi', ['id_transaksi' => $sale->id_transaksi, 'deleted_at' => null]);
        $this->assertSame(48, $produk->fresh()->stok_toko);
        $sale->detail()->delete();
        $sale->delete();
        $this->controller->hapusPermanen($sale->id_transaksi);
        $this->assertDatabaseMissing('transaksi', ['id_transaksi' => $sale->id_transaksi]);
    }

    public function test_hapus_permanen_ditolak_jika_punya_detail(): void
    {
        $produk = $this->createProduk();
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        DetailTransaksi::create(['id_transaksi' => $sale->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 1, 'harga' => 100, 'subtotal' => 100, 'tipe_stok' => 'toko']);
        $sale->delete();
        $this->controller->hapusPermanen($sale->id_transaksi);
        $this->assertSoftDeleted('transaksi', ['id_transaksi' => $sale->id_transaksi]);
    }

    public function test_index_pembelian_dan_create_pembelian(): void
    {
        $view = $this->controller->indexPembelian();
        $create = $this->controller->createPembelian();
        $this->assertSame('pembelian.index', $view->name());
        $this->assertSame('pembelian.create', $create->name());
    }

    public function test_post_pembelian_valid_lalu_jumlah_nol_ditolak(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 100]);
        $base = [
            'tanggal' => now()->toDateString(),
            'id_produk' => [$produk->id_produk],
            'metode_pembayaran' => 'tunai',
        ];

        $valid = $this->postJson('/pembelian', $base + ['jumlah' => [3], 'harga_beli' => [7000]]);
        $valid->assertOk();
        $this->assertSame(21000, (int) Transaksi::where('jenis', 'pembelian')->first()->total);
        $this->assertSame(103, (int) $produk->fresh()->stok_gudang);

        $invalid = $this->postJson('/pembelian', $base + ['jumlah' => [0], 'harga_beli' => [7000]]);
        $invalid->assertStatus(422);
        $this->assertSame(103, (int) $produk->fresh()->stok_gudang);
        $this->assertSame(1, Transaksi::where('jenis', 'pembelian')->count());
    }

    public function test_store_pembelian_valid_dan_invalid(): void
    {
        $produk = $this->createProduk();
        $this->controller->storePembelian($this->request([
            'tanggal' => now()->toDateString(), 'id_produk' => [$produk->id_produk], 'jumlah' => [5], 'harga_beli' => [7000],
        ]));
        $this->assertDatabaseHas('transaksi', ['jenis' => 'pembelian', 'total' => 35000]);
        $this->assertSame(105, $produk->fresh()->stok_gudang);

        $invalid = $this->controller->storePembelian($this->request(['tanggal' => 'invalid', 'id_produk' => [], 'jumlah' => [0], 'harga_beli' => [-1]]));
        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class, $invalid);
    }

    public function test_post_pembelian_json_array_kosong_mengembalikan_422_tanpa_perubahan(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 100]);
        $base = [
            'tanggal' => now()->toDateString(),
            'id_produk' => [$produk->id_produk],
            'metode_pembayaran' => 'tunai',
        ];

        foreach ([['jumlah' => [], 'harga_beli' => [7000]], ['jumlah' => [3], 'harga_beli' => []]] as $payload) {
            $response = $this->postJson('/pembelian', $base + $payload);
            $response->assertStatus(422);
            $this->assertSame(100, (int) $produk->fresh()->stok_gudang);
            $this->assertSame(0, Transaksi::count());
        }
    }

    public function test_store_pembelian_array_kosong_mengembalikan_422(): void
    {
        $produk = $this->createProduk();
        $base = [
            'tanggal' => now()->toDateString(),
            'id_produk' => [$produk->id_produk],
            'metode_pembayaran' => 'tunai',
        ];

        $jumlahKosong = $this->request($base + ['jumlah' => [], 'harga_beli' => [7000]]);
        $jumlahKosong->headers->set('Accept', 'application/json');
        $response = $this->controller->storePembelian($jumlahKosong);
        $this->assertSame(422, $response->getStatusCode());

        $hargaKosong = $this->request($base + ['jumlah' => [3], 'harga_beli' => []]);
        $hargaKosong->headers->set('Accept', 'application/json');
        $response = $this->controller->storePembelian($hargaKosong);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, Transaksi::count());
    }

    public function test_show_pembelian_dan_print_struk(): void
    {
        $purchase = Transaksi::create(['jenis' => 'pembelian', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        $sale = Transaksi::create(['jenis' => 'penjualan', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 100]);
        $this->assertSame('pembelian.show', $this->controller->showPembelian($purchase->id_transaksi)->name());
        $this->assertSame('transaksi.print', $this->controller->printStruk($sale->id_transaksi)->name());
    }

    public function test_destroy_pembelian_mengembalikan_stok(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 100, 'stok_toko' => 50]);
        $purchase = Transaksi::create(['jenis' => 'pembelian', 'tanggal' => now()->toDateString(), 'id_user' => $this->pemilik->id, 'total' => 21000]);
        DetailTransaksi::create(['id_transaksi' => $purchase->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 3, 'harga_beli' => 7000, 'subtotal' => 21000, 'tipe_stok' => 'gudang']);

        $produk->increment('stok_gudang', 3);
        $this->assertSame(103, $produk->fresh()->stok_gudang);
        $this->assertSame(50, $produk->fresh()->stok_toko);

        $this->controller->destroyPembelian($purchase->id_transaksi);

        $produk = $produk->fresh();
        $this->assertSame(100, $produk->stok_gudang);
        $this->assertSame(50, $produk->stok_toko);
        $this->assertSoftDeleted('transaksi', ['id_transaksi' => $purchase->id_transaksi]);
    }

    public function test_destroy_satu_pembelian_tidak_menghapus_pembelian_lain(): void
    {
        $produk = $this->createProduk();
        $produk->update(['stok_gudang' => 100]);
        $tanggal = now()->toDateString();

        $tiga = Transaksi::create(['jenis' => 'pembelian', 'tanggal' => $tanggal, 'id_user' => $this->pemilik->id, 'total' => 21000]);
        DetailTransaksi::create(['id_transaksi' => $tiga->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 3, 'harga_beli' => 7000, 'subtotal' => 21000, 'tipe_stok' => 'gudang']);
        $produk->increment('stok_gudang', 3);

        $lima = Transaksi::create(['jenis' => 'pembelian', 'tanggal' => $tanggal, 'id_user' => $this->pemilik->id, 'total' => 35000]);
        DetailTransaksi::create(['id_transaksi' => $lima->id_transaksi, 'id_produk' => $produk->id_produk, 'jumlah' => 5, 'harga_beli' => 7000, 'subtotal' => 35000, 'tipe_stok' => 'gudang']);
        $produk->increment('stok_gudang', 5);

        $this->assertSame(108, $produk->fresh()->stok_gudang);
        $this->controller->destroyPembelian($tiga->id_transaksi);

        $this->assertSame(105, $produk->fresh()->stok_gudang);
        $this->assertSoftDeleted('transaksi', ['id_transaksi' => $tiga->id_transaksi]);
        $this->assertDatabaseHas('transaksi', ['id_transaksi' => $lima->id_transaksi, 'deleted_at' => null]);
    }
}
