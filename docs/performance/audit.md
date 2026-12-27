# Audit performa STOK WHFG

## Uji browser pada skema 41.965 aktivitas

Fixture MySQL terpisah mengikuti empat angka pada referensi tampilan
Audit Trail. Komposisi aktivitas lain, tingkat pengelompokan, isi snapshot,
24 petugas, dan sebaran waktu 90 hari adalah asumsi simulasi.

| Jenis | Aktivitas | Baris audit |
|---|---:|---:|
| Input stok | 1.093 | 1.093 |
| Pengambilan stok | 623 | 1.246 |
| Redo delivery | 0 | 0 |
| Perubahan box | 18.000 | 18.000 |
| Perubahan lokasi | 8.000 | 8.000 |
| Assignment delivery | 6.249 | 6.249 |
| Pindah pallet | 3.200 | 6.400 |
| Hapus box atau pallet | 2.800 | 5.600 |
| Penempatan ekspor | 2.000 | 4.000 |
| **Total** | **41.965** | **50.588** |

Sebanyak 8.623 aktivitas menggabungkan dua log per aktivitas. Seeder
memverifikasi empat angka sumber sebelum membangun indeks, lalu memeriksa
status `ready`, total aktivitas, total anggota, dan jurnal perubahan.
Pengisian dan pemeriksaan indeks pada lab memerlukan sekitar 24,5 detik.

Pada instance MySQL loopback khusus benchmark yang berjalan di port 43395,
perintah berikut membuat schema sintetis baru dengan nama acak.

```powershell
php scripts/seed-audit-volume-fixture.php 43395
```

Chrome headless membuka rute Laravel di loopback dengan MySQL 8.4.3. Setiap
skenario diuji lima kali per jalur secara bergantian dengan cache HTTP
browser dinonaktifkan. Waktu halaman diambil saat tabel tersedia pada
`DOMContentLoaded`. Klik ringkasan diukur dari klik hingga kartu tampil.

| Skenario | Jalur sumber, median | Indeks siap, median | Sampel pertama berindeks |
|---|---:|---:|---:|
| Buka tab Audit Trail | 2.229 ms | 1.319 ms | 1.595 ms |
| Buka tab dengan ringkasan langsung (`with_support=1`) | 3.293 ms | 2.238 ms | 2.216 ms |
| Pencarian `AREA-STAGING`, 8.393 hasil | 4.344 ms | 799 ms | 843 ms |
| Halaman terakhir, 840 | 2.378 ms | 1.140 ms | 1.131 ms |
| Klik **Muat ringkasan aktivitas** | 1.820 ms | 1.777 ms | 1.777 ms |

Pada mode berindeks, lima pembukaan tab berada pada rentang 1.186–1.595 ms.
Median SQL daftar awal turun dari 1.076 ms ke 32 ms. Ringkasan masih
dihitung dari histori pada kedua jalur, sehingga pembukaan dengan ringkasan
langsung lebih lama daripada pembukaan tab biasa. Total, empat angka kartu,
urutan ID, dan isi baris yang tampil sama di kedua mode. Hasil ini mengukur
fixture lokal dan tidak mengukur latensi jaringan atau server operasional.

Uji ini dilakukan saat ringkasan masih dipicu lewat tombol. Pada tampilan
saat ini, Audit Trail menampilkan tempat kartu terlebih dahulu dan meminta
ringkasan otomatis setelah halaman dan tabel tampil.

## Pencarian JSON Audit Trail pada satu juta log

- SQLite memakai trigram peka huruf pada teks hasil `LOWER()`. Untuk istilah
  ASCII yang dapat dicetak, frasa trigram mengikuti pencarian substring
  literal. Tabel FTS menyimpan kunci kegiatan, sehingga pembacaan hasil awal
  menghindari salinan teks FTS dan lookup dokumen per kandidat.
- MySQL menyimpan dokumen pembanding dan kunci kegiatan bersama baris
  `FULLTEXT`. Kandidat tetap diperiksa dengan predikat JSON dan deskripsi
  SQL yang sama. Nilai yang tidak tercakup indeks tetap diperiksa melalui
  proyeksi atau snapshot sumber.
- Indeks memilih maksimal 256 nilai yang berulang dari sampel awal backfill.
  Kegiatan yang memuat nilai tersebut dicatat satu kali per nilai, dengan
  total eksak dan urutan waktu yang tersimpan. Satu nilai yang cocok dapat
  membaca total dan halaman langsung jika pencarian teks, petugas, box,
  dan referensi tidak menambah kecocokan. Hasil gabungan memakai deduplikasi
  kegiatan. Nilai di luar kamus tetap dapat dicari melalui indeks teks.
- Pengurutan hasil membawa ID representatif dan waktu kegiatan. Kolom
  ringkasan aktivitas dibaca untuk ID pada halaman yang ditampilkan.

| SQLite, 1 juta log | Jumlah kegiatan cocok | Sumber asli | Indeks, pertama | Indeks, median |
|---|---:|---:|---:|---:|
| `QA-NEEDLE` | 102 | 22.030 ms | 572 ms | 12 ms |
| `PART-43` | 12.500 | 18.501 ms | 63 ms | 8 ms |
| `PART-4` | 125.000 | 23.832 ms | 448 ms | 203 ms |
| `warehouse record` | 799.898 | 17.454 ms | 27 ms | 9 ms |
| Kernel Laravel, `PART-43` | 12.500 | — | 784 ms | 210 ms |
| Kernel Laravel, `warehouse record` | 799.898 | — | 233 ms | 227 ms |

| MySQL 8.4.3, 1 juta log | Jumlah kegiatan cocok | Sumber asli | Indeks, pertama |
|---|---:|---:|---:|
| `QA-NEEDLE` | 102 | 61.155 ms | 171 ms |
| `PART-43` | 12.500 | 56.090 ms | 109 ms |
| `PART-4` | 125.000 | 61.770 ms | 151 ms |
| `warehouse record` | 799.898 | 47.655 ms | 32 ms |
| Kernel Laravel, `PART-43` | 12.500 | — | 414 ms |
| Kernel Laravel, `warehouse record` | 799.898 | — | 140 ms |

Pada kueri gabungan `PART-4`, rencana MySQL semula memakai indeks
representatif untuk `COUNT(DISTINCT ...)`. Rentang primary key yang diawali
ID nilai mempersingkat penghitungan eksak dari 22.461 ms ke 144 ms pada
sampel pertama SQL. Sampel layanan MySQL selain `QA-NEEDLE` diambil dari
proses PHP baca saja setelah perbaikan indeks tersebut. Pengisian indeks
MySQL pada fixture satu juta log memerlukan 432 detik.

Total, ID terurut, jumlah anggota, dan jumlah box pada halaman yang diambil
cocok dengan sumber. Putaran SQLite sebelum daftar nilai berulang mencatat
akses pertama 4.195 ms untuk `PART-43` dan 8.510 ms untuk `warehouse record`
pada fixture yang sama. Pengisian indeks akhir SQLite memerlukan 194 detik
dan ukuran file gabungan histori dan indeks mencapai sekitar 1,27 GB.

Regresi mencakup 122 tes dan 2.127 assertion, termasuk ekspor Excel. Uji
MySQL terpisah mencocokkan 27 hasil halaman sebelum perubahan anggota grup,
saat jurnal menunggu penyegaran, dan setelah penyegaran.

Sampel pertama adalah eksekusi pertama setiap skenario dalam proses pengukuran.
Cache OS dan buffer pool mengikuti kondisi host lab. Skenario HTTP
mencakup kernel dan render Blade. Tiga sampel indeks dibandingkan dengan satu
eksekusi sumber untuk setiap filter, termasuk kecocokan hasil kernel dengan
skenario layanan yang memakai filter sama.

