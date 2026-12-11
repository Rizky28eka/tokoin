# Pemasangan Tokoin di VPS (tanpa Docker)

Panduan untuk orang yang memasang. Satu pemasangan melayani **satu toko**. Repositori ini hanya menyediakan kode, CI, dan panduan ini;
pemasangan di VPS dikerjakan pemilik secara manual. Tidak ada rahasia, kunci, atau data nyata yang boleh masuk repositori.

Yang sudah dibuktikan dan yang belum ditandai jelas di bagian **Status bukti** di bawah. Bacalah sebelum memasang.

## 1. Kebutuhan

| Kebutuhan | Keterangan |
| --- | --- |
| Server Linux (Ubuntu/Debian) | 1 vCPU dan 1 GB RAM cukup untuk satu toko; disk lebih penting untuk cadangan |
| Nginx | menyajikan aplikasi (berkas statis) dan meneruskan `/api` ke PHP-FPM |
| PHP 8.4 + PHP-FPM | ekstensi: `bcmath ctype curl fileinfo gd intl mbstring openssl pdo_mysql tokenizer xml zip` |
| MySQL 8.4 | satu basis data dan satu pengguna khusus; jangan memakai `root` untuk aplikasi |
| Composer | memasang dependensi PHP |
| Node.js 24 + npm | hanya untuk membangun frontend; boleh dikerjakan di komputer pengembang lalu `frontend/dist` disalin |
| Domain dengan HTTPS | wajib: kamera (pemindai barcode), Web Bluetooth (printer), dan service worker (mode offline) hanya jalan lewat HTTPS |

## 2. Pengguna, folder, kode

```bash
adduser --system --group --home /var/www/tokoin tokoin
git clone <alamat repositori> /var/www/tokoin/app        # atau salin berkasnya
cd /var/www/tokoin/app/backend
composer install --no-dev --optimize-autoloader --no-interaction
cd ../frontend && npm ci && npm run build                 # hasil: frontend/dist
chown -R tokoin:www-data /var/www/tokoin
chmod -R ug+rwX /var/www/tokoin/app/backend/storage /var/www/tokoin/app/backend/bootstrap/cache
```

## 3. Basis data

```sql
CREATE DATABASE tokoin CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'tokoin'@'localhost' IDENTIFIED BY '<kata sandi acak, simpan di pengelola kata sandi>';
GRANT ALL PRIVILEGES ON tokoin.* TO 'tokoin'@'localhost';
```

Hak `ALL` pada basis data aplikasi diperlukan untuk migrasi. Setelah migrasi selesai, tabel `audit_logs` sebaiknya dibatasi lebih jauh
(lihat U112 di `implementasi.md`); itu belum dikerjakan.

## 4. Konfigurasi `.env` produksi

Salin `backend/.env.example` menjadi `backend/.env` (berkas ini **tidak** dilacak git) lalu ubah nilai berikut. Jangan menaruh nilai nyata di
`.env.example`.

```ini
APP_ENV=production
APP_DEBUG=false
APP_KEY=                      # isi dengan: php artisan key:generate --force
APP_URL=https://toko.contoh.id
TRUSTED_PROXIES=127.0.0.1     # alamat Nginx; tanpa ini HTTPS di belakang proxy tidak terbaca dan IP pelanggan salah
CORS_ALLOWED_ORIGINS=         # kosong bila aplikasi dan API satu domain (disarankan)
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=tokoin
DB_USERNAME=tokoin
DB_PASSWORD=                  # isi dari pengelola kata sandi
CACHE_STORE=database
QUEUE_CONNECTION=database
SESSION_DRIVER=database
```

Pembatasan laju dan cache katalog publik memakai `CACHE_STORE`; di produksi harus berupa penyimpanan yang dipakai bersama semua proses
(`database` atau `redis`), bukan `array`.

Lalu jalankan, sebagai pengguna `tokoin`:

```bash
cd /var/www/tokoin/app/backend
php artisan key:generate --force
php artisan migrate --force
php artisan config:cache && php artisan route:cache
php artisan tokoin:preflight          # harus mengakhiri dengan "Konfigurasi siap produksi." dan kode keluar 0
```

`tokoin:preflight` menolak (kode keluar 1) konfigurasi yang tidak aman: debug menyala, bukan `https://`, `LOG_LEVEL=debug`, CORS `*`, SQLite,
atau kunci kosong. Jangan lanjut sebelum lulus. Setelah mengubah `.env`, jalankan `php artisan config:cache` lagi.

## 5. Akun pertama

```bash
php artisan tokoin:create-owner <nama-pengguna> --name="Nama Pemilik"   # PIN ditanyakan di layar, tidak disimpan di riwayat shell
php artisan tokoin:create-device "Kasir 1" K1                           # nama dan kode singkat (huruf besar/angka, masuk nomor struk); kunci perangkat tampil SEKALI
```

