# Tahap 4 — Redis opsional untuk cache tampilan

## Produksi tanpa Redis

Pertahankan konfigurasi cache yang sudah berjalan. Jika `CACHE_STORE=database`,
biarkan `READ_CACHE_STORE` tidak diisi atau gunakan `READ_CACHE_STORE=database`.
Layanan Redis tidak diperlukan. Semua optimasi tahap 1–3 tetap tersedia.
Tahap ini tidak menambah migrasi dan tidak mengubah sesi, antrean, scheduler
atau penguncian transaksi stok.

Pada rilis baru, jalankan `composer install --no-dev --optimize-autoloader`
di lingkungan build aplikasi sesuai [prosedur deployment](../DEPLOYMENT.md).
Paket Predis sudah tercantum di composer.lock. Tidak perlu memasang ekstensi
phpredis. Setelah konfigurasi dibangun ulang, periksa store aktif dengan
`docker exec fifowhfg_app php artisan read-cache:check`.

## Bila Redis sudah tersedia

1. Gunakan instance Redis mandiri yang dapat dijangkau aplikasi. Jika memakai
   Docker, hubungkan layanan Redis ke jaringan internal aplikasi. Gunakan
   nama layanan sebagai host. Alamat 127.0.0.1 dari container aplikasi hanya
   menunjuk ke container itu sendiri. Tidak perlu menerbitkan port Redis ke
   internet. Konfigurasi layanan dikelola di luar repositori ini.
2. Tetapkan koneksi di lingkungan web, worker dan scheduler. Contoh berikut
   mengasumsikan nama layanan `redis-display` dan database logis 2 tersedia.
   Sesuaikan dengan layanan yang digunakan. Simpan kata sandi pada pengelola
   secret atau lingkungan server. Gunakan `READ_REDIS_USERNAME` bila diperlukan.
   Gunakan awalan `tls://` pada host untuk koneksi TLS. Pertahankan
   `READ_CACHE_STORE` lama sampai pemeriksaan berhasil.

   ```dotenv
   READ_REDIS_HOST=redis-display
   READ_REDIS_PORT=6379
   READ_REDIS_DB=2
   READ_REDIS_PREFIX=whfg-prod-display-v1:
   READ_REDIS_CONNECT_TIMEOUT=0.25
   READ_REDIS_IO_TIMEOUT=0.5
   ```

3. Bangun ulang konfigurasi lalu uji koneksi dari aplikasi.

   ```bash
   docker exec fifowhfg_app php artisan config:cache
   docker exec fifowhfg_app php artisan read-cache:check --redis
   ```

   Perintah memakai kunci acak berumur 15 detik. Perintah memeriksa penulisan,
   pembacaan banyak kunci, TTL Redis, lock eksklusif, pelepasan lock dan
   penghapusan kunci uji. Kode keluar 1 menandakan kegagalan. Tidak ada
   pengosongan seluruh cache. Jika gagal, pertahankan konfigurasi lama.
4. Bila berhasil, tetapkan hanya `READ_CACHE_STORE=read_redis`. Biarkan
   `CACHE_STORE`, `REDIS_CLIENT`, `SESSION_DRIVER` dan `QUEUE_CONNECTION`
   seperti sebelumnya. Bangun ulang konfigurasi, muat ulang proses berumur
   panjang dan jalankan `php artisan read-cache:check` di container aplikasi.
   Pastikan nama store yang ditampilkan adalah `read_redis` dan cache aktif.
   Uji perubahan master pada pengguna kedua dan bandingkan dashboard dengan
   rincian. Lakukan perpindahan store untuk seluruh proses dalam satu rilis.

## Gangguan dan pemulihan

Jika koneksi gagal, ReadCache mencatat peringatan sekali per request atau job
dan membaca data dari sumber. Request berikutnya mencoba Redis kembali.
Pemeriksaan stok, FIFO, hak akses dan transaksi tetap memakai sumber langsung.
Kesalahan kueri sumber tetap diteruskan. Batas waktu dalam detik berlaku per
operasi koneksi dan I/O, bukan batas durasi seluruh request.