Penerapan memakai migration `2026_12_24_000004_compact_audit_search_index`
dan `2026_12_24_000005_index_repeated_audit_search_values` setelah migration
indeks baca sebelumnya. Aktifkan kode rilis pada proses web dan worker,
lalu gunakan `--rebuild` untuk mengisi bentuk indeks baru.
Jurnal perubahan dan jalur sumber menjaga ketepatan hasil selama pemrosesan.
Jalur kamus tersedia pada SQLite 3.47 atau lebih baru dengan FTS5 dan
MySQL 8.0.21 atau lebih baru dengan indeks InnoDB `FULLTEXT` aktif. SQLite
3.47 menambahkan opsi penyimpanan kolom `UNINDEXED` pada FTS5 contentless.
[Catatan rilis SQLite 3.47](https://www.sqlite.org/releaselog/3_47_0.html)

```powershell
php artisan migrate --path=database/migrations/2026_12_24_000004_compact_audit_search_index.php
php artisan migrate --path=database/migrations/2026_12_24_000005_index_repeated_audit_search_values.php
php artisan audit:refresh-read-index --rebuild -v
```

Benchmark SQLite berikut memakai fixture sintetis baru.

```powershell
$env:WHFG_PERF_CASES = 'json,common,dense,multi,http-common,http-dense'
php scripts/benchmark-audit-index.php 1000000 3 sqlite
```

## Indeks baca Audit Trail, 24 Desember 2026

Jalur daftar dan detail memakai indeks baca yang dibentuk dari aturan grup
Audit yang sama. Ringkasan, `exportQuery()`, penulis XLSX dan sumber
`audit_logs` tetap memakai jalur sebelumnya. Daftar tetap menghitung aktivitas
secara eksak. Pengurutan memakai waktu terakhir dalam kegiatan dan ID
representatif, termasuk jika pencarian cocok pada anggota yang berbeda dari
filter jenis, aksi, tanggal, atau petugas.

- Daftar tanpa filter menggunakan jumlah kegiatan per hari. Halaman bernomor
  dapat melompati hari sebelumnya dan membaca hari tujuan dari ujung indeks
  yang lebih dekat. Ini mempertahankan tautan halaman, total dan urutan.
- Filter tanggal, jenis, aksi, dan petugas memilih ID grup melalui tabel
  anggota, tanpa mengulang ekstraksi JSON untuk membentuk grup.
- SQLite memakai trigram FTS5 bila tersedia, lalu memverifikasi substring
  literal pada nilai yang dapat dicari. InnoDB memakai token trigram ASCII
  pada indeks `FULLTEXT` bila setelan panjang token dan stopword mendukung.
  Token dipakai sebagai kandidat, lalu pencocokan akhir tetap memakai aturan
  sebelumnya. Unicode dan snapshot MySQL yang tidak dapat dipadatkan secara
  eksak tetap memakai pemeriksaan SQL yang lengkap. Nama petugas serta ID box
  dari mapping penerimaan tetap dibaca dari sumber aktif. Indeks referensi
  mempercepat `DO #nomor` dan pencarian nomor tanpa awalan. Kecocokan dokumen
  menghasilkan kunci kegiatan langsung dari tabel anggota.
- Trigger merekam insert, update dan delete Audit, serta perubahan hubungan
  penerimaan Ekspor, dalam transaksi asal. Backfill dapat dilanjutkan per
  rentang ID. Daftar dan detail berpindah ke sumber apabila indeks belum siap
  atau masih ada perubahan dalam jurnal. Halaman dapat memperbarui antrean
  ringan sebelum mengambil snapshot baca. Header expired yang muncul
  belakangan dapat mengubah keanggotaan sebelumnya, sehingga scheduler
  meninjau ulang jenis expired terkait melalui aturan sumber.

### Pengukuran lanjutan

| SQLite, 1 juta log | Sebelum | Sesudah |
|---|---:|---:|
| Daftar awal, layanan | 8.731 ms | 18 ms |
| Halaman 16.800, layanan | 27.913 ms | 17 ms |
| Filter satu hari, layanan | 5.267 ms | 45 ms |
| Substring JSON selektif, layanan | 33.389 ms | 17 ms |
| Substring JSON umum, layanan | 30.298 ms | 415 ms |
| Respons kernel Laravel dengan Blade | 7.711 ms | 283 ms |

Baseline tiap skenario satu kali, median sesudah dari tiga kali. Total, ID
di seluruh halaman, jumlah anggota dan hitungan box diperiksa untuk setiap
sampel pada fixture yang sama. Sampel pertama setelah pergantian jalur dapat
lebih lambat. Pada fixture sejuta log, substring umum pertama tercatat
11.268 ms, sedangkan substring selektif 115 ms. Ini pengukuran cache pada lab,
dengan file sementara dan beban I/O lain pada host yang sama. Ukuran file
gabungan SQLite untuk satu juta baris pada pengukuran tersebut sekitar
1,17 GB dengan waktu pembangunan indeks sekitar 196 detik.
Pengujian ulang dengan kunci kegiatan di tabel FTS mencatat median 21 ms
untuk pencarian selektif dan 407 ms untuk pencarian umum. Sampel pertama
pencarian umum tetap 11.944 ms pada putaran tersebut.

| SQLite, 5 juta log | Sebelum | Sesudah, pertama | Sesudah, ulang |
|---|---:|---:|---:|
| Halaman 84.000, layanan | 287.619 ms | 54 ms | 17 ms |
| Filter satu hari, layanan | 37.487 ms | 1.048 ms | 193 ms |
| Substring JSON selektif, layanan | 157.170 ms | 1.823 ms | 45 ms |
| Respons kernel Laravel dengan Blade | 45.598 ms | 339 ms | 305 ms |

Halaman 84.000 memiliki total 4.500.001 kegiatan dari histori lima juta log.
Filter tanggal mengembalikan 12.312 kegiatan dan pencarian selektif menemukan
505 kegiatan. Total dan urutan ID, jumlah anggota, dan hitungan box cocok pada
tiap halaman yang dibandingkan. Angka ulang untuk pencarian dan respons kernel
adalah median dua sampel sesudah akses pertama. Median ketiga sampel tersebut
adalah 45 ms dan 325 ms. Akses awal pencarian masih di atas target 1 detik.
Pembentukan indeks pada dua putaran memerlukan 14 menit 52 detik hingga
18 menit 38 detik. Ukuran file SQLite gabungan sumber dan indeks 5,29–5,91 GB.

Chrome loopback dengan OPcache dan 10.000 log menguji daftar, halaman 160,
dan pencarian. Ketiganya siap dalam 0,78–1,17 detik dengan indeks siap.
TTFB indeks pada sampel tersebut sekitar 0,47–0,76 detik. Waktu ini mencakup
bootstrap PHP, HTTP, serta penjadwalan proses di luar jalur kueri.

`EXPLAIN QUERY PLAN` menunjukkan bahwa halaman dalam membaca
`audit_read_day_order`, filter tanggal memakai `audit_logs_created_at_index`,
dan substring selektif memakai indeks tabel virtual FTS5.

| MySQL 8.4.3, 1 juta log | Sebelum | Median sesudah |
|---|---:|---:|
| Daftar awal, layanan | 54.867 ms | 15 ms |
| Halaman 16.800, layanan | 47.073 ms | 24 ms |
| Substring JSON selektif, layanan | 206.730 ms | 43 ms |
| Substring JSON umum, layanan | 183.892 ms | 1.179 ms |
| Respons kernel Laravel dengan Blade | 63.708 ms | 247 ms |

Perbandingan ini memakai fixture dengan 900.001 kegiatan. Waktu build sekitar
18 menit 21 detik. Uji baca terpisah dengan kode akhir mencatat pencarian
selektif pertama 328 ms. Pencarian umum yang mencocokkan 12.500 kegiatan
mencatat 9.694 ms pada sampel pertama dan median 5.566 ms. Rencana aktual
mengonfirmasi akses `FULLTEXT` dan pemeriksaan string JSON sesudah kandidat
ditemukan. Pengambilan dan pengurutan hasil yang luas masih menghabiskan
waktu di atas target. Respons kernel pada uji baca terpisah tercatat 1.504 ms
pada sampel pertama dan median 327 ms. Pada perbandingan SQL terpisah, kunci
kegiatan langsung menghasilkan halaman yang identik dan memerlukan 870–1.241 ms
pada dua sampel pencarian umum, dibandingkan 1.102–1.394 ms untuk jalur yang
membaca kembali tabel anggota.

Pengujian MySQL 100.000 baris mencatat respons kernel Laravel 3.668 → 272 ms,
halaman dalam 5.554 → 30 ms, dan substring JSON selektif 22.548 → 25 ms.
Pada uji MySQL terpisah, nilai case, Unicode, spasi historis, referensi
numerik, dan properti JSON berhuruf besar cocok dengan sumber.

Regresi terarah mencakup 121 tes Laravel dan 2.061 assertion untuk Audit,
penerimaan Ekspor, penanganan expired, delivery, Stock Opname, halaman
laporan, otorisasi dan ekspor. Kasus khusus membandingkan indeks dengan
sumber pada jurnal insert, update, delete, transaksi batal, header grup
yang datang belakangan, dan perubahan mapping penerimaan.

### Deployment dan rollback

Terapkan migration `2026_12_24_000003_create_audit_read_index` melalui rilis
yang sama dengan kode. Migration menambah tabel turunan, pemicu jurnal dan
indeks `audit_read_model_lookup` pada `(type, model_id)`. Uji ketersediaan
ruang, izin `TRIGGER`, waktu DDL dan durasi backfill pada staging yang memakai
versi database deployment. Benchmark memakai database sintetis terisolasi.

```powershell
php artisan migrate --path=database/migrations/2026_12_24_000003_create_audit_read_index.php
php artisan audit:refresh-read-index --build -v
```

Jalankan `--build` lagi untuk melanjutkan backfill yang terputus. Status
`ready` dan jurnal kosong berarti halaman dapat memakai indeks. Scheduler
yang sudah berjalan menjalankan penyegaran setiap menit. Untuk kembali ke
jalur sumber, gunakan `AUDIT_READ_INDEX=false` dan muat ulang cache
konfigurasi. Rollback migration ini melepas struktur turunan dan pemicu.
Jika setelan tokenizer MySQL berubah, bangun ulang indeks full-text melalui
rilis terencana. Gunakan `--rebuild` setelah perubahan aturan grup atau
bidang pencarian. Opsi itu membangun kembali data turunan dari histori asli.

Database yang belum mengaktifkan trigram menggunakan jalur substring eksak.
MySQL 5.7 memakai hitungan dan pengambilan halaman terpisah untuk hasil
terfilter. Rilis yang diperiksa di runtime lab adalah MySQL 8.4.3 dan SQLite
3.53.2. Referensi grup historis di atas 191 karakter pada MySQL menghentikan
pengisian batch indeks dengan aman dan mempertahankan jalur baca sumber.
Dampak tulisan, ukuran indeks, serta waktu cold cache perlu diuji dengan
distribusi histori deployment.

```powershell
php scripts/benchmark-audit-index.php 1000000 3 sqlite
$env:WHFG_PERF_CASES = 'deep,day,json,http'
php scripts/benchmark-audit-index.php 5000000 2 sqlite
# Rencana kueri setelah indeks dapat diambil pada fixture yang lebih kecil.
$env:WHFG_PERF_EXPLAIN = 'deep,day,json'
php scripts/benchmark-audit-index.php 50000 3 sqlite
Remove-Item Env:WHFG_PERF_EXPLAIN
Remove-Item Env:WHFG_PERF_CASES
# MySQL khusus pada loopback dengan datadir sintetis
$env:WHFG_PERF_MYSQL_PORT = '43392'
php scripts/benchmark-audit-index.php 1000000 3 mysql-lab
```

## Verifikasi lanjutan 24 Desember 2026

Baseline lanjutan memakai checkout `Export-plan` pada `688c22c`. Pengujian
memakai data sintetis, SQLite 3.53.2 berbasis file dan satu instance MySQL 8.4.3
khusus pada loopback. Kedua sumber memiliki volume sama, yaitu satu tabel audit
dan satu tabel withdrawal dengan lima baris per batch. Fixture ini menekankan
histori Lokal. Sesi modern, Ekspor, box pecahan, Redo, operator historis dan
anggota lintas tanggal juga diuji lewat regresi fitur dengan fixture terpisah.

- Audit Trail mengambil satu halaman dan total eksak. SQL menghitung jumlah
  baris yang cocok dan mengoreksinya untuk anggota yang digabung menjadi satu
  aktivitas. ID audit `#nomor` membaca kunci dari PK dan mencari anggota grup
  yang relevan. Ringkasan menggunakan rentang tanggal yang sama melalui aksi
  **Muat ringkasan aktivitas**. Pilihan petugas mencakup akun yang dinonaktifkan.
- Pengiriman menggabungkan pemilihan kunci halaman dan total eksak pada database
  yang mendukung fungsi jendela. Filter tanggal mempersempit kandidat batch
  Lokal dengan indeks `withdrawn_at` dan tetap menghitung status serta tanggal
  minimum dari semua anggota batch terpilih. Daftar Ekspor tanpa filter tingkat
  baris dapat membaca langsung satu peristiwa per rencana selesai. Ringkasan
  semua histori dan opsi operator Lokal/Ekspor dimuat saat diminta.
- Opsi operator pada laporan operasional lain juga dimuat saat diminta. Tampilan
  stok Lokal mengirim satu salinan setiap kategori saran dan membangun indeks
  saran di browser saat dibuka. Lookup pallet hasil merge memakai set.
  Dashboard mengagregasi kuantitas di tingkat part, melewati agregasi stok untuk
  Sales, dan melewati statistik ringkas yang tidak ditampilkan pada dashboard
  analitik Admin. Jendela harian memakai batas awal inklusif dan akhir eksklusif.
- Expired Box Lokal dan Ekspor memuat baris inventory atau transaksi sesuai tab.
  Jumlah di navigasi, sinkronisasi expiry, dan izin tetap mengikuti jalur yang
  berlaku. Polling Stock Opname mengambil pengumuman terakhir untuk sesi aktif
  dan melewati pencarian histori saat tidak ada sesi aktif.

| Skenario kernel HTTP, 100.000 baris per sumber | SQLite sebelum → sesudah | MySQL sebelum → sesudah |
|---|---:|---:|
| Audit Trail | 2.167 → 951 ms | 5.513 → 4.692 ms |
| Laporan Pengiriman | 1.676 → 895 ms | 1.409 → 1.352 ms |
| Tab Redo Pengiriman | 2.125 → 581 ms | 3.007 → 1.246 ms |

Angka merupakan median pengukuran jalur Laravel dengan Blade dan middleware
dalam satu proses, lima sampel SQLite dan tiga sampel MySQL. Pengukuran ulang
SQLite untuk Audit Trail memakai tiga sampel setelah perubahan hitungan mentah.
Angka HTTP MySQL untuk Audit Trail memakai iterasi sebelum perubahan tersebut.
Hasil MySQL warm Audit Trail pada iterasi tersebut 3.876 → 4.636 ms.
Host lab menjalankan beberapa pekerjaan bersamaan. Sampel awal dan median
sampel berikutnya ditampilkan terpisah di skrip. Sampel pertama masih dapat
memakai cache OS atau buffer database dari proses seed.

Mode `http` mengukur server sampai respons selesai, termasuk jumlah kueri,
duplikat, perkiraan waktu di luar SQL, memori PHP, ukuran body, jumlah elemen
dan waktu dari mulai render view hingga respons. Chrome headless loopback
mengukur transfer, TTFB, DOM interaktif, kesiapan tabel dengan penanda DOM,
long task dan perpindahan tab pada lebar 1.366 dan 390 piksel. Hasil browser
bervariasi pada host uji. Tabel berisi 50 aktivitas audit dan 15 peristiwa
pengiriman. Tab Redo memicu satu request. Opsi operator mengembalikan fokus ke
combobox. Tabel siap dan pergantian tab di browser masih melewati sasaran.
Sampel desktop setelah perubahan mencatat TTFB 1,68–5,70 detik, transfer
16–67 ms, JavaScript 4–33 ms dan layout 17–37 ms. Elemen DOM turun dari
1.271 ke 1.250 untuk Audit Trail dan 681 ke 661 untuk Pengiriman.

`EXPLAIN QUERY PLAN` SQLite menunjukkan pencarian `withdrawn_at` dengan batas
awal dan akhir, lookup `withdrawal_batch_id`, serta lookup Audit ke PK untuk
baris halaman. `COUNT(*)` Audit tanpa filter membaca indeks penutup
`audit_logs_user_id_index`. Sortir dan agregasi peristiwa masih dapat memakai B-tree
sementara. Indeks yang ada tetap dipakai. Tidak ada migration tambahan.

`EXPLAIN ANALYZE` MySQL pada fixture 100.000 membaca 100.000 log untuk
pengelompokan Audit. Hitungan Audit satu hari memakai indeks penutup
`audit_logs_created_at_index` dengan 360 baris, dan lookup rincian membaca 50
log lewat PK. Pengiriman periode penuh membaca 100.000 baris sekali untuk
agregasi seleksi. Pada verifikasi akhir filter sehari dengan 10.000 baris,
database membaca 120 kandidat baris withdrawal setelah pencocokan batch, dan
hanya membaca 75 baris box untuk 15 kejadian di halaman. Optimizer masih
dapat membaca seluruh indeks nilai batch yang lebih sempit untuk menentukan
kandidat. Median studi layanan sehari pada 100.000 MySQL turun dari 1.609 ke
300 ms pada iterasi awal. Jalur akhir diuji kembali di kedua database.

Pada 500.000 baris per sumber, daftar Pengiriman sehari 7.301 → 725 ms.
Periode penuh Pengiriman 6.310 → 4.389 ms. Audit Trail satu hari
16.812 → 6.212 ms dan periode penuh 24.293 → 7.266 ms pada iterasi awal.
Audit pada halaman jauh di fixture yang sama 6.410 → 10.428 ms. Total dan
kunci pembatas halaman cocok di semua skenario tersebut. Variasi I/O pada
host uji cukup besar sehingga angka halaman jauh perlu diulang pada lab khusus.

Pada satu juta baris per sumber, dua sampel berpasangan memakai file SQLite
yang sama dan indeks dibangun sebelum pengukuran. Audit Trail periode penuh
10.999 → 9.344 ms dan filter satu hari 20.375 → 9.581 ms. Pengiriman periode
penuh 7.796 → 4.157 ms dan filter satu hari 5.753 → 643 ms. Jumlah hasil dan
kunci pembatas halaman cocok, termasuk 900.001 aktivitas audit dan 188.235
pengiriman periode penuh.

Pada lima juta baris per sumber, uji satu sampel berpasangan untuk filter
satu hari selesai di file SQLite yang sama. Audit Trail 92.953 → 55.402 ms
dengan 12.535 aktivitas. Pengiriman 54.627 → 5.785 ms dengan 2.597 peristiwa.
Total serta kunci batas halaman identik. Tambahan puncak heap PHP sesudah
perubahan sekitar 193 KiB untuk Audit dan 103 KiB untuk Pengiriman. Pengukuran
ini mencakup jalur layanan, sehingga tidak menetapkan batas waktu aman server
web. Tidak ada pengukuran periode penuh atau sampel warm pada skala lima juta.

Verifikasi mencakup 197 tes Laravel unik dengan 3.054 assertion di pengujian
terarah, 203 tes frontend, serta build Vite. Pengujian mengulang ekspor sinkron,
ekspor antrean, jumlah PCS dan box, izin, histori, dan aset lokal. Pengukuran
browser dilakukan dengan profil Chrome headless sementara.

```powershell
php scripts/benchmark-performance.php 100000 5 http sqlite-file
$env:WHFG_PERF_CASES = 'audit-list-all,shipment-list-day'
$env:WHFG_PERF_EXPLAIN = $env:WHFG_PERF_CASES
php scripts/benchmark-performance.php 100000 3 '' sqlite-file
# Khusus MySQL lab dengan datadir kosong dan port loopback khusus.
$env:WHFG_PERF_MYSQL_PORT = '43391'
php scripts/benchmark-performance.php 100000 3 '' mysql-lab
```

Inventaris runtime diperiksa untuk 316 rute. Audit source mencakup dashboard,
master data, server laporan, stok Lokal/Ekspor, inbound/outbound, jadwal dan
approval delivery, not-full, picking dan verifikasi barcode, fulfillment,
stok customer, Expired Box, Stock Opname, serta middleware, polling dan layout.
Pada kode yang diperiksa tidak ditemukan rute Reorder Point mandiri. Biaya
tersisa mencakup pencarian substring JSON Audit, OFFSET dalam, inventaris Lokal
yang masih membentuk sejumlah tampilan dari seluruh hasil, perhitungan kesiapan
FIFO lintas banyak order, agregasi total laporan, serta sinkronisasi expiry
yang berjalan pada beberapa halaman selain scheduler. Perilaku dan hak akses
tersebut perlu dijaga jika ada perubahan lanjutan.

### File perubahan

- Controller `AuditController.php`, `ShipmentReportController.php`,
  `WarehouseReportController.php`, `DashboardController.php`,
  `ExpiredBoxWorkspaceController.php`, `StockOpnameController.php`, dan
  `StockViewController.php`.
- Layanan `AuditTrailActivities.php` dan `ShipmentReportService.php` serta
  registrasi rute di `routes/web.php`.
- Blade `supervisor/audit/{index,summary}.blade.php`,
  `operator/reports/ajax-feedback.blade.php`,
  `operator/reports/partials/{records,shipments,shipment-summary}.blade.php`,
  `shared/partials/{report-support,report-operators}.blade.php`, dan
  `shared/stock-view/partials/{bootstrap-data,scripts}.blade.php`.
- JavaScript `public/js/report-browser.js` dan `public/js/report-support.js`,
  serta `scripts/benchmark-performance.php`.
- Regresi `AuditBoxEditFilterTest.php`, `AuditTrailActivityTest.php`,
  `PageLoadingPerformanceTest.php`, `ShipmentReportTest.php`, dan
  `WarehouseScopedReportsTest.php`.

## Audit 22 Desember 2026

22 Desember 2026 · checkout `Export-plan` · baseline kode `90ebe6d`

Perubahan dibuat di checkout pengembangan yang sudah berisi pekerjaan Perencanaan Pallet Ekspor. Pengukuran memakai fixture sintetis. Database operasional, konfigurasi production, deploy, dan push berada di luar eksekusi ini.

## Hasil prioritas

| Modul atau route | Skenario dan volume | Bukti penyebab dan lokasi kode | Perbaikan | Sebelum | Sesudah | Hasil uji | Status |
|---|---|---|---|---:|---:|---|---|
| Audit Trail `audit.index` | Daftar periode penuh, SQLite, 100.000 log | `AuditTrailActivities` mengelompokkan setiap log dua kali sebelum memaginasi. View membuat modal dan memproses snapshot untuk setiap aktivitas tunggal | Hitung log tunggal terpisah dari grup, baca kandidat daftar dalam urutan indeks, pakai total ringkasan untuk filter tanggal, dan muat detail melalui `audit.show` | 3.863 ms | 1.291 ms | 90.001 grup, batas ID halaman sama | Diperbaiki dan terukur |
| Audit Trail | 1 hari / 30 hari, SQLite, 100.000 log | Filter grup berlaku pada anggota yang cocok dan grup dapat melintasi tanggal | Filter log tunggal langsung, pertahankan anggota grup lengkap | 4.855 / 5.364 ms | 1.092 / 897 ms | 327 / 9.723 grup, batas ID sama | Diperbaiki dan terukur |
| Audit Trail | Halaman jauh, SQLite, 100.000 log | Urutan global dan total eksak memakai scan dan offset | Pertahankan urutan waktu plus ID, kecilkan kandidat log tunggal | 4.838 ms | 1.229 ms | 90.001 grup, batas ID sama | Diperbaiki dan terukur |
| Audit Trail | Ringkasan / rincian grup, SQLite, 100.000 log | Kedua jalur menghitung kunci aktivitas dari seluruh histori | Ringkasan pisahkan log tunggal, rincian membatasi tipe kandidat dan memakai PK untuk rekaman tunggal | 1.463 / 404 ms | 578 / 262 ms | Ringkasan sama, rincian dua anggota | Diperbaiki dan terukur |
| Audit Trail | Pencarian bebas, SQLite, 100.000 log | `AuditTrailSearch` memeriksa JSON historis, deskripsi, operator dan pemetaan box. Pencarian global bersifat substring | Total dan daftar memakai satu agregasi dengan fungsi jendela. Ekspor keyword menampung ID terurut sekali ke berkas sementara | 16.343 ms | 15.706 ms pada iterasi awal | 1.250 aktivitas cocok. Tes pencarian literal, JSON lama, lintas anggota, dan ekspor hasil kosong | Diperbaiki dan terukur |
| Laporan Pengiriman `reports.withdrawal`, `reports.records?kind=shipments` | Periode penuh, SQLite, 100.000 baris | `ShipmentReportService` menggabungkan atribut box, petugas, lokasi serta catatan sebelum menghitung peristiwa untuk count dan halaman | Pilih kunci peristiwa dan total dengan proyeksi sempit. Agregasi lebar memakai kunci dari halaman terpilih | 4.058 ms | 883 ms | 18.823 peristiwa selesai, batas ID halaman sama | Diperbaiki dan terukur |
| Laporan Pengiriman | 1 hari / 30 hari, SQLite | Tanggal diterapkan setelah agregasi detail | Rentang SQL pada tanggal sumber yang konstan per peristiwa. Batch legacy tetap difilter berdasarkan tanggal minimum seluruh anggotanya | 3.668 / 3.448 ms | 830 / 884 ms | 68 / 2.033 peristiwa, batas ID sama | Diperbaiki dan terukur |
| Laporan Pengiriman | Pencarian / halaman jauh, SQLite | Subquery baris penuh dijalankan ulang untuk beberapa filter | Gabungkan kecocokan baris dalam agregasi. Tiap filter tetap boleh cocok pada box berbeda | 4.401 / 4.058 ms | 1.535 / 920 ms | 1.176 / 18.823 peristiwa, nilai pembatas sama | Diperbaiki dan terukur |
| Laporan Pengiriman | Rincian peristiwa, SQLite | Agregasi seluruh pengiriman untuk mencari satu kunci | Pilih sesi, nomor batch, atau rencana berdasarkan kunci tabel sumber sebelum join | 537 ms | 25 ms | Lima baris box batch cocok | Diperbaiki dan terukur |
| Ekspor Audit Trail `audit.export` | 2.000 log, SQLite, 3 pengulangan | `get()`, koleksi hasil kedua, autosize dan styling sel menyimpan seluruh workbook di memori | Batch keyset waktu dan ID, staging ID pencarian sekali, XLSX disk-backed dan pemisahan worksheet otomatis | 9.591 ms / 43,1 MiB | 1.756 ms / 3,2 MiB | Workbook dibuka ulang, tipe teks, baris batch serta jumlah kuantitas lulus | Diperbaiki dan terukur |
| Ekspor Pengiriman | 2.000 baris, SQLite, 3 pengulangan | Generator lama masih menyimpan sel lewat PhpSpreadsheet, PDO MySQL dapat membuffer hasil `cursor()` | Cursor MySQL tanpa buffer, snapshot baca, XLSX disk-backed, tiga sheet dan pembagian sheet bila penuh | 6.861 ms / 56,8 MiB | 2.456 ms / 2,1 MiB | Tiga sheet, ringkasan dan jumlah, tipe tanggal, barcode, pecahan box, serta teks berawalan `=` | Diperbaiki dan terukur |
| Ekspor Pengiriman | 100.000 baris sumber, MySQL 8.4.3, 3 pengulangan | Waktu query dan produksi XLSX tetap bisa melebihi batas request HTTP | Satu worker khusus dengan status, retry, otorisasi, dan unduhan ulang. Unduhan langsung tersedia | Pengukuran baseline 2.000 baris di atas | 110.337 ms / 2,1 MiB / 10.970.210 byte | XLSX selesai melalui jalur langsung dalam lab. Worker diuji terpisah | Diperbaiki dan terukur |
| Barang Masuk Lokal dan laporan gudang | `reports.stock-input`, `reports.records`, kedua ekspor | Filter `DATE(stored_at)`, tiga scan KPI, count pagination duplikat, koleksi atau workbook penuh | Rentang timestamp, satu agregasi KPI, gunakan count yang sudah tersedia, ekspor bertahap | 3 query KPI / 2 count untuk total + halaman laporan gudang | 1 query KPI / count dipakai ulang | Uji laporan, posisi waktu, zero padding, arsip dan kuantitas | Diperbaiki tetapi belum terukur |
| Stock View dan jadwal Delivery Lokal | `stock-view.*`, `delivery.index` dan pembaca stok | Array ID besar dikirim lagi sebagai `NOT IN`. Pengelompokan stok mengurutkan tiap grup untuk mencari dua timestamp | Anti-join SQL untuk orphan tanpa pencarian dan box picking terkunci. Fallback pencarian dibaca bertahap. Ringkas grup dalam satu lintasan | Binding tumbuh mengikuti jumlah box, pengurutan per grup | Anti-join tanpa daftar binding, satu lintasan per grup | Regresi stok, histori, delivery dan penguncian | Diperbaiki tetapi belum terukur |
| Stok Ekspor | `export.stock.export`, label pemilik | Workbook penuh, pengecekan tabel pada setiap label walau relasi sudah dimuat | Tulis XLSX bertahap, gunakan relasi yang sudah tersedia | Workbook dan pemeriksaan metadata per box | Batch maksimum 500 model beserta relasi per baca | Regresi filter, pemilik, dan workbook | Diperbaiki tetapi belum terukur |
| Stock Opname | Ekspor Lokal dan Ekspor | Penulis sudah menulis XML bertahap, tetapi kamus string menahan setiap barcode unik dan hanya menulis satu worksheet per kelompok | Batasi string bersama di 8.192 entri. Teks berikutnya ditulis di sel inline. Gunakan writer yang membagi worksheet jika sesi melampaui batas | Kamus bertambah mengikuti barcode unik | Kamus dibatasi, format identitas tetap teks | Regresi ringkasan, scan, pemetaan part dan workbook | Diperbaiki tetapi belum terukur |

Median wall-clock dan tambahan puncak memori PHP berasal dari proses CLI. Skenario daftar dan ringkasan SQLite memakai lima pengulangan, ekspor kecil tiga pengulangan. Memori InnoDB, SQLite native, dan cache OS berada di luar metrik PHP. P95 ditampilkan oleh skrip jika tersedia minimal 20 sampel. Angka mencakup akses SQL dan/atau finalisasi XLSX sesuai skenario, tanpa waktu unduh dari browser. Fixture 100.000 memuat 100.000 audit log dan 100.000 withdrawal dalam batch lima baris, dengan distribusi tanggal, part, dan Redo deterministik. Fixture regresi terpisah mencakup sesi modern, beberapa part dan box, pengiriman Ekspor, arsip, batch legacy, status campuran, dan tanggal lintas tengah malam. Eksekusi lokal berbagi CPU dan I/O dengan proses uji lain, sehingga angka dipakai sebagai indikasi lab.

| Pengukuran tambahan | Data dan hasil |
|---|---|
| MySQL 8.4.3, 100.000 baris per sumber | Median daftar periode penuh Audit Trail 19,35 → 7,52 detik dan Pengiriman 24,64 → 1,86 detik. Filter 1 hari Audit Trail 23,48 → 6,27 detik, Pengiriman 24,93 → 1,68 detik. Lima pengulangan per skenario, total dan kunci halaman cocok. Waktu lab bervariasi karena proses lain berjalan pada host Windows yang sama. |
| MySQL 8.4.3, pencarian dan halaman jauh, 100.000 baris | Median keyword Audit Trail 106,37 → 20,30 detik dan Pengiriman 32,66 → 4,16 detik. Halaman jauh Audit Trail 26,08 → 13,66 detik dan Pengiriman 17,38 → 3,81 detik. Lima pengulangan, total dan kunci pembatas halaman sama. Pencarian JSON global masih mahal. |
| MySQL 8.4.3, ringkasan historis, 100.000 baris | Sampel ringkasan terpisah Audit Trail 5,96 → 9,11 detik dan Pengiriman 1,02 → 1,95 detik. Total historis cocok. Waktu ringkasan mandiri ini lebih tinggi dalam pengukuran lab yang berbagi beban. Daftar Audit Trail sekarang menggunakan kembali total ringkasan untuk filter tanggal. Ringkasan menyeluruh masih perlu profiling sebelum memakai proyeksi histori persisten. |
| MySQL 8.4.3, 10.000 baris, ekspor paralel | Median daftar + ringkasan + operator Pengiriman 459 ms saat idle dan 521 ms saat proses lain menulis XLSX, naik sekitar 14%. Kedua kondisi menghasilkan 1.882 peristiwa, 112.920 PCS historis, satu operator. Satu klien daftar dan satu proses ekspor, lima pengulangan. |
| SQLite 3.53.2 berbasis file, 1.000.000 baris per sumber | Satu pengukuran setelah perbaikan untuk filter 15 Juli 2026. Audit Trail 9,49 detik dengan 2.507 aktivitas, Pengiriman 7,64 detik dengan 519 peristiwa. Kedua jumlah cocok dengan perhitungan independen dari pola fixture. Pengukuran MySQL skala ini dihentikan saat pembuatan fixture pada host lab berjalan terlalu lama. Perbandingan baseline MySQL dan SQLite dilakukan pada 100.000 baris. |
| Batas worksheet | 1.048.577 baris data sintetis, 3 kolom. Workbook selesai dalam 121,4 detik dan berukuran 16.234.131 byte. Zip dibuka ulang dan 1.048.579 baris, termasuk dua header, terhitung dari dua worksheet. Penulis memakai tambahan sekitar 0,3 MiB heap PHP. Uji ini mengukur penulis tanpa SQL. |
| Runtime | PHP 8.3.33, Laravel 12.53.0, Laravel Excel 3.1.67, PhpSpreadsheet 1.30.2, Node 22.23.2, Vite 7.3.7 dan MySQL lab 8.4.3. Konfigurasi antrean laporan memakai driver database khusus. |
| Chrome headless, HTTP loopback dan 10.000 baris per sumber | Audit Trail 326.744 → 194.945 byte HTML, 3.295 → 1.245 node DOM dan 50 → 0 modal. Median TTFB 2.828 → 2.239 ms, DOM interaktif 3.090 → 2.554 ms, 19 request termasuk aset. Pengiriman 93.007 byte dan 641 node tetap, median TTFB 2.510 → 2.086 ms, DOM interaktif 2.748 → 2.390 ms, 23 request termasuk aset. Tiga pengulangan, login melalui rute biasa, 50 aktivitas audit dan 15 peristiwa pengiriman. Uji viewport 390 piksel membuka rincian dengan Enter dan memastikan tautan kembali mempertahankan kata kunci. |

Regresi akhir Laravel lulus **901 tes dengan 10.443 assertion**. Seluruh 107 file tes dibagi ke tiga proses SQLite in-memory untuk eksekusi ulang. Suite awal menemukan tujuh kegagalan. Koreksi meliputi satu tanggal ekstra dalam seri throughput singkat, antarmuka detail Audit Trail dan dashboard yang dimuat saat dibuka, isolasi binder workbook, serta perbandingan seed sebelum/sesudah memakai model yang sama-sama sudah dibaca ulang dari penyimpanan. Regresi terarah setelah koreksi lulus 117 tes dengan 1.771 assertion.

Regresi terarah di MySQL 8.4.3 lulus 20 tes dengan 279 assertion. Runner memakai schema sintetis terpisah. Build Vite dan 192 tes frontend lulus. Sandbox Windows membatasi pembacaan fixture unduhan saat menjalankan PHPUnit, sehingga suite yang membaca XLSX dijalankan dengan lingkungan uji eksplisit di luar sandbox.

Log terukur tersedia di `storage/logs/perf-*.jsonl` pada workspace pengujian. File ini tidak mengandung log operasional atau payload produksi.

### Definisi dan konsistensi

- Audit Trail menampilkan satu aktivitas, bisa berisi beberapa rekaman. Filter tipe, aksi, petugas dan tanggal bisa cocok pada satu anggota, dan kata kunci pada anggota lain. Ekspor tanpa kata kunci mempertahankan aturan pemilihan rekaman individu. Ekspor dengan kata kunci menyertakan seluruh anggota aktivitas yang cocok. Urutan turun memakai waktu dan ID. Detail memuat snapshot lama/baru melalui rute berizin yang sudah ada. Render utama hanya memerlukan kolom ringkas.
- Satu baris Laporan Pengiriman adalah peristiwa. Lokal memakai sesi penyelesaian, batch legacy, atau satu withdrawal tanpa batch. Ekspor memakai satu pallet plan yang telah selesai. Tanggal Lokal memakai `completed_at` sesi bila ada, jika kosong memakai waktu withdrawal minimum. Tanggal Ekspor memakai `completed_at` pallet plan. Ringkasan historis tetap per lingkup, tabel memakai filter. PCS bersumber dari withdrawal aktual, item picking untuk fallback tanpa withdrawal, dan snapshot fulfillment Ekspor. Netto hanya menjumlahkan lini selesai, Redo dipisahkan. Satu baris box dapat merepresentasikan baris legacy dengan kuantitas pecahan. Indeks unik sesi dan box menjaga join picking dan withdrawal satu-ke-satu. Part dipisahkan secara biner untuk menjaga beda kapitalisasi. Rincian dipilih menurut kunci sumber sebelum join dan ekspor berurutan konsisten.
- Ekspor memakai snapshot baca sepanjang pekerjaan. MySQL/MariaDB memakai transaksi `REPEATABLE READ, READ ONLY` saat tidak ada transaksi aktif. Snapshot diambil saat job mulai, dengan filter saat pengguna mengajukan. Worker tidak mengambil kunci inventory. File diterbitkan setelah XLSX lengkap melalui rename di direktori privat yang sama. Audit tetap ditulis lengkap dalam transaksi asal.
- Penulis XLSX memakai string inline agar jumlah nilai unik tidak menentukan ukuran heap. PhpSpreadsheet membaca string inline sebagai objek teks, dengan isi yang sama saat dibuka di Excel. Header, tanggal, jenis data, judul tiga sheet pengiriman, dan freeze pane dipertahankan. Border per grup dan autosize pada ekspor Audit Trail dan Barang Masuk diganti lebar kolom tetap. Setiap sheet menulis maksimal 1.048.576 baris termasuk header, dengan header yang diulang di sheet lanjutan.

### Indeks

MySQL 8.4.3 `EXPLAIN ANALYZE` untuk lookup header audit legacy pada 100.000 log memilih range scan PRIMARY. Uji kandidat `(type, action, id)` masih memeriksa 50.000 baris melalui PRIMARY, median lookup 242 → 233 ms, dan waktu batch 250 insert 115 → 124 ms. DDL lab membutuhkan 3,8 detik. Kandidat tidak dimasukkan ke migration karena rencana tetap sama dan biaya tulis meningkat. Migration audit performa hanya menambah tabel baru `report_exports` dengan indeks owner/status dan kedaluwarsa. Tabel histori tetap memakai indeks yang ada.

## Inventaris dan checklist cakupan

`php artisan route:list --json` menghasilkan **299 rute dalam 46 kelompok aksi**, termasuk 8 rute antrean baru dan 3 rute closure framework. Semua kelompok dipetakan dan diperiksa secara statis pada entry point dan dependensi relevan. Tanda centang menunjukkan cakupan baca kode. Pengujian berukuran besar dicatat terpisah di tabel pengukuran.

| Cek | Grup aksi | Rute | Pemeriksaan dan hasil |
|---|---|---:|---|
| ✓ | AuditController | 3 | Daftar, dropdown petugas, detail dan ekspor dioptimalkan. |
| ✓ | AuthController | 3 | Login, logout, redirect/session, biaya tetap terhadap ukuran histori. |
| ✓ | Closure framework | 3 | Health check dan penyimpanan lokal framework. File antrean berada di direktori privat dengan unduhan melalui controller. |
| ✓ | DashboardController | 2 | Dashboard per lingkup, detail AJAX, KPI dan histori. Daftar detail dibatasi. Perbaiki bucket throughput periode singkat agar berhenti pada tanggal akhir filter sesuai tes regresi. Ekspor dashboard tetap materialisasi, dicatat di bawah. |
| ✓ | DeliveryAnnouncementController | 7 | Daftar dipaginasi. Audiens dan status di layanan bersama, tidak menggunakan cache lintas pengguna. |
| ✓ | DeliveryAssignController | 7 | Pencarian pallet, preview, assignment existing dan box baru. Kandidat memakai stok aktif, operasi tulis dan validasi kunci dipertahankan. |
| ✓ | DeliveryOrderController | 12 | Jadwal, input, approval, split, restore, arsip. Filter lock box di sisi SQL, risiko beban planner dicatat. |
| ✓ | DeliveryPickController | 18 | Start, verifikasi, scan final, penyelesaian, Redo, issue, lock dan cetak. Perhitungan exact, lock lingkup, dan audit transaksi dipertahankan. |
| ✓ | ExpiredBoxController | 10 | Expired, warning, QA, packing, penerimaan, trace dan print Lokal. Lihat temuan housekeeping. |
| ✓ | ExpiredBoxTransactionController | 5 | Review anggota, scan, tahap atomik dan print. Membaca anggota transaksi yang dipilih. |
| ✓ | ExpiredBoxWorkspaceController | 9 | Ekspor expired, proses multi-box dan trace. Daftar riwayat dipaginasi, mutasi lingkup berbeda. |
| ✓ | ExportCustomerController | 9 | Master Customer, opsi customer/alamat, arsip/restore. Daftar dipaginasi dan lookup dibatasi. |
| ✓ | ExportCustomerStockController | 7 | Reservasi customer, pengecualian, legacy review, link delivery. Tidak menyatukan stok customer ke cache global. |
| ✓ | ExportDeliveryPlanController | 13 | Daftar 15, formulir, template, impor Excel, revisi, cetak dan penghapusan. Impor memakai batas file/grid dan validasi sebelum transaksi. |
| ✓ | ExportFulfillmentActionController | 8 | Revisi, kurangi, siap, reopen, selesaikan dan batal. Checkout pengguna berisi revisi aktif pada alur ini. |
| ✓ | ExportFulfillmentController | 3 | Kalender satu bulan, antrean per delivery, rincian box 25. Risiko agregasi sebelum filter kalender dicatat. |
| ✓ | ExportMovePalletController | 4 | Lookup pallet/lokasi, pindah dengan klaim lokasi layanan. |
| ✓ | ExportNotFullController | 4 | Detail, persiapan, approval/reject, validasi persetujuan dan picking tetap. |
| ✓ | ExportPalletMergeController | 4 | Preview, merge dan hasil. Query/lock batch mengikuti pallet yang diseleksi. |
| ✓ | ExportPalletPlanController | 7 | Daftar 15, simulasi stok 100, simpan, konfirmasi dan reopen. Katalog dan pilihan lokasi merupakan kandidat payload besar. |
| ✓ | ExportPalletPrintController | 4 | Detail dan label pallet fisik/rencana, data dipilih per pallet. |
| ✓ | ExportPickingController | 6 | Picking helper, seek, scan, pengembalian. Ringkasan per pallet dan validasi stok dalam transaksi layanan. |
| ✓ | ExportPickingIssueController | 2 | Approval issue dan koreksi input. Kunci status dan data transaksi dipertahankan. |
| ✓ | ExportPlanPrintController | 3 | Cetak delivery, semua pallet atau satu pallet. Ukuran mengikuti dokumen yang dicetak. |
| ✓ | ExportReceivingTransactionController | 12 | Batch receipt, rekomendasi, start picking, legacy dan cetak. Data terikat batch/pallet. |
| ✓ | ExportStockAdminController | 11 | Detail, histori, koreksi, batas dan penghapusan pallet/box. Batch dan lock dipertahankan. |
| ✓ | ExportStockController | 4 | Daftar box/pallet dipaginasi, AJAX, ekspor dan label pemilik dioptimalkan. |
| ✓ | ExportStockReceivingController | 12 | Batch, scan part/box, process dan placement. Performa tertinggi bergantung jumlah anggota batch dan write lock. |
| ✓ | FeatureAccessController | 2 | Matriks dan versi izin. Hak ekspor job mengikuti grant unduh yang sama. |
| ✓ | MasterLocationController | 12 | Lokasi Lokal/Ekspor, pencarian, pagination, uniqueness dan okupansi. |
| ✓ | MergePalletController | 3 | Preview/search dan merge Lokal, operasi atomik pada pallet terpilih. |
| ✓ | MovePalletController | 3 | Pencarian dan relokasi Lokal. Validasi dan kunci lokasi. |
| ✓ | NotFullBoxRequestController | 5 | Pengajuan, antrean dan keputusan Lokal. Proses memilih berdasarkan konteks transaksi dan izin. |
| ✓ | PartSettingController | 7 | Master part, lookup, pemetaan dan arsip. Daftar dipaginasi dan riwayat dipertahankan. |
| ✓ | ProfileController | 2 | Pembacaan dan mutasi profil tunggal, audit. |
| ✓ | ReportController | 5 | Route lama shipment meneruskan ke service yang sama. Daftar/ekspor Barang Masuk Lokal dioptimalkan. |
| ✓ | ReportExportController | 8 | Pengajuan, status, retry dan unduhan privat untuk dua jenis ekspor. |
| ✓ | ShipmentReportController | 2 | Rincian dan ekspor satu peristiwa. Indeks masuk daftar didaftarkan melalui controller laporan. |
| ✓ | StockBoxMoveBatchController | 6 | Tujuan, preview dan konfirmasi Lokal/Ekspor. Validasi batch, locking dan snapshot audit. |
| ✓ | StockInputController | 9 | Form, barcode, lookup, label dan penerimaan, opsi dibatasi sesuai alur. |
| ✓ | StockOpnameController | 14 | Dua lingkup. Daftar dan histori dipaginasi, hasil XLSX bertahap, kontrol pembekuan dan idempotensi tetap. |
| ✓ | StockPalletLabelController | 2 | Label satu pallet dan tombol label, ukuran sesuai pallet. |
| ✓ | StockViewController | 14 | Halaman, API, histori, mutasi dan ekspor. Kurangi binding dan sort, materialisasi browser/Excel lama masih ada. |
| ✓ | StockWithdrawalController | 3 | Pembacaan stok, preview dan histori. Mutasi pengeluaran terjadi melalui picking. |
| ✓ | UserController | 7 | Daftar dan administrasi akun, search/pagination, deaktif alih-alih hapus histori. |
| ✓ | WarehouseReportController | 3 | Laporan receipt, stok, fulfillment dan return, total dan ekspor dioptimalkan. |

`BoxController` tidak mendapat rute dalam inventaris runtime. Tidak ditemukan rute ROP mandiri. Kesiapan stok, kekurangan part/box dan cadangan tercakup di stok, dashboard, delivery Lokal dan fulfillment Ekspor. Tidak ada API publik terpisah pada registrasi rute. Endpoint `api.locations.*` dan `api.stock.*` tercakup bersama pemilik controller. Import pengiriman adalah `export.delivery-plans.import-excel`. Unduhan yang diperiksa meliputi Audit Trail, shipment (daftar/rincian), Barang Masuk, records, operasional/dashboard, stok Lokal (tiga bentuk), Stok Ekspor, Stock Opname dua lingkup, template import, cetak palet/label, surat QA/packing, picklist PDF, dan cetak rencana/receipt/fulfillment.

### Proses latar belakang

| Cek | Proses | Jadwal dan pemeriksaan |
|---|---|---|
| ✓ | `delivery:expire-verifications` | Setiap menit, batch ID sesi, validasi ulang dan kunci lingkup sebelum batal. |
| ✓ | `expired-box:sync-statuses` | Setiap menit untuk Lokal dan Ekspor. Filter lingkup aktif dan pembekuan stok, chunk baca, proses mutasi hanya pada kandidat yang berubah. |
| ✓ | `expired-box:send-summary` | 07.00 WIB, ringkasan dua lingkup dan penerima supervisi. Pengiriman email production tidak dijalankan dalam lab. |
| ✓ | `reports:export-work`, `GenerateReportExport` | Worker opsional untuk antrean database khusus. Terverifikasi start, deduplikasi, kegagalan akses, retry, file privat dan otorisasi unduh ulang. |
| ✓ | `reports:export-prune` | Setiap jam dan dapat dijalankan manual. Tandai job kedaluwarsa, hapus file yang lewat retensi, bersihkan file sementara tertinggal. |
| ✓ | Command manual | `locations:sync`, purge penyelesaian, diagnosis Stock Input dan cek konkurensi dipetakan. Command housekeeping production tidak dijalankan. |

## Temuan tersisa dan batas verifikasi

| Area | Bukti dan pekerjaan tersisa | Status |
|---|---|---|
| Stock View Lokal lebih dari 100.000 box | `buildStockItems` masih membentuk satu himpunan kanonis dan menyusun daftar HTML serta semua istilah pencarian untuk browser. Optimasi binding, orphan dan sort sudah diterapkan. Tiga workbook stok Lokal menulis XLSX bertahap setelah koleksi sumber disusun. Mengganti bentuk sumber memerlukan kesetaraan case, legacy pallet, canonical box, filter riwayat dan pemilihan batch lintas halaman sebelum pagination server diterapkan. | Temuan sebagian diperbaiki. Uji skala dan perubahan dataset browser tertunda |
| Dashboard, laporan operasional, dan kalender fulfillment | `OperationalDashboardService::rows` dan `OperationalReportService::build` masih mengumpulkan dataset ekspor. Transisi ke streaming perlu mempertahankan semua sheet analitik, kelompok waktu dan total per lingkup. Kalender fulfillment membatasi satu bulan pada query overview, volume terbesar per bulan belum tersedia untuk profiling. | Diperiksa. Optimasi lanjutan belum terverifikasi |
| Pencarian substring dan halaman jauh | JSON bersarang dan pencarian literal pada audit secara global tetap membaca dokumen relevan. `LIKE '%…%'` dan exact offset memiliki biaya tumbuh dengan histori. Uji kandidat indeks audit tidak menunjukkan perubahan rencana. | Diperiksa. Biaya tersisa |
| Stock Opname | Writer eksisting dibatasi kamus string. Sesi yang melampaui batas Excel memakai writer pembagi worksheet. Snapshot awal/akhir, agregat per part dan transaksi freeze perlu benchmark terpisah pada salinan yang merepresentasikan stok aktif. | Diperbaiki. Eksekusi sesi Stock Opname di atas batas satu sheet belum terverifikasi |
| Picking, lokasi, expiry | Planner mengelompokkan kandidat, lalu mencoba kombinasi jumlah utuh. Perubahan algoritma dapat memengaruhi urutan FIFO dan pemenuhan exact. Scheduler Lokal membaca kandidat dalam 500 baris dan mengunci hanya saat status perlu berubah. Status dan ambang umur kalendar tidak diubah tanpa data uji skala dan rekonsiliasi. | Diperiksa. Uji beban transaksi belum terverifikasi |
| Shared cache dan frontend | Role diputuskan pada layanan akses, layout memiliki cache 30 detik untuk badge nonotorisasi. Audit/Shipment tidak memakai cache data historis lintas pengguna. Loader laporan sudah membatalkan request yang diganti dan menolak respons lama. TTFB dan DOM sudah dibandingkan dengan Chrome headless 10.000 baris. Transfer XLSX di jaringan dan TTFB browser pada volume production belum diukur. | Diperiksa dan terukur di loopback |
| Infrastruktur production | Docker CLI tidak tersedia dalam checkout ini. Konfigurasi contoh menggunakan queue database, template deployment menyebut worker opsional, dan versi MySQL lab 8.4.3. Jumlah baris production, log proxy/worker, waktu jaringan, disk tmp, topologi storage dan waktu lock di production tidak diukur. | Terhambat oleh ketiadaan akses production dalam ruang lingkup |

## Menjalankan ulang dan menerapkan di staging

```powershell
php -d memory_limit=768M scripts/benchmark-performance.php 100000 5
php -d memory_limit=768M scripts/benchmark-performance.php 2000 3 audit
php -d memory_limit=768M scripts/benchmark-performance.php 2000 3 shipment
php -d memory_limit=128M scripts/benchmark-performance.php 1048577 1 workbook
php -d memory_limit=768M scripts/benchmark-performance.php 100000 5 '' mysql-lab
php -d memory_limit=512M scripts/benchmark-performance.php 100000 5 index mysql-lab
php -d memory_limit=256M scripts/benchmark-performance.php 10000 5 concurrent mysql-lab
$env:WHFG_PERF_CASES = 'audit-list-day,shipment-list-day'
php -d memory_limit=384M scripts/benchmark-performance.php 1000000 1 '' sqlite-file
Remove-Item Env:WHFG_PERF_CASES
php vendor/bin/phpunit
node --test tests/Frontend/*.test.js
npm run build
```

Mode `mysql-lab` membutuhkan instance khusus MySQL pada loopback port 43389 dengan datadir terpisah. Skrip tidak memakai kredensial aplikasi, membuat nama schema acak berawalan `whfg_perf_`, lalu menghapus schema miliknya. Jalankan baseline dari kode `90ebe6d` menggunakan skrip dan dataset yang sama di lingkungan terisolasi. Mode `concurrent` memakai satu proses ekspor dan satu proses daftar laporan pada schema sintetis yang sama. Mode `workbook` memverifikasi penulis dan pembagian worksheet tanpa database. Mode `sqlite-file` memakai file sementara agar fixture skala besar tidak harus muat di RAM. `WHFG_PERF_CASES` membatasi pengukuran ke skenario yang disebutkan.

1. Di staging, terapkan migration `2026_12_22_000002_create_report_exports` setelah backup dan verifikasi status migration. Legacy download tetap berfungsi dengan `REPORT_EXPORT_QUEUE_ENABLED=false`.
2. Sediakan satu worker khusus yang disupervisi untuk membatasi konkurensi. Worker dan web perlu memakai database/cache yang sama serta volume privat yang sama untuk `storage/app/private/report-queue`. Sisakan kapasitas disk untuk XML sementara dan XLSX akhir. Pada Linux, jalankan worker dengan dukungan PCNTL untuk timeout. Timeout 900 detik dan `retry_after` 960 detik pada koneksi antrean khusus.
3. Di staging, aktifkan `REPORT_EXPORT_QUEUE_ENABLED=true`, perbarui cache konfigurasi sesuai deployment, lalu jalankan `php artisan reports:export-work`. Tombol persiapan latar belakang tersedia setelah heartbeat worker tercatat. Pembatalan request HTTP daftar tidak memengaruhi job. Status tersedia melalui tautan setelah pengajuan. File dapat diunduh ulang selama 24 jam dan retry tersedia selama catatan gagal masih berlaku. Scheduler menjalankan `reports:export-prune` setiap jam.
4. Cocokkan hasil tiga sheet dengan data acuan pada role supervisi, akses yang dicabut, scope Lokal/Ekspor, serta request laporan normal ketika worker berjalan. Pantau durasi antrean, durasi query, penggunaan disk, CPU, RAM dan latensi laporan. Hasil lab tidak memberi batas waktu aman untuk perangkat dan volume staging yang berbeda.
5. Untuk rollback, nonaktifkan flag dan pertahankan worker sampai antrean selesai atau sudah ditangani. Bersihkan file dengan `reports:export-prune` sesuai retensi dan verifikasi antrean kosong. Pulihkan patch performa sebagai satu unit setelah membedakan perubahan pengguna pada branch. Migration antrean reversibel. Rollback tabel menghapus status permintaan antrean, sehingga dilakukan setelah status dan file tidak diperlukan lagi. Audit, delivery dan inventory berada pada tabel asal.