Perangkat kasir lain didaftarkan Owner dari aplikasi. Kunci perangkat tidak bisa ditampilkan lagi; bila hilang, cabut perangkat dan daftarkan ulang.

## 6. Nginx

Contoh `/etc/nginx/sites-available/tokoin` (sesuaikan domain, path sertifikat, dan versi soket PHP-FPM):

```nginx
server {
    listen 80;
    server_name toko.contoh.id;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    http2 on;
    server_name toko.contoh.id;

    ssl_certificate     /etc/letsencrypt/live/toko.contoh.id/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/toko.contoh.id/privkey.pem;

    root /var/www/tokoin/app/frontend/dist;
    index index.html;
    client_max_body_size 2m;   # impor CSV barang; naikkan bila berkas lebih besar

    # Header untuk halaman aplikasi. API menambah headernya sendiri (lihat SecurityHeaders di server).
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "DENY" always;
    add_header Referrer-Policy "no-referrer" always;
    # kamera dibutuhkan pemindai barcode, Bluetooth dibutuhkan printer struk; lainnya dimatikan
    add_header Permissions-Policy "camera=(self), bluetooth=(self), microphone=(), geolocation=(), payment=()" always;
    add_header Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; connect-src 'self'; worker-src 'self'; manifest-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;

    location /api/ {
        root /var/www/tokoin/app/backend/public;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/tokoin/app/backend/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param REQUEST_URI $request_uri;
        fastcgi_param HTTPS on;
    }

    # pemeriksaan kesehatan untuk pemantau
    location = /up {
        root /var/www/tokoin/app/backend/public;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/tokoin/app/backend/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param REQUEST_URI $request_uri;
    }

    # service worker dan manifest tidak boleh tersimpan lama agar pembaruan aplikasi sampai ke kasir
    location ~ ^/(sw\.js|registerSW\.js|manifest\.webmanifest)$ {
        add_header Cache-Control "no-cache" always;
        # add_header di dalam location menimpa yang di atas; ulangi header keamanan bila diperlukan
        add_header X-Content-Type-Options "nosniff" always;
        try_files $uri =404;
    }

    location /assets/ {
        add_header Cache-Control "public, max-age=31536000, immutable" always;
        add_header X-Content-Type-Options "nosniff" always;
        try_files $uri =404;
    }

    location / {
        try_files $uri $uri/ /index.html;
    }

    location ~ /\.(?!well-known) { deny all; }
}
```

Periksa dengan `nginx -t` sebelum `systemctl reload nginx`. Sertifikat HTTPS: `certbot --nginx -d toko.contoh.id`.

Catatan CSP aplikasi: bila ada yang rusak setelah dipasang (mis. gambar QRIS dari domain lain tidak muncul), lihat konsol peramban; `img-src` sudah
mengizinkan `https:` untuk gambar logo dan QRIS, dan `connect-src 'self'` mengharuskan API satu domain dengan aplikasi.

## 7. Penjadwal dan pekerja antrean

**Penjadwal (wajib).** Tugas `tokoin:expire-orders` (pesanan kedaluwarsa melepas stok yang ditahan) berjalan tiap 15 menit lewat penjadwal Laravel.
Tanpa ini, pesanan yang lewat batas tidak pernah kedaluwarsa dan stok tertahan selamanya. Tambahkan ke cron pengguna `tokoin`
(`crontab -u tokoin -e`):

```cron
* * * * * cd /var/www/tokoin/app/backend && php artisan schedule:run >> /dev/null 2>&1
```

**Pekerja antrean.** Saat ini aplikasi **tidak mengantrekan pekerjaan apa pun** (tidak ada `dispatch` atau `ShouldQueue` di kode), jadi tidak ada
pekerja yang perlu dijalankan. Bila nanti ada pekerjaan antrean, jalankan sebagai layanan systemd
`php artisan queue:work --tries=3 --max-time=3600` dan mulai ulang saat pemutakhiran.

## 8. Pemeriksaan setelah pemasangan

```bash
curl -fsS https://toko.contoh.id/up                      # 200
curl -sI  https://toko.contoh.id/api/me | grep -i -E "content-security|x-frame|nosniff|strict-transport"   # header keamanan ada
php artisan tokoin:preflight                             # lulus
php artisan tokoin:ledger-check && php artisan tokoin:stock-check   # keduanya kode keluar 0
php artisan schedule:list                                # tokoin:expire-orders terdaftar
```

Jalankan `tokoin:ledger-check` dan `tokoin:stock-check` juga secara berkala (mis. harian) dan setelah memulihkan cadangan: keduanya gagal (kode 1)
bila saldo piutang atau stok tidak sama dengan jumlah catatannya.

## 9. Pemutakhiran dan pemulihan versi

```bash
cd /var/www/tokoin/app && git pull
cd backend && composer install --no-dev --optimize-autoloader --no-interaction
php artisan down --retry=30
php artisan migrate --force
php artisan config:cache && php artisan route:cache
php artisan up
cd ../frontend && npm ci && npm run build
```

