# Cache tampilan STOK WHFG

Verifikasi lokal 1 Januari 2027. Konfigurasi berada di
[config/read_cache.php](../../config/read_cache.php). Nilai bawaan berfungsi
dengan tabel Laravel cache dan cache_locks yang sudah ada. Tidak ada migrasi baru.
Mulai tahap 4, tersedia [Redis opsional khusus tampilan](redis-display.md).
Tanpa Redis, pertahankan pengaturan yang sudah berjalan.

## Konfigurasi

| Variabel | Bawaan | Cakupan |
|---|---:|---|
| READ_CACHE_ENABLED | true | Sakelar seluruh cache tampilan |
| READ_CACHE_STORE | mengikuti CACHE_STORE | Store Laravel khusus tampilan jika diisi |
| READ_CACHE_PARTS | 3600 | Pilihan part, kapasitas dan nomor dokumen |
| READ_CACHE_CUSTOMERS | 1800 | Pilihan customer aktif dan alias |
| READ_CACHE_LOCATIONS | 3600 | Kode lokasi Lokal atau Ekspor untuk filter expired |
| READ_CACHE_SIDEBAR | 30 | Jumlah notifikasi yang diizinkan |
| READ_CACHE_DASHBOARD | 15 | Ringkasan per peran, termasuk grafik analitik |
| READ_CACHE_SHIPMENTS | 30 | Ringkasan Laporan Pengiriman per lingkup |
| READ_CACHE_OPERATORS | 300 | Pilihan operator Laporan Pengiriman |
| READ_CACHE_NOTICES | 2 | Pengumuman Stock Opname, maksimum 2 detik. Store database langsung membaca sumber |
| READ_CACHE_EXPIRY | 45 | Waktu berlaku penanda sinkronisasi Lokal berhasil, maksimum 60 detik |

Durasi dalam detik. Nilai 0 menonaktifkan cache modul. Tidak perlu mengubah
SESSION_DRIVER, CACHE_STORE, queue atau mekanisme penguncian Stock Input.
Gunakan store bersama dan CACHE_PREFIX yang unik per environment. Jangan berbagi
store lokal antarproses dengan asumsi data akan ikut diperbarui di mesin lain.

## Cara kerja

- Izin, status aktif user, HTML dan waktu server diperiksa atau dibentuk
  per request. Tombol Perbarui dashboard memaksa hitung ulang agregat.
  Detail dashboard, riwayat audit, ekspor, posisi fisik, ketersediaan lokasi,
  pemilihan FIFO, pemeriksaan expired dan validasi scan tetap membaca sumber.
- ReadCache menyimpan versi kelompok bersama setiap hasil. Perubahan master,
  pengumuman dan aktivitas terkait mengganti versi setelah commit. Hasil
  yang selesai dihitung setelah versi berubah tak akan dipakai pada pembacaan
  berikutnya. Rollback tidak mengubah versi. Dashboard memiliki maksimal 256
  slot per prefix. Kecocokan filter lengkap diperiksa untuk setiap slot.
- Pengisian katalog dokumen, dashboard, ringkasan pengiriman, operator dan
  penanda expired memakai lock sementara. Sesudah dua detik menunggu lock
  atau jika store bermasalah, aplikasi mencoba membaca sumber langsung.
  Kesalahan query sumber diteruskan. Jangan mengandalkan data cache untuk
  memutuskan transaksi. Perubahan melalui SQL langsung atau kegagalan
  invalidasi dapat membuat tampilan tertinggal sampai TTL habis.
- Scheduler harus tetap berjalan setiap menit. Perintah expired-box:sync-statuses
  tetap menjalankan pemeriksaan meski ada penanda baru. Dashboard menjalankan
  pemeriksaan Lokal bila penanda tidak tersedia. Sinkronisasi yang dilewati
  karena Stock Opname tidak membuat penanda berhasil.
- Pengumuman tetap mengecek setiap 4 detik di tab aktif. Fokus dan perubahan
  visibilitas yang terjadi dalam 500 milidetik digabungkan. Aplikasi membaca
  sesi dan pengumuman dalam satu kueri, ditambah satu kueri bila sesi berjalan.

## Deployment dan pemulihan

1. Ikuti [prosedur deployment](../DEPLOYMENT.md). Pastikan config, route dan view
   cache dibangun setelah konfigurasi final. Muat ulang proses berumur panjang.
   Periksa OPcache pada PHP yang melayani HTTP. Konfigurasi CLI dapat berbeda.
2. Sertakan public/.htaccess, public/vendor, public/build, public/audio dan
   aset CSS/JS. Apache dengan mod_headers dan izin override menerapkan satu
   tahun untuk aset hasil build ber-hash serta CSS, JS dan MP3 dengan parameter
   versi numerik. Pertahankan pembaruan mtime saat isi file berubah. Untuk
   Nginx atau proxy, terapkan kebijakan setara hanya pada aset statis berversi.
   Pertahankan header private, no-store pada respons dinamis terkait.
