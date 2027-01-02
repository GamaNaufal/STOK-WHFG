# Deployment Guide

Gunakan bagian [Update rutin production dengan Docker](#update-rutin-production-dengan-docker)
untuk aplikasi yang sudah berjalan. Untuk production existing dengan migration
sampai 15 Oktober 2026, gunakan [panduan upgrade](PRODUCTION_UPGRADE_FROM_2026_10_15.md).
Pertahankan database, .env dan APP_KEY existing. Jangan menjalankan key:generate
atau membuat ulang database sebagai bagian upgrade.
Hasil pemeriksaan rilis terbaru dan prasyarat yang belum selesai tercatat di
[kesiapan production 24 November 2026](PRODUCTION_READINESS_2026-11-24.md).

## Update rutin production dengan Docker

Untuk cache tampilan, ikuti [pengaturan dan verifikasi cache](performance/read-cache.md).
Gunakan pengaturan yang sama pada web, worker dan scheduler.
Redis opsional. Pada rilis tahap 4, pasang dependensi dari composer.lock
terbaru di lingkungan aplikasi, termasuk Predis. Lihat [langkah produksi
dengan dan tanpa Redis](performance/redis-display.md).

Acuan ini memakai checkout host `/home/ygisys/www/fifowhfg/STOK-WHFG` dan
container aplikasi `fifowhfg_app` dengan direktori aplikasi `/var/www/html`.
Gunakan SHA commit yang disetujui untuk rilis saat itu.

### 1. Periksa checkout

Jalankan terpisah dan periksa keluarannya. Jika ada perubahan lokal, selesaikan
atau simpan perubahan tersebut sebelum update.

```bash
cd /home/ygisys/www/fifowhfg/STOK-WHFG
git status --short
```

### 2. Backup, pasang rilis, dan periksa status migrasi

Jika `composer.lock` berubah, siapkan dependensi dari lockfile rilis pada
lingkungan build dengan PHP dan ekstensi yang sama dengan container aplikasi.
Jalankan `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction`
dan `composer check-platform-reqs --no-dev`. Sertakan hasil instalasi
`vendor/` bersama kode rilis. Simpan kode dan dependensi versi sebelumnya
sebagai satu unit untuk pemulihan. Jangan menjalankan `composer update` di
produksi. Jika instalasi dilakukan langsung pada volume aplikasi, jalankan
langkah Composer setelah checkout saat aplikasi dalam mode pemeliharaan.

Pemeriksaan setelah checkout mencocokkan versi paket produksi pada
lockfile dengan autoloader container. Jika ada perbedaan, perbaiki instalasi
atau kembalikan kode beserta dependensi versi sebelumnya sebelum mengaktifkan
aplikasi. Pembaruan keamanan Excel dan Laravel ini tidak menambah migrasi.

Isi SHA rilis dan parameter MySQL yang dipakai container aplikasi sebelum
menjalankan blok ini. MySQL meminta kata sandi secara interaktif. Jalankan dari
terminal Bash agar subshell bisa berhenti saat satu perintah gagal dan sesi SSH
tetap terbuka. `test -s` memeriksa autoloader, file backup, dan manifest build.

```bash
(
  set -euo pipefail
  cd /home/ygisys/www/fifowhfg/STOK-WHFG

  RELEASE='ISI_SHA_COMMIT_RILIS'
  BACKUP_DB_HOST='ISI_HOST_MYSQL_PRODUCTION'
  BACKUP_DB_PORT=3306
  BACKUP_DB_USER='ISI_USER_BACKUP'
  BACKUP_DB_NAME='ISI_NAMA_DATABASE_PRODUCTION'

  git --no-pager log -1 --oneline
  git fetch origin
  git branch -r --contains "$RELEASE"

  node --version
  npm --version
  docker exec fifowhfg_app test -s /var/www/html/vendor/autoload.php

  docker exec fifowhfg_app php artisan down

  umask 077
  BACKUP="$(mktemp -d "$HOME/stok-whfg-backup-XXXXXXXX")"
  git rev-parse HEAD > "$BACKUP/commit.txt"
  cp -p .env "$BACKUP/.env"
  echo "Backup $BACKUP"

  docker run --rm -it --network host --user "$(id -u):$(id -g)" \
    -v "$BACKUP:/backup" mysql:8.0 mysqldump \
    --host="$BACKUP_DB_HOST" --port="$BACKUP_DB_PORT" \
    --user="$BACKUP_DB_USER" --password \
    --single-transaction --quick --no-tablespaces --column-statistics=0 \
    --set-gtid-purged=OFF --hex-blob \
    --result-file=/backup/laravel.sql "$BACKUP_DB_NAME"

  test -s "$BACKUP/laravel.sql"
  ls -lh "$BACKUP/laravel.sql"
  tail -n 3 "$BACKUP/laravel.sql"

  git switch --detach "$RELEASE"
  git --no-pager log -1 --oneline

  # Pastikan vendor dari rilis ini sudah terpasang sebelum melanjutkan.
  docker exec -w /var/www/html fifowhfg_app php -r '
    require "vendor/autoload.php";
    $lock = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR);
    foreach ($lock["packages"] as $package) {
        $name = $package["name"];
        if (!Composer\InstalledVersions::isInstalled($name)
            || Composer\InstalledVersions::getPrettyVersion($name) !== $package["version"]) {
            fwrite(STDERR, "Versi paket tidak sesuai untuk ".$name.PHP_EOL);
            exit(1);
        }
    }
  '

  npm ci
  npm run build
  docker exec fifowhfg_app test -s /var/www/html/public/build/manifest.json

  docker exec fifowhfg_app php artisan config:clear
  docker exec fifowhfg_app php artisan route:clear
  docker exec fifowhfg_app php artisan view:clear
  docker exec fifowhfg_app php artisan migrate:status
)
```

### 3. Selesaikan update

Cocokkan daftar `Pending` dengan migrasi rilis. Jika semua migrasi sudah
`Ran`, lewati baris `migrate --force`. Jika ada migrasi pending di luar
rilis yang sedang dipasang, periksa statusnya sebelum melanjutkan.

```bash
(
  set -euo pipefail

  docker exec fifowhfg_app php artisan migrate --force
  docker exec fifowhfg_app php artisan migrate:status

  docker exec fifowhfg_app php artisan inventory:unification-check
  docker exec fifowhfg_app php artisan health:concurrency

  docker exec fifowhfg_app php artisan config:cache
  docker exec fifowhfg_app php artisan route:cache
  docker exec fifowhfg_app php artisan view:cache

  docker exec fifowhfg_app php artisan up
)
```

Jika satu langkah gagal setelah `artisan down`, periksa error dan status rilis
sebelum menjalankan `artisan up`. Setelah aplikasi aktif, uji fitur yang
berubah pada rilis tersebut.

## Target: Ubuntu VPS (Nginx/Apache)

### 1. Server Preparation

- Install: PHP sesuai composer.lock (minimal 8.2), Composer, MySQL, Nginx/Apache.
- Untuk build Vite 7 pada lockfile saat ini: Node.js ^20.19.0 atau >=22.12.0.
- Enable extensions: pdo_mysql, mbstring, zip, intl, gd.

### 2. Deploy Code

- Clone repo dari GitHub ke `/var/www/your-app`.
- `composer install --no-dev --optimize-autoloader`
- `npm ci` lalu `npm run build`

### 3. Environment

- Copy `.env.example` → `.env`.
- Set `APP_ENV=production`, `APP_DEBUG=false`.
- Set database production.
- `php artisan key:generate`

### 4. Database

- `php artisan migrate --force`

### 5. Permission

- `storage` dan `bootstrap/cache` writable.

### 6. Queue & Scheduler

- Queue worker (opsional): `php artisan queue:work --tries=3`
- Scheduler: Cron `* * * * * php /var/www/your-app/artisan schedule:run`

### 7. SSL

- Rekomendasi: Let’s Encrypt (certbot).
- Force HTTPS pada web server.

## Target: Shared Hosting

1. Upload aplikasi (public ke web root).
2. Pastikan `index.php` menunjuk ke `bootstrap`.
3. Install dependency via SSH atau upload vendor build.
4. Set `.env` di luar public.
5. Build assets sebelum upload.
6. Jalankan migrate via SSH.

## Hardening

- `APP_DEBUG=false`
- Disable directory listing
- Pastikan `.env` tidak dapat diakses publik
- Gunakan SSL dan secure cookies