Ambil cadangan basis data **sebelum** `migrate`. Migrasi tidak punya jalan mundur yang aman untuk data; pemulihan versi berarti memulihkan cadangan dan
memasang kode versi sebelumnya. Kasir yang sedang offline tidak terpengaruh: penjualan mereka menunggu di perangkat dan dikirim saat server kembali.

## 10. Cadangan dan pemulihan

Cadangan basis data terenkripsi (AES-256-GCM: berkas yang diubah atau kunci yang salah ditolak, bukan menghasilkan sampah).

**Pasang kuncinya sekali.** Buat kunci dan simpan salinannya di pengelola kata sandi, DI LUAR server. Tanpa kunci, cadangan tidak bisa dibuka; kunci yang
hanya ada di server yang sama dengan cadangannya tidak melindungi apa-apa.

```bash
openssl rand -base64 32          # taruh hasilnya di .env sebagai BACKUP_KEY=..., lalu: php artisan config:cache
```

**Berjalan sendiri.** Penjadwal (bagian 7) menjalankan `tokoin:backup` tiap hari pukul `BACKUP_DAILY_AT` (bawaan 02:00, jam server) bila `BACKUP_KEY` terisi, dan menyimpan
`BACKUP_KEEP` (bawaan 14) berkas terbaru di `BACKUP_DIR` (bawaan `backend/storage/app/backups`, hak akses 0600). Jalankan manual kapan saja: `php artisan tokoin:backup`.
MySQL memakai `mysqldump` (harus terpasang di server; paket `mysql-client`).

**Salin ke luar server.** Cadangan yang hanya ada di server yang sama hilang bersama servernya. Salin folder cadangan secara berkala ke komputer pemilik atau penyimpanan lain,
mis. dari komputer pemilik: `rsync -av tokoin@toko.contoh.id:/var/www/tokoin/app/backend/storage/app/backups/ ~/cadangan-tokoin/`. Langkah ini dikerjakan pemilik; belum diuji di sini.

**Buktikan cadangan bisa dipulihkan (tiap minggu, dan sebelum percaya pada cadangan baru):**

```bash
php artisan tokoin:backup-verify            # cadangan terbaru; atau beri nama berkasnya
```

Perintah ini mendekripsi, memulihkan ke basis data SEMENTARA bernama `<basis data>_verify_<acak>` (pengguna MySQL perlu hak `CREATE`/`DROP` untuk itu), menjalankan
`tokoin:ledger-check` dan `tokoin:stock-check` terhadapnya, lalu menghapusnya. Basis data yang hidup tidak disentuh. Kode keluar 1 berarti cadangan itu TIDAK bisa diandalkan.

**Memulihkan ke basis data yang hidup (bencana):**

```bash
php artisan down
php artisan tokoin:backup-decrypt storage/app/backups/tokoin-YYYYMMDD-HHMMSS.sql.enc /tmp/pulih.sql   # menolak menimpa berkas yang ada
mysql -u tokoin -p tokoin < /tmp/pulih.sql      # SQL cadangan memuat DROP TABLE + CREATE TABLE: ini MENIMPA data yang ada
shred -u /tmp/pulih.sql                         # berkas ini tidak terenkripsi
php artisan tokoin:ledger-check && php artisan tokoin:stock-check
php artisan up
```

Penjualan yang terjadi sesudah cadangan terakhir tidak ada di cadangan; kasir yang masih menyimpannya di perangkat akan mengirimnya ulang saat sinkron (operasi idempoten),
tetapi yang sudah terkirim ke server lalu hilang bersama basis data tidak bisa dipulihkan. Sebab itu cadangan harian ke luar server dan jangan menunggu bencana untuk mencoba `tokoin:backup-verify`.

## Status bukti

Terbukti di mesin pengembangan (bukan VPS): migrasi dan seluruh tes backend lulus di **MySQL sungguhan** (instance sementara, versi 26.10, bukan 8.4);
`migrate --force`, `config:cache`, `route:cache`, `tokoin:preflight`, `schedule:list`, `tokoin:ledger-check`, dan `tokoin:stock-check` dijalankan dengan
konfigurasi produksi terhadap MySQL itu dan lulus. Rincian dan perintahnya ada di bagian Bukti `implementasi.md` (6.7).

**Belum terbukti** (tidak ada Nginx, VPS, atau HTTPS di sini; salinan cadangan ke luar server dan penjadwalan otomatis jam 02:00 belum dijalankan sungguhan): konfigurasi Nginx di atas belum dijalankan dan `nginx -t` belum dicoba; CSP aplikasi belum dilihat
di peramban; sertifikat HTTPS; PHP-FPM sungguhan; cron penjadwal berjalan sendiri; versi MySQL 8.4 (yang diuji versi lebih baru). Periksa semuanya di server sebelum
dipakai toko.
