# Tahap 3 — Lihat Stok Lokal dan laporan gudang

## Hasil uji lokal pada 1 Januari 2027

Pembanding menggunakan revisi `986913d` pada branch Export-plan. Uji HTTP melalui
kernel Laravel dengan SQLite dalam memori, pengguna admin, cache array dan 5.000
box sintetis. Setiap box berisi 50 PCS. Ada 400 part, 200 pallet, setiap box
ke-10 berstatus Not Full dan setiap box ke-15 expired. Pengukuran memakai urutan
halaman berikut dalam satu proses. Ukuran adalah isi HTML sebelum kompresi.

| Tampilan | HTML awal (byte) | HTML akhir (byte) | Kueri awal → akhir | Tambahan memori puncak PHP (MiB) awal → akhir |
|---|---:|---:|---:|---:|
| Part | 1.445.226 | 312.983 | 13 → 8 | 44,83 → 7,37 |
| Pallet | 807.167 | 306.685 | 8 → 3 | 33,96 → 1,05 |
| ID Box | 28.121.402 | 447.971 | 7 → 2 | 95,07 → 1,54 |
| Box Not Full | 1.662.411 | 310.188 | 7 → 2 | 33,96 → 1,12 |
| ID Box 10005000 | 178.040 | 174.170 | 7 → 3 | 24,00 → 0,63 |

Total sama pada kedua pengukuran. Part, Pallet dan ID Box mencakup 5.000 box
atau 250.000 PCS. Not Full mencakup 500 box atau 25.000 PCS. Pencarian spesifik
menghasilkan satu box berisi 50 PCS. Waktu satu permintaan ID Box berubah dari
5,00 detik menjadi 1,35 detik. Waktu ini dipengaruhi beban mesin, pemanasan
Laravel dan pengujian lain yang berjalan bersamaan. Waktu produksi perlu diukur
tersendiri. Pengukuran memori memakai selisih puncak dan awal tiap permintaan.

Pada uji tambahan sesudah perubahan dengan 100.000 box dan 4.000 pallet,
halaman ID Box memuat 50 baris, dua kueri dan 447.966 byte HTML. Ringkasan
tetap menghitung 100.000 box atau 5.000.000 PCS, termasuk 10.000 box Not Full.
Saran ID dan part spesifik memerlukan sekitar 0,6–0,7 detik pada SQLite.
Pencarian lengkap masih menghitung total lintas seluruh hasil. Pengujian ini
tidak mengukur konkurensi produksi.

Laporan stok Lokal sesudah pemanasan memakai dua kueri, sebelumnya tiga.
Total tetap 4.667 box aktif atau 233.350 PCS. Pada uji terpisah dengan 100.000
delivery dan satu item per delivery, laporan pemenuhan menampilkan 1.000.000 PCS.
Filter 31 Desember 2026 mencakup 50.000 delivery atau 500.000 PCS dan mengecualikan
semua data 1 Januari 2027.

## Perilaku yang perlu dijaga

- Daftar dibatasi 50 baris per halaman. Part dan pallet dihitung per grup utuh.
  Filter dan urutan terbawa saat berpindah halaman. Ringkasan dan Excel meliputi
  seluruh hasil filter. Setiap pembacaan halaman menggunakan snapshot tersendiri
  sehingga transaksi baru dapat menggeser posisi baris pada permintaan berikutnya.
- Saran muncul setelah pengguna mengetik. Pencarian membaca karakter `%`, `_`
  dan `0` secara harfiah. Saran dibatasi delapan nilai. Kolom pencarian tetap
  dapat dikirim saat layanan saran gagal. Tidak ada cache untuk saldo stok.
- Pemilihan box memakai sessionStorage yang sudah ada, per pengguna dan lingkup
  dalam tab yang sama. Pilih semua berlaku pada halaman aktif. Pemeriksaan
  sebelum pemindahan dan penghapusan tetap dilakukan di server.
- Pengujian khusus ada di `tests/Feature/LocalStockPaginationTest.php`,
  `tests/Feature/StockViewNavigationTest.php` dan
  `tests/Frontend/local-stock-pagination.test.js`. Gunakan database pengujian
  terpisah karena pengujian Laravel menggunakan RefreshDatabase.

## Penerapan

Jalankan migrasi `2027_01_01_000001_index_pallet_boxes_by_box.php` melalui
prosedur deployment Laravel dan perbarui cache route serta view bila digunakan.
Sertakan berkas JS dan CSS di direktori public. Jadwalkan pembuatan indeks
ketika aktivitas rendah karena tabel besar dapat membutuhkan waktu dan kunci
metadata. Indeks baru mencakup `(box_id, pallet_id)`. Pada SQLite, EXPLAIN
untuk pengelompokan pallet_boxes per box_id memakai indeks baru dan tidak lagi
memerlukan B-tree sementara. Indeks unik urutan sebaliknya tetap dipertahankan.