3. Uji dua pengguna, perbarui master dan periksa pilihan di tab kedua. Uji
   pengumuman, mulai, jeda, lanjut serta pembekuan stok di staging. Bandingkan
   dashboard dan detail setelah transaksi. Ukur waktu respons, kueri dan
   kegagalan store pada jam sibuk, termasuk ketika cache masih kosong.
4. Bila bermasalah, atur READ_CACHE_ENABLED=false atau TTL modul menjadi 0.
   Bangun ulang config cache dan muat ulang proses. Sebelum mengaktifkan kembali
   setelah edit langsung, tunggu TTL lama habis atau hapus hanya kunci berawalan
   whfg:read:v1: di bawah prefix aplikasi. Jangan mengosongkan seluruh store
   karena lock dan job lain dapat ikut terdampak.

## Perbandingan lokal

Pengukuran melalui kernel HTTP Laravel dalam satu proses PHP 8.3.33, database
SQLite di memori dengan 500 master part sintetis, user Admin yang sudah
terautentikasi, session array, tanpa data histori atau stok operasional.
Setiap rute dipanggil enam kali dengan parameter sama. Kolom pengulangan
memakai lima request sesudah request pertama. Hitungan mencakup SQL untuk
cache database. Waktu boot proses, transfer jaringan dan rendering browser
tidak diukur.

| Rute | SQL awal sebelum | SQL awal sesudah | SQL ulang sebelum | SQL ulang sesudah |
|---|---:|---:|---:|---:|
| Dashboard analitik JSON semua lingkup | 22 | 28 | 22 | 1 |
| Pengumuman Stock Opname tanpa sesi | 2 | 1 | 2 | 1 |
| Form rencana delivery Ekspor | 16 | 19 | 9 | 4 |
| Ringkasan laporan Pengiriman | 1 | 7 | 1 | 1 |

Biaya awal mencakup penguncian dan pengisian cache. Pada pengulangan laporan,
satu kueri cache menggantikan satu agregasi histori. Manfaat durasi pada
histori besar perlu diukur di staging. Jumlah kueri yang lebih kecil tidak
menjamin formulir lebih cepat karena HTML dan data untuk browser tetap dibuat.

Dalam simulasi terpisah untuk menyusun bagian customer pada snapshot
penyelesaian Ekspor, relasi pemilik sudah dimuat seperti pada contents().
Untuk 1, 36 dan 100 box, sebelumnya terukur 5, 180 dan 500 kueri. Sesudah
perubahan, masing-masing memerlukan 2 kueri untuk skema dan customer tujuan.
Pengukuran ini tidak mencakup pemuatan relasi awal, pemeriksaan kelayakan
tiap box, perubahan stok atau keseluruhan proses pengiriman.

## Pemeriksaan akhir

Setelah semua tes selesai, kode akhir diuji lagi dengan READ_CACHE_ENABLED
mati dan aktif bergantian, dalam proses yang sama, dengan store database dan
fixture yang sama. Median berikut memakai sembilan pasang request setelah
pemanasan. Pembacaan pengumuman sudah memakai UNION ALL pada kedua jalur.

| Rute | Cache mati | Cache aktif |
|---|---:|---:|
| Dashboard analitik JSON | 127,60 ms | 68,23 ms |
| Form rencana delivery Ekspor | 419,85 ms | 322,73 ms |
| Pengumuman Stock Opname | 11,90 ms | 11,02 ms |
| Ringkasan Pengiriman | 31,25 ms | 29,94 ms |

Angka ini mengisolasi pengaruh sakelar cache pada kode akhir. Waktu absolut
bervariasi dengan beban Windows dan OneDrive. Selisih kecil untuk pengumuman
dan laporan belum membuktikan dampak pada volume produksi.

- SQLite di memori lulus 947 tes Laravel dengan 13.131 pemeriksaan.
- MySQL 8.4.3 terisolasi lulus 20 tes dengan 370 pemeriksaan.
- Sebanyak 213 tes frontend lulus sebelum dan sesudah perubahan. Build Vite
  serta artisan optimize berhasil di direktori terpisah. OPcache CLI diuji
  khusus pada proses regresi akhir tanpa perubahan konfigurasi sistem.
- Apache 2.4 lokal dengan mod_headers mengirim immutable untuk JS dan audio
  berversi serta aset build ber-hash. JS tanpa versi, index.php dan URL
  berkas hilang yang diteruskan ke aplikasi tidak menerima header itu.

Tes khusus ada di [ReadCacheTest.php](../../tests/Feature/ReadCacheTest.php).
Pada baseline, tiga tes DashboardStockSummaryTest masih mencari stats milik
dashboard per peran. Pemeriksaan pallet, box, PCS dan jumlah part kini membaca
stockTotals untuk lingkup domestic yang benar-benar ditampilkan Admin.
