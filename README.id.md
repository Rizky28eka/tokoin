<div align="right">

[English](README.md) · **Bahasa Indonesia**

</div>

# Tokoin: kasir, stok, dan kasbon untuk toko kelontong, dengan katalog lewat WhatsApp

[![Vue.js](https://img.shields.io/badge/Vue.js-4FC08D?style=flat-square&logo=vuedotjs&logoColor=white)](#tech-stack)
[![Laravel](https://img.shields.io/badge/Laravel-FF2D20?style=flat-square&logo=laravel&logoColor=white)](#tech-stack)
[![MySQL](https://img.shields.io/badge/MySQL-4479A1?style=flat-square&logo=mysql&logoColor=white)](#tech-stack)
[![WhatsApp](https://img.shields.io/badge/WhatsApp-25D366?style=flat-square&logo=whatsapp&logoColor=white)](#tech-stack)

Tokoin membantu pemilik toko kelontong mencatat penjualan, menjaga stok, dan menagih kasbon pelanggan, tanpa tergantung internet. Pelanggan bisa melihat katalog dan memesan lewat WhatsApp.

Pemilik memindai barcode dengan kamera ponsel, memasukkan harga atau jumlah, dan menutup transaksi. Stok berkurang otomatis. Penjualan berutang masuk buku kasbon pelanggan. Saat sinyal ada, data disinkronkan ke server dan katalog pelanggan diperbarui.

**Bentuk produk:** aplikasi web progresif (PWA) yang dipasang di ponsel atau tablet pemilik toko dan berjalan offline, dengan halaman katalog ringan untuk pelanggan. Pemakainya pemilik toko dengan perangkat Android biasa, jadi PWA lebih tepat daripada aplikasi yang harus dipasang lewat toko aplikasi.

## Daftar isi

- [Latar belakang](#latar-belakang)
- [Peran dan hak akses](#peran-dan-hak-akses)
- [Fitur](#fitur)
- [Manfaat](#manfaat)
- [Referensi desain](#referensi-desain)
- [Arsitektur](#arsitektur)
- [Tech stack](#tech-stack)
- [Model data](#model-data)
- [Alur utama](#alur-utama)
- [Keamanan dan keandalan](#keamanan-dan-keandalan)
- [Pengujian](#pengujian)
- [Fase pengembangan](#fase-pengembangan)
- [Penyesuaian](#penyesuaian)
- [Status](#status)
- [Memulai](#memulai)
- [Penulis](#penulis)

## Latar belakang

Toko kelontong mencatat di buku: stok tidak terpantau, barang habis baru ketahuan saat pelanggan menanyakan, dan kasbon pelanggan lupa atau diperdebatkan. Banyak aplikasi kasir terlalu rumit atau butuh internet terus-menerus.

Toko kecil butuh sedikit fitur yang dipakai setiap hari dan sangat andal: scan barcode, hitung kembalian, peringatan stok menipis, dan buku kasbon yang rapi.

## Peran dan hak akses

Satu pemesan per instalasi, bukan multi-tenant. Peran adalah kontrol akses di dalam satu toko dan ditegakkan di server. Menyembunyikan menu di aplikasi bukan kontrol akses.

| Peran | Siapa | Boleh | Tidak boleh |
| --- | --- | --- | --- |
| **Pemilik** | Pemilik toko | Semuanya: harga, harga beli, margin, laporan, pengguna, perangkat, persetujuan, void, penghapusan piutang, cadangan, pengaturan | Menghapus log audit |
| **Manajer** | Anggota keluarga tepercaya atau kepala kasir (opsional) | Berjualan, menerima barang, opname, menyetujui diskon dan void dalam batas dari pemilik, melihat laporan harian, mengelola pelanggan kasbon | Mengubah harga beli, mengelola pengguna dan perangkat, menghapus piutang, mengubah pengaturan |
| **Kasir** | Staf di konter | Berjualan, menahan dan melanjutkan keranjang, menerima pembayaran dan kasbon dalam batas, mencetak dan membagikan struk, membuka dan menutup shift sendiri, melihat stok | Melihat harga beli atau margin, void atau diskon melebihi batas tanpa PIN manajer, mengubah stok, melihat shift kasir lain |
| **Petugas gudang** | Staf yang menerima barang | Menerima barang, menyesuaikan stok dengan alasan, opname, mencetak label, melihat hutang pemasok | Berjualan, melihat laporan penjualan, melihat kasbon pelanggan |
| **Pelanggan** (tanpa login) | Siapa pun yang punya tautan katalog | Melihat katalog, ketersediaan, dan memesan lewat WhatsApp | Melihat harga beli, jumlah stok (hanya "tersedia" atau "habis"), atau data pelanggan lain |

Aksi sensitif (void, diskon melebihi batas, ubah harga, kasbon melebihi batas, penghapusan piutang, penyesuaian stok di atas nilai tertentu) memerlukan PIN pemilik atau manajer dan selalu masuk log audit: siapa, apa, mengapa, dan kapan.

## Fitur

**Kasir**
- Pindai barcode dengan kamera atau pemindai USB; barang tanpa barcode dicari lewat nama, kode, atau tombol favorit, dengan pencarian cepat yang menoleransi salah ketik.
- Keranjang dengan jumlah, satuan, dan konversi (1 dus = 12 bungkus = 144 pcs), harga bertingkat (eceran dan grosir menurut jumlah minimum), dan harga per kelompok pelanggan (member, reseller).
- Tahan dan lanjutkan beberapa keranjang sekaligus, sehingga kasir bisa melayani pelanggan berikutnya sementara satu pelanggan mengambil barang.
- Diskon per baris dan per keranjang, persen atau rupiah, dengan batas per peran; di atas batas perlu PIN manajer. Aturan promo: beli X gratis Y, harga paket, harga jam tertentu, diskon minimum belanja; promo tidak menumpuk kecuali aturannya menyebut, dan aturan yang berlaku tampil di struk.
- Pembulatan ke Rp 100 atau Rp 500 terdekat menurut kebijakan yang diatur, dengan selisih pembulatan dicatat sebagai baris tersendiri.
- Pembayaran terpisah antara tunai, QRIS, dan kasbon dalam satu penjualan; tombol uang pas, hitung kembalian, dan kelebihan bayar bisa disimpan sebagai saldo pelanggan.
- Struk berupa tiket thermal (ESC/POS lewat Bluetooth), PDF, atau pesan WhatsApp; cetak ulang ditandai sebagai salinan.
- Retur dan tukar terhadap struk asli dalam jumlah hari yang diatur, sebagian atau penuh, dikembalikan lewat metode bayar asli atau sebagai kredit toko; stok retur kembali dengan kondisi (layak jual atau rusak).
- Void hanya sebelum shift ditutup dan dengan PIN; sesudahnya hanya retur.
- Shift: modal awal laci, kas masuk dan keluar dengan alasan (misalnya membayar kurir), hitung tutup secara buta, dan selisih dicatat atas nama kasir.
- Offline-first: setiap penjualan tersimpan di perangkat dengan nomor struk unik dan idempoten per perangkat (misalnya `TKN-A3-20261209-0007`), sehingga dua perangkat tidak bentrok dan unggahan ulang tidak mencatat penjualan dua kali.

**Stok**
- Barang dengan beberapa barcode, satuan, kategori, dan pemasok utama; label EAN-13 internal dapat dibuat dan dicetak untuk barang curah.
- Batch dengan tanggal kedaluwarsa dan pengambilan yang kedaluwarsa lebih dulu (FEFO); batch kedaluwarsa diblokir dari penjualan dan masuk daftar penghapusan.
- Penerimaan barang terhadap faktur pemasok, dengan harga beli rata-rata bergerak per barang; kenaikan harga beli di atas ambang memicu peringatan margin dan usulan harga jual baru.
- Sesi opname (hitung buta per rak), selisih baru diposting setelah ditinjau pemilik; setiap penyesuaian butuh alasan (rusak, kedaluwarsa, hilang, ditemukan).
- Stok minimum per barang, ditambah daftar belanja usulan per pemasok dari penjualan 28 hari terakhir dan lama pengiriman pemasok.
- Hutang pemasok: faktur dengan jatuh tempo, pembayaran sebagian, retur ke pemasok, dan tampilan umur hutang.
- Stok negatif hanya diizinkan saat penjualan offline tiba terlambat, dan ditandai sampai direkonsiliasi.

**Kasbon pelanggan**
- Buku besar per pelanggan di mana setiap mutasi punya lawan, sehingga saldo selalu bisa dijelaskan.
- Batas kasbon dan jatuh tempo per penjualan; penjualan di atas batas perlu persetujuan; pelanggan yang lewat jatuh tempo bisa diblokir.
- Pembayaran dialokasikan ke penjualan terlama dulu; cicilan, pembayaran di muka, dan penghapusan piutang (hanya pemilik, dengan alasan) didukung.
- Kelompok umur (belum jatuh tempo, 1-7, 8-30, di atas 30 hari), tagihan yang dapat dicetak atau dikirim lewat WhatsApp, dan pengingat sekali ketuk yang dikirim pemilik, tidak otomatis.
- Sistem tidak menghitung bunga atau denda; aturan toko sendiri di luar lingkup.

**Katalog dan pesanan daring**
- Katalog publik yang dapat dibagikan dengan kategori, pencarian, foto, dan status "tersedia" atau "habis"; angka stok internal tidak pernah tampil.
- Pelanggan menyusun keranjang dan mengirimnya lewat WhatsApp dengan pesan sudah tersusun; pesanan masuk ke kotak masuk pemilik.
- Kotak masuk pesanan: baru, dikonfirmasi, dikemas, siap atau diantar, dibatalkan; stok dicadangkan saat dikonfirmasi dan dilepas bila dibatalkan atau tidak diambil tepat waktu.
- Slot jam ambil dan zona antar dengan ongkos; pesanan terkonfirmasi bisa menjadi penjualan sekali ketuk.

**Laporan dan wawasan**
- Penjualan harian dan bulanan, margin kotor per barang dan kategori, terlaris dan paling lambat, stok mati, kinerja kasir dan selisih kas, kasbon beredar, nilai stok, dan hutang pemasok.
- Ringkasan akhir hari yang bisa dikirim pemilik ke WhatsApp sendiri; ekspor CSV dan PDF.

**Administrasi**
- Pendaftaran perangkat dengan pencabutan; ponsel yang hilang kehilangan akses pada sinkron berikutnya, dan data lokal terenkripsi.
- Impor barang dari CSV dengan pratinjau, validasi per baris, dan laporan baris gagal; impor ulang tidak menggandakan barang.
- Cadangan harian dengan retensi, dan pemulihan yang terdokumentasi.
- Log audit tak dapat diubah, dapat disaring menurut pengguna, aksi, dan tanggal.

## Manfaat

**Untuk pemesan:** stok dan kasbon terkendali, margin terlihat, dan toko tetap jalan saat internet mati.

**Untuk pengguna akhir:** pelanggan melihat barang yang tersedia dan memesan tanpa perlu bertanya satu per satu.

## Referensi desain

Mengikuti dua gambar. Pertama `../../refrensi-design/web/dashboard/dashboard-confidency-order-queue.png`: bilah samping berkelompok (Command, Commerce, Finance, Platform) dengan item aktif berlatar putih, enam kartu "Quick Stats" berangka besar dengan panah delta hijau dan merah, tab status di atas tabel (All, Unfulfilled, Processing, Fulfilled, Refunded, On Hold), kolom pencarian, tabel dengan chip status berwarna (Paid hijau, Unfulfilled kuning, Refunded merah), kolom saluran, penomoran halaman, dan satu tombol aksen ungu ("New Order"). Kedua `../../refrensi-design/mobile/mobile-furnivo-furniture-store.png`: katalog dua kolom dengan judul "Discover products", ikon cari dan filter, chip kategori (yang aktif hitam), kartu produk berlatar putih dengan harga di bawah nama dan tombol panah hitam bulat, serta layar detail dengan tombol hitam pil lebar. Ditiru: dasbor pemilik di tablet atau layar lebar memakai Quick Stats (penjualan hari ini, transaksi, stok menipis, kasbon beredar) dan tabel transaksi bertab status dengan chip Lunas, Kasbon, dan Dibatalkan; katalog pelanggan memakai kartu dua kolom dengan chip kategori dan tombol hitam pil "Pesan lewat WhatsApp". Gambar ini acuan gaya, bukan disalin persis.

## Arsitektur

```mermaid
flowchart LR
    A["PWA (Vue)<br/>IndexedDB: items, sales, credit"] -- "sync when online" --> B["Laravel"]
    B --> C[("MySQL")]
    B --> D["Public catalogue page"]
    B --> E["QRIS adapter"]
    F["Camera"] --> G["Barcode scanner<br/>in the browser"] --> A
```

## Tech stack

Pemakai: pemilik toko dengan ponsel Android biasa dan sinyal tidak tetap, dan hosting murah. Kamera dipakai untuk barcode, jadi PWA dengan penyimpanan lokal.

| Lapisan | Teknologi | Alasan |
| --- | --- | --- |
| Aplikasi | Vue 3 sebagai PWA | Dipasang dari peramban tanpa toko aplikasi dan ringan di ponsel biasa. |
| Penyimpanan lokal | IndexedDB lewat Dexie | Transaksi dan stok tetap tersedia saat offline. |
| Barcode | API BarcodeDetector dengan cadangan pustaka ZXing | Pemindaian cepat, dengan cadangan untuk peramban yang belum mendukung. |
| Backend | Laravel dengan PHP | Hosting PHP murah dan umum bagi UMKM, dengan banyak fasilitas bawaan untuk CRUD dan laporan. |
| Database | MySQL, satu database per pemesan | Tersedia di hampir semua hosting murah. Bukan multi-tenant. |
| Pembayaran | QRIS statis lewat adaptor | Bisa dimatikan lewat konfigurasi. |
| Pesan | Tautan WhatsApp (wa.me) | Tanpa API berbayar; pemilik yang mengirim. |

## Model data

Pengguna, Peran, Perangkat, Shift, MutasiKas, Barang, BarcodeBarang, Satuan, KonversiSatuan, Kategori, HargaBertingkat, KelompokPelanggan, Promo, Pemasok, FakturPembelian, ItemPembelian, Batch, MutasiStok, Opname, BarisOpname, Penjualan, BarisPenjualan, Pembayaran, Retur, Pelanggan, EntriBukuBesar, BatasKasbon, PenghapusanPiutang, Pesanan, BarisPesanan, ZonaAntar, OperasiSinkron, LogAudit.

## Alur utama

- **Penjualan:** pindai barang, terapkan promo dan diskon, pilih pembayaran (tunai, QRIS, kasbon, terpisah), kurangi stok secara FEFO, terbitkan struk, antre untuk sinkron. Penjualan berstatus `draf`, `ditahan`, `lunas`, atau `kasbon`, lalu `selesai`; `void` hanya sebelum shift ditutup.
- **Retur:** cari struk asli, pilih baris dan jumlah, pilih metode pengembalian, kembalikan stok dengan kondisi, posting entri pembalik.
- **Kasbon:** `terbuka`, `dicicil`, `lunas`, atau `dihapus`; pembayaran dialokasikan ke yang terlama dulu.
- **Penerimaan barang:** faktur diinput, batch dan kedaluwarsa dicatat, harga beli diperbarui, peringatan margin diperiksa, hutang pemasok dibuat.
- **Pesanan daring:** `baru`, `dikonfirmasi` (stok dicadangkan), `dikemas`, `siap` atau `diantar`, `selesai`; cabang `dibatalkan` dan `kedaluwarsa` melepas cadangan.
- **Sinkron:** `antre`, `terkirim`, `diakui`; unggahan ganda diabaikan lewat kunci idempotensi, dan konflik stok ditandai untuk ditinjau, tidak pernah ditimpa diam-diam.
- **Shift:** `buka`, `menutup` (hitung buta), `tutup` dengan selisih, lalu terkunci.

## Keamanan dan keandalan

- Otorisasi diperiksa di server untuk setiap permintaan; peran dan batas berasal dari server, bukan aplikasi.
- PIN disimpan ter-hash dan dibatasi lajunya; PIN salah berulang mengunci pengguna itu sementara dan memberi tahu pemilik.
- Uang disimpan sebagai rupiah bilangan bulat, tidak pernah floating point.
- Sinkron idempoten per operasi, dan penjualan atau mutasi stok tidak hilang bila aplikasi ditutup di tengah proses.
- Log audit hanya bisa ditambah: void, penimpaan diskon, perubahan harga, penyesuaian stok, penghapusan piutang, serta perubahan peran dan perangkat.
- Data lokal di perangkat terenkripsi, dan perangkat yang dicabut dihapus datanya pada kontak berikutnya.
- Halaman katalog publik dibatasi lajunya dan tidak menampilkan stok internal, harga beli, atau data pelanggan.
- Cadangan harian terenkripsi dengan retensi, dan pemulihan yang benar-benar diuji.

## Pengujian

- Uji unit untuk total keranjang (harga bertingkat, satuan, promo, pembulatan), hitungan retur, pengambilan FEFO, harga beli rata-rata bergerak, alokasi kasbon, dan umur piutang.
- Uji properti untuk buku besar: total debit sama dengan total kredit, dan memutar ulang operasi yang sama dalam urutan apa pun menghasilkan saldo yang sama.
- Uji konkurensi: dua perangkat menjual barang terakhir, dua kasir menutup shift yang sama, dan unggahan sinkron ganda.
- Uji offline: berjam-jam penjualan tanpa jaringan lalu sinkron, termasuk perangkat yang dicabut di sela itu.
- Uji hak akses untuk setiap peran terhadap setiap endpoint sensitif.
- Uji perangkat: pemindaian barcode di cahaya rendah, printer Bluetooth yang putus di tengah struk, dan penyimpanan lokal penuh.
- Uji cadangan dan pemulihan pada salinan data berbentuk nyata.

## Fase pengembangan

1. Kasir offline dengan barang, satuan, dan harga.
2. Pembayaran, struk, shift, dan retur.
3. Stok: penerimaan, batch, opname, dan usulan belanja.
4. Kasbon pelanggan dan hutang pemasok.
5. Katalog daring dan kotak masuk pesanan.
6. Laporan, cadangan, manajemen perangkat, dan pengerasan.

## Penyesuaian

Nama toko, logo, dan warna; satuan dan konversi; harga bertingkat dan kelompok pelanggan; kebijakan pembulatan; batas diskon per peran; batas kasbon dan jatuh tempo bawaan; jangka waktu retur; hari peringatan kedaluwarsa; zona antar dan ongkos; nomor WhatsApp dan templat pesan; serta isi dan lebar struk, lewat konfigurasi.

## Status

Kerangka proyek sudah terpasang dan berhasil dibuild: API Laravel (`backend/`) dan PWA Vue (`frontend/`) dengan tes awal yang lulus dan CI. Fitur belum diimplementasikan.

## Memulai

### Prasyarat

- PHP 8.4+ dan Composer
- Node.js 24+ dan npm
- SQLite (bawaan untuk pengembangan) atau MySQL 8.4+ (produksi)

### 1. Backend (API)

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve          # http://127.0.0.1:8000  (cek kesehatan: /up)
```

Untuk MySQL, isi `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` di `.env`, buat databasenya, lalu jalankan `php artisan migrate`.

### 2. Frontend (PWA)

```bash
cd frontend
npm install
npm run dev                # http://localhost:5173, /api diteruskan ke port 8000
```

Isi `API_PROXY_TARGET` untuk mengarahkan proxy pengembangan ke alamat API lain.

### Tes

```bash
cd backend && php artisan test
cd frontend && npm test && npm run build
```

### Penerapan

Bangun PWA dengan `npm run build` dan sajikan `frontend/dist` sebagai berkas statis; jalankan API dengan PHP-FPM di belakang Nginx dan database MySQL. Kontainerisasi dibuat manual di VPS dan bukan bagian repositori ini.

## Penulis

**Rizky Eka Haryadi**
[GitHub](https://github.com/Rizky28eka) · [LinkedIn](https://www.linkedin.com/in/rizky28eka/) · [Portfolio](https://heyeka.io)