Jika invalidasi sesudah commit gagal, data tampilan lama dapat bertahan sampai
TTL modul berakhir. Untuk pemulihan setelah gangguan, gunakan prefix tampilan
baru sebelum mengaktifkan ulang Redis. Jangan memakai prefix yang sama untuk
staging dan produksi. Hindari `FLUSHDB` dan `cache:clear` pada store bersama.

Untuk segera melewati cache tampilan, atur `READ_CACHE_ENABLED=false`, bangun
ulang konfigurasi dan muat ulang proses terkait. Untuk kembali ke store lama,
kembalikan `READ_CACHE_STORE` dan pengaturan sebelumnya. Jika store lama
masih memiliki data sebelum perpindahan, tunggu TTL terpanjang sejak terakhir
dipakai sebelum mengaktifkan kembali cache tampilan.

## Pengukuran lokal, 2 Januari 2027

Laravel melalui kernel HTTP, SQLite dalam memori, 500 master part sintetis,
pengguna admin, sesi array dan Redis lokal sementara dengan autentikasi.
Setiap rute dipanggil enam kali. Tabel menunjukkan jumlah kueri SQL per
pengulangan dan median lima pengulangan setelah pengisian awal. Kolom awal
diukur pada revisi d3321e1. Kedua store sesudah perubahan diukur dalam
satu proses yang sama.

| Rute | SQL awal | SQL database | SQL Redis | Database (ms) | Redis (ms) |
|---|---:|---:|---:|---:|---:|
| Dashboard JSON | 1 | 1 | 0 | 18,61 | 18,59 |
| Pengumuman Stock Opname | 1 | 1 | 0 | 2,81 | 2,55 |
| Form rencana delivery Ekspor | 4 | 4 | 1 | 110,60 | 92,91 |
| Ringkasan Pengiriman | 1 | 1 | 0 | 5,31 | 7,18 |

Redis mengurangi pembacaan SQL pada empat rute ini. Pengukuran tidak
membuktikan bahwa setiap halaman lebih cepat. Tidak ada simulasi beban
serentak atau latensi jaringan produksi. Ukur kembali di staging sebelum
memilih store untuk produksi.

Saat server Redis uji dihentikan, pemeriksaan mengembalikan kode 1. Keempat
rute tetap mengembalikan HTTP 200. Perubahan master part dalam transaksi
dapat disimpan dan dibaca kembali. Pemeriksaan berhasil setelah server uji
dinyalakan kembali.

Pengujian integrasi di `tests/Feature/DisplayRedisTest.php` menggunakan
`WHFG_TEST_REDIS=1`, `READ_CACHE_STORE=read_redis` dan server khusus uji di
127.0.0.1. Gunakan SQLite dalam memori. Setiap tes memakai prefix terpisah
karena rollback SQL tidak menghapus kunci Redis.

Hasil uji regresi lokal dengan SQLite dalam memori

| Skenario | Tes lulus | Pemeriksaan |
|---|---:|---:|
| Sebelum perubahan | 57 | 876 |
| Sesudah perubahan dengan konfigurasi awal | 57 | 876 |
| Regresi lebih luas tanpa server Redis | 170 | 2.930 |
| Regresi dengan server Redis uji | 61 | 904 |

Cakupan tes saling beririsan. Pengujian mencakup perubahan master setelah
commit, rollback, pemisahan hasil per peran, masa berlaku, scheduler expired,
Stock Opname, tampilan stok dan laporan. Pembuatan cache konfigurasi dengan
store database, pemeriksaan Redis sebelum aktivasi, perpindahan store dan
pemeriksaan sesudah aktivasi berhasil dalam lingkungan uji terpisah.
