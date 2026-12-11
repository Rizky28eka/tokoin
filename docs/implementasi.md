# Rencana implementasi: Tokoin

Acuan lingkup: `README.md` (Features, Data model, Key flows, Security). Aturan: `../../AGENTS.md` dan `AGENTS.md`.
Satu instalasi = satu toko. Tidak ada `tenant_id`. Peran adalah kontrol akses dalam satu toko.

Cara membaca: ambil tugas pertama yang belum dicentang dan prasyaratnya selesai. Centang hanya setelah
"Selesai bila" terbukti dengan perintah dan hasilnya (lihat bagian Bukti di bawah tiap fase).

## Keputusan teknis (default, bisa diubah pemilik)

- Otentikasi: token per perangkat (Laravel Sanctum). Pengguna masuk dengan nama pengguna + PIN; perangkat harus
  terdaftar oleh Owner. Perangkat yang dicabut ditolak pada sinkronisasi berikutnya.
- Uang: bilangan bulat rupiah di server dan klien. Tidak ada float.
- Sinkronisasi: klien menyimpan operasi di IndexedDB (Dexie) dan mengirim ke `POST /api/sync` dengan `idempotency_key`
  per operasi; server mengabaikan duplikat dan mengembalikan status per operasi.
- Nomor struk: `TKN-{kode perangkat}-{YYYYMMDD}-{urut 4 digit}`, dibuat di perangkat, unik per perangkat.
- Database pengembangan SQLite, produksi MySQL 8.4. Migrasi harus jalan di keduanya (tanpa fitur khusus satu mesin).
- Printer: ESC/POS lewat Web Bluetooth di balik adaptor yang bisa dimatikan; QRIS statis lewat adaptor.
- Tanpa Docker. Pemasangan di VPS dilakukan pemilik secara manual (lihat `docs/deploy.md` pada Fase 6).

## Fase 0: Fondasi

- [x] 0.1 Rencana ini dan `.env.example` tanpa nilai rahasia.
  Selesai bila: berkas ada, `git status` bersih setelah commit.
- [x] 0.2 Otentikasi: Sanctum, login nama pengguna + PIN, PIN di-hash, pembatasan laju, kunci sementara setelah salah berulang.
  Selesai bila: tes fitur login benar/salah/terkunci lulus.
- [x] 0.3 Peran dan kebijakan di server (Owner, Manager, Cashier, Stock clerk) dengan middleware/gate; tes matriks peran
  terhadap tiap endpoint sensitif.
  Selesai bila: tes izin lulus untuk setiap peran × endpoint yang ada.
- [x] 0.4 Perangkat: registrasi oleh Owner, cabut, token terikat perangkat.
  Selesai bila: perangkat dicabut ditolak (401) pada permintaan berikutnya, teruji.
- [x] 0.5 Log audit append-only (tidak ada update/delete lewat aplikasi).
  Selesai bila: tes membuktikan model menolak ubah/hapus dan aksi sensitif tercatat.
- [x] 0.6 Konfigurasi toko (nama, logo, warna, pembulatan, batas diskon, dll.) lewat tabel pengaturan.
  Selesai bila: tes baca/ubah pengaturan hanya oleh Owner.

## Fase 1: Kasir offline dengan barang, satuan, harga

- [x] 1.1 Model dan API barang: Category, Unit, UnitConversion, Item, ItemBarcode, PriceTier, CustomerGroup.
- [x] 1.2 Impor CSV barang dengan pratinjau, validasi per baris, laporan baris gagal; impor ulang tidak menggandakan.
- [x] 1.3 Pustaka hitung keranjang (klien, fungsi murni): jumlah, satuan dan konversi, harga bertingkat, harga grup,
  diskon baris/keranjang, pembulatan dengan baris selisih sendiri. Tes unit lengkap.
- [x] 1.4 Penyimpanan lokal Dexie: barang, barcode, harga; sinkron unduh barang dari server.
- [ ] 1.5 Antarmuka kasir: pindai barcode (BarcodeDetector + fallback ZXing), cari nama/kode/favorit toleran salah ketik,
  keranjang, tahan/lanjutkan banyak keranjang.
  (NOT TESTED di perangkat: perangkat lunaknya selesai dan teruji di Chrome dengan emulasi ponsel dan kamera tiruan; belum dicentang karena
  belum dicoba di perangkat Android sungguhan. Lihat Bukti 1.5 (2026-12-11).)
- [x] 1.6 Penjualan tersimpan lokal dengan nomor struk unik per perangkat dan antrean sinkron.

Bukti fase: `php artisan test`, `npm test`, `npm run build` hijau; tes hitung keranjang mencakup semua aturan di atas.

## Fase 2: Pembayaran, struk, shift, retur

- [x] 2.1 `POST /api/sync` idempoten untuk penjualan: duplikat diabaikan, hasil per operasi (acknowledged/duplicate/rejected),
  server memeriksa konsistensi angka dan identitas (kasir, perangkat), penjualan di atas batas diskon ditandai untuk
  ditinjau; klien mengirim antrean dan menandai hasilnya. (Penandaan konflik stok dipindah ke 3.6: stok belum ada di server.)
- [x] 2.2 Pembayaran tunai dan QRIS statis (adaptor, dapat dimatikan lewat pengaturan, dikonfirmasi manual oleh kasir),
  pembayaran terpisah, uang kembalian; penjualan tidak bisa disimpan sebelum lunas. (Pembayaran kasbon dan kelebihan bayar
  menjadi saldo pelanggan dipindah ke 4.2/4.3: butuh pelanggan dan buku besar yang baru ada di Fase 4.)
- [x] 2.3 Struk: tampilan, PDF, pesan WhatsApp; cetak ulang bertanda salinan; adaptor printer ESC/POS.
- [x] 2.4 Shift: modal awal, kas masuk/keluar dengan alasan, hitung tutup buta, selisih tercatat, terkunci setelah tutup.
- [x] 2.5 Retur terhadap struk asli dalam batas hari (`return_window_days`, bawaan 7), sebagian atau penuh; dana kembali lewat
  metode bayar asli (tunai/QRIS, tidak melebihi yang dibayarkan per metode); kondisi barang dicatat (bisa dijual/rusak);
  jumlah per baris tidak boleh melebihi yang dibeli dikurangi yang sudah diretur; nilai refund dihitung dan diperiksa server
  (pembulatan kumulatif sehingga retur penuh = total struk persis); retur tunai mengurangi laci shift. Tukar = retur lalu
  penjualan baru yang terpisah (tanpa saling-hitung otomatis). (Dipindah: kredit toko -> 4.3; dampak ke stok -> 3.1/3.6,
  karena pelanggan dan stok server belum ada.)
- [x] 2.6 Void hanya sebelum shift ditutup dan dengan PIN; masuk log audit.
- [x] 2.7 Promo: beli X gratis Y, harga paket, harga jam tertentu, diskon belanja minimum; tidak menumpuk kecuali diatur.
  (Selesai di sisi API, mesin hitung, keranjang, struk, dan sinkron. Layar pengelolaan promo untuk Owner BELUM ada: promo dibuat lewat
  `POST /api/promos`, sama seperti barang yang diimpor lewat API. Lihat U107.)

## Fase 3: Stok

- [x] 3.1 Mutasi stok (StockMovement) sebagai satu-satunya jalan mengubah stok; saldo dapat dijelaskan.
  Termasuk memasukkan retur (2.5) ke stok: barang `resellable` menambah stok, `damaged` menjadi barang rusak/pemusnahan.
- [x] 3.2 Batch dan kedaluwarsa, FEFO, blokir penjualan batch kedaluwarsa, daftar pemusnahan.
  Server: batch, alokasi FEFO, daftar, pemusnahan. Kasir: blokir di perangkat. BELUM ada layar untuk daftar/pemusnahan/penerimaan.
- [x] 3.3 Penerimaan barang terhadap faktur pemasok, biaya rata-rata bergerak, peringatan margin.
  Hanya API (online-only, dikerjakan staf gudang); belum ada layar. Batch/kedaluwarsa di penerimaan menunggu 3.2, utang pemasok
  dari faktur menunggu 4.5.
- [x] 3.4 Stok opname (hitung buta per rak), selisih diposting setelah ditinjau Owner, alasan wajib.
  Hanya API (online-only, staf gudang); belum ada layar. Frontend kasir tidak berubah.
- [x] 3.5 Stok minimum dan daftar belanja saran per pemasok (penjualan 28 hari, lead time).
  API + label stok menipis di kasir. Belum ada layar daftar belanja, pesan WhatsApp ke pemasok, atau pesanan pembelian.
- [x] 3.6 Stok negatif hanya dari penjualan offline terlambat, ditandai sampai direkonsiliasi. Termasuk konflik stok pada
  sinkron penjualan (dipindah dari 2.1): penjualan yang membuat stok negatif tetap diterima, ditandai, dan tidak ditimpa diam-diam.
  Hanya API; belum ada layar atau pemberitahuan. Fase 3 selesai di sisi server.

## Fase 4: Kasbon dan utang pemasok

- [x] 4.1 Buku besar per pelanggan (LedgerEntry, debit = kredit), saldo selalu bisa dijelaskan. Tes properti.
  Fondasi saja: pelanggan, buku besar, saldo awal, rekening koran, pemeriksaan. Belum ada penjualan kasbon (4.2), pembayaran (4.3),
  layar, atau pelanggan di perangkat kasir.
- [x] 4.2 Batas kasbon dan jatuh tempo, persetujuan di atas batas, blokir pelanggan menunggak.
  Termasuk (dipindah dari 4.3 karena batas kasbon tak berarti tanpa kasbonnya): metode bayar `kasbon` pada penjualan (wajib memilih
  pelanggan, boleh campur tunai), void dan retur untuk struk kasbon, serta pelanggan di perangkat kasir. Keputusan awal: server TIDAK
  menolak kasbon di atas batas/menunggak (barangnya sudah keluar; seperti stok negatif) tetapi menandainya; perangkat memblokirnya
  memakai saldo sinkron terakhir kecuali ada persetujuan PIN Owner/Manager online (token sekali pakai terikat pelanggan dan jumlah).
  Batas dinilai terhadap saldo server saat penjualan TIBA. Menunggak = ada utang lewat jatuh tempo setelah pembayaran dialokasikan
  ke utang tertua (dihitung, belum disimpan; penyimpanan alokasi di 4.3).
- [x] 4.3 Pembayaran dialokasikan ke penjualan tertua; sebagian, uang muka, penghapusan (Owner, alasan). Termasuk
  kelebihan bayar tunai yang disimpan sebagai saldo pelanggan (dipindah dari 2.2); metode bayar `kasbon` sudah di 4.2. Juga pengembalian retur sebagai kredit toko (dipindah dari 2.5).
- [x] 4.4 Umur piutang (lancar, 1-7, 8-30, >30), laporan dan pengingat WhatsApp manual.
- [x] 4.5 Utang pemasok: faktur jatuh tempo, bayar sebagian, retur ke pemasok, umur utang.
  Hanya API (tanpa layar), seperti tugas stok di Fase 3. Fase 4 selesai di sisi server.

## Fase 5: Katalog online dan pesanan

- [x] 5.1 Halaman katalog publik (tanpa angka stok, biaya, data pelanggan), pembatasan laju.
- [x] 5.2 Keranjang pelanggan dan pesan `wa.me` yang sudah tersusun; pesanan masuk kotak masuk Owner.
- [x] 5.3 Status pesanan, reservasi stok saat konfirmasi, lepas saat batal/kedaluwarsa.
- [x] 5.4 Slot ambil, zona antar dan ongkos; pesanan jadi penjualan dengan satu ketukan.
  (Layar pengelolaan zona dan jam ambil untuk Owner BELUM ada: diatur lewat API. Lihat U119.)

## Fase 6: Laporan, cadangan, perangkat, pengerasan

- [x] 6.1 Laporan harian/bulanan, margin, terlaris/lambat, stok mati, kinerja kasir, nilai stok, ekspor CSV/PDF.
  (API, layar Laporan di aplikasi, CSV dari server, PDF dari perangkat. Tampilan belum dilihat di peramban/perangkat nyata. Lihat U116.)
- [x] 6.2 Ringkasan akhir hari ke WhatsApp pemilik.
  (Sesuai README: teks disusun server, pemilik menekan kirim lewat tautan wa.me; TIDAK ada pengiriman otomatis atau API WhatsApp berbayar. Lihat U117.)
- [x] 6.3 Dasbor pemilik (Quick Stats + tabel bertab status) sesuai Referensi desain.
  (Enam kartu, tabel pesanan bertab dengan pencarian dan chip status; tampilan belum dilihat di perangkat nyata. Lihat U117.)
- [x] 6.4 Enkripsi data lokal di perangkat dan penghapusan saat perangkat dicabut.
  (PERBAIKAN 2026-12-11: di Chrome sungguhan pembacaan lewat kursor melempar `TypeError: Illegal invocation`, sehingga status shift tidak terbaca, kasir melihat "gagal disimpan"
  padahal tersimpan, dan penjualan tidak terkirim. Lolos dari semua tes karena fake-indexeddb tidak memeriksa objek host. Diperbaiki (`wrapCursor`), ditambah tes tiruan objek host, dan dicoba di Chrome.)
  (Terbukti pada IndexedDB tiruan (fake-indexeddb) dan jsdom; BELUM dicoba di peramban/ponsel sungguhan. Kekuatannya dibatasi panjang PIN. Baca U118 sebelum mengandalkannya.)
- [x] 6.5 Cadangan harian terenkripsi dengan retensi dan tes pemulihan.
  (Selesai di mesin pengembangan terhadap SQLite dan MySQL sungguhan. Penyalinan ke luar server dan jadwal otomatis di VPS BELUM dicoba. Lihat U115.)
- [x] 6.6 Pengerasan: header keamanan, CORS ketat, `APP_DEBUG=false`, log tanpa data sensitif, tinjauan dependensi.
  (Sisi server selesai. Header untuk halaman aplikasi yang disajikan Nginx ada di `docs/deploy.md` (6.7). Lihat U111 dan U112.)
- [x] 6.7 `docs/deploy.md`: Nginx + PHP-FPM + MySQL, `.env` produksi, worker antrean, scheduler, cadangan, pemulihan.
  (Dokumen ditulis dan langkah yang bisa dijalankan di sini dibuktikan terhadap MySQL. Nginx/HTTPS/VPS BELUM dicoba, bagian cadangan menunggu 6.5. Lihat U113.)
- [x] 6.8 Uji beban dan uji konkurensi (dua perangkat menjual barang terakhir, tutup shift ganda, unggah ganda).
  (Dijalankan terhadap MySQL lokal lewat HTTP dengan peladen bawaan PHP, bukan Nginx/PHP-FPM di VPS. Lihat U114.)

## Migrasi tampilan ke shadcn-vue (permintaan pemilik, 2026-12-11)

- [x] M1 Fondasi: Tailwind 4 + shadcn-vue (`src/components/ui`), token warna lama dipetakan ke token shadcn, tema hanya terang.
- [x] M2 Login, Buka Kunci, header/pencarian/tab kasir, panel keranjang. Dilihat di Chrome (desktop, sistem bermode gelap); ponsel belum.
- [x] M3 Semua lembar kasir memakai komponen shadcn (`AppSheet` di atas Dialog: fokus terkunci, Esc menutup, ketuk luar tidak menutup); tombol, input, pilihan, tabel, kartu, badge.
- [x] M4 Katalog publik dan formulir pesanan (termasuk Checkbox dan RadioGroup).

Bukti M3-M4: `npx vue-tsc -b && npm test && npm run build` -> 601 lulus (44 berkas), build hijau. Dilihat di Chrome desktop dengan data uji: shift, bayar, struk, riwayat, retur, pesanan, dasbor, laporan, katalog, formulir pesanan.
BELUM dilihat: tampilan ponsel/tablet (jendela Chrome tidak bisa dikecilkan dari sini), lembar piutang, utang, void, pindai kamera.

Bukti M1-M2: `cd frontend && npx vue-tsc -b && npm test && npm run build` -> 599 lulus, build hijau; `npm audit --omit=dev` 0. Cacat yang ditemukan lewat pemeriksaan visual (bukan oleh tes) dan sudah diperbaiki:
panel keranjang terpotong karena tombol header tidak turun baris, warna chip aktif bentrok dengan class `on` status Online, varian `dark:` aktif saat sistem bermode gelap, dan border tombol menjadi hitam.

## Bukti

- 0.1: `.env.example` hanya berisi kunci tanpa nilai rahasia; `.env` dan `database.sqlite` tidak dilacak git.
- 0.2: `cd backend && php artisan test` -> 14 lulus, 50 asersi (login benar/salah/PIN lemah/terkunci/kunci habis/nonaktif/
  pembatasan laju/logout mencabut token; perintah `tokoin:create-owner`). Belum diuji: peringatan ke Owner saat akun
  terkunci (menunggu log audit 0.5).
- 0.3-0.6: `cd backend && php artisan test` -> 48 lulus, 202 asersi. `RoleMatrixTest` mencoba 10 endpoint dengan 4 peran
  (peran tak berhak harus 403, tanpa token 401). Pengujian ini menemukan bahwa pengikatan model berjalan sebelum
  pemeriksaan peran (404 alih-alih 403); sudah diperbaiki lewat urutan prioritas middleware di `bootstrap/app.php`.
  Perangkat dicabut ditolak 401 pada permintaan berikutnya dan tidak bisa login lagi; pengguna nonaktif kehilangan akses
  seketika; log audit menolak ubah/hapus lewat model. Belum diuji: pembatasan hak DELETE/UPDATE pada tabel `audit_logs`
  di level database MySQL (dicatat untuk `docs/deploy.md`); `DB::table('audit_logs')->delete()` tidak dihalangi aplikasi.
- 1.1: `cd backend && php artisan test` -> 67 lulus, 303 asersi (barang dengan barcode/konversi/harga bertingkat, uang harus
  rupiah bulat, barcode unik, harga beli tidak tampil untuk Cashier/Stock clerk, hanya Owner menulis, perubahan harga
  masuk log audit dengan sebelum/sesudah, `updated_since` untuk sinkron unduh).
- 1.2: `cd backend && php artisan test` -> 75 lulus, 346 asersi (pratinjau tidak menulis apa pun, impor ulang tidak menggandakan,
  baris gagal dilaporkan dengan nomor baris, barang valid tetap diterapkan, barcode milik barang lain ditolak,
  kolom wajib hilang dilaporkan, hanya Owner). Belum diuji: berkas CSV dengan pemisah titik koma atau pengodean selain UTF-8.
- 1.3: `cd frontend && npm test && npm run build` -> 34 tes lulus, build hijau. Mencakup satuan dan konversi, harga bertingkat
  (batas minimum, termurah menang, tidak ditumpuk, grup pelanggan), diskon baris lalu keranjang, pembulatan 100/500 dengan
  selisih sebagai baris sendiri, batas diskon per peran. Jumlah barang diasumsikan bilangan bulat (belum ada barang timbang).
- 1.4: `cd frontend && npm test && npm run build` -> 42 tes lulus, build hijau. Dexie menyimpan barang (indeks barcode, nama);
  `pullItems` mengirim token + kunci perangkat, memakai kursor `updated_since` dengan tumpang tindih 5 detik, upsert
  idempoten; gagal jaringan/500/401 tidak mengubah data lokal maupun kursor. Pencarian barcode satuan dasar dan karton.
  Belum diuji: peramban sungguhan (hanya fake-indexeddb), kuota penyimpanan penuh, dan barang yang dihapus di server
  (server hanya menonaktifkan, tidak menghapus).
- 1.5 (BELUM DICENTANG, sebagian): `cd frontend && npm test && npm run build` -> 89 tes lulus (diulang 3 kali, stabil), build hijau.
  Teruji: login, sinkron barang/satuan/pengaturan, kartu barang, pencarian toleran salah ketik, Enter pada barcode persis,
  barcode tidak dikenal, harga grosir di keranjang, tahan/lanjutkan, bertahan setelah muat ulang, pemindai USB (logika
  buffer), 401 memicu keluar. Tes komponen menemukan bug nyata (layar error sebelum `cart.init()` selesai); sudah diperbaiki.
  BELUM DIVERIFIKASI: pemindaian kamera sungguhan (BarcodeDetector dan fallback ZXing), tampilan visual dan responsif di
  peramban/ponsel (ekstensi peramban tidak terhubung saat dikerjakan), cetakan layar di bawah 360 px, aksesibilitas
  keyboard. Centang setelah kamera dan tampilan dicoba di perangkat Android sungguhan.
- 1.6: `cd frontend && npm test && npm run build` -> 103 tes lulus (3 kali berturut-turut, stabil), build hijau; backend tetap 75 lulus.
  `finalizeSale` menyimpan penjualan + nomor struk + antrean sinkron + penghapusan keranjang dalam satu transaksi Dexie.
  Teruji: format `TKN-A3-20261209-0007`, urut per perangkat per hari, 20 penjualan serentak tanpa nomor kembar atau lubang,
  gagal di tengah transaksi (nomor tidak terpakai, keranjang utuh), ketukan ganda menghasilkan satu penjualan, penjualan
  menyimpan salinan harga, baseQty mengikuti konversi, bertahan setelah aplikasi dibuka ulang, lencana "belum terkirim".
  Nomor struk unik juga dijaga indeks `&receiptNo` di basis data lokal. BELUM ADA: pengiriman ke server (`POST /api/sync`,
  tugas 2.1) sehingga antrean hanya bertambah; pembayaran (2.2) sehingga `payments` masih kosong dan tombol bertuliskan
  "Selesaikan", bukan "Bayar"; tidak diuji dua tab/perangkat sungguhan (hanya serentak dalam satu basis data).
  Utang dari 1.5 tetap: kamera dan tampilan visual di perangkat sungguhan.
- 2.1: `cd backend && php artisan test` -> 94 lulus, 433 asersi; `cd frontend && npm test && npm run build` -> 119 lulus, build hijau.
  Server: operasi yang diulang menjadi `duplicate` dan tidak menimpa data tersimpan; satu operasi buruk tidak menggagalkan
  yang lain; angka palsu ditolak (total, subtotal, diskon, baseQty vs konversi, pecahan, pembulatan di luar ±250 yang
  menyamar sebagai diskon); kasir harus sama dengan pengguna yang masuk; nomor struk harus milik perangkat itu; nomor struk
  kembar ditolak; diskon di atas batas peran diterima tetapi ditandai `discount_over_limit` (+ log audit); Stock clerk 403;
  perangkat dicabut 401. Klien: kirim bergelombang (50), `sent` yang tertinggal dikirim ulang, jaringan putus/500/jawaban rusak
  menjaga baris tetap antre, 401 dilempar tanpa data hilang, ditolak server ditandai `rejected` dan tidak dikirim ulang,
  dua pemanggilan serentak tidak mengirim ganda. Kontrak klien-server dijaga fixture bersama `docs/contract/sale-sync.json`
  (tes klien dan tes server memakainya; mutasi nama field membuatnya gagal), dan sekali dibuktikan manual ke server
  sungguhan (kirim pertama `acknowledged`, ulang `duplicate`, satu penjualan tersimpan). Tes konflik stok dipindah ke 3.6.
  BELUM DIUJI: unggahan serentak sungguhan dari dua proses ke MySQL (hanya jalur `UniqueConstraintViolationException`
  yang dibuat lewat urutan biasa di SQLite), beban/latensi, jam perangkat yang salah (waktu `created_at` dipercaya
  apa adanya), pembersihan baris `acknowledged` di antrean lokal, dan tampilan lencana "ditolak" di perangkat nyata.
- 2.2: `cd backend && php artisan test` -> 99 lulus; `cd frontend && npm test && npm run build` -> 147 lulus, build hijau.
  Pustaka `settle`: tunai pas/lebih (kembalian)/kurang, QRIS pas dan tidak boleh melebihi sisa, terpisah QRIS+tunai (kembalian
  hanya dari tunai), pembayaran setelah lunas ditolak, nol/negatif/pecahan ditolak, total nol sah tanpa pembayaran, tombol
  tunai cepat. Penjualan tidak bisa disimpan di perangkat (`finalizeSale`) bila tidak lunas persis atau catatan tidak konsisten:
  basis data tidak tersentuh dan nomor struk tidak terpakai. Server menolak penjualan belum dibayar, kurang, lebih, kembalian
  atau uang diterima yang tidak cocok, QRIS berkembalian, metode asing (kasbon), jumlah nol/pecahan; menyimpan `sale_payments`
  (tunai di laci = jumlah `amount` tunai, siap dipakai tutup shift 2.4). Layar: lembar bayar dengan uang pas, kembalian
  langsung, QRIS dikonfirmasi manual ("Pembayaran sudah masuk"), kekurangan ditampilkan, QRIS tersembunyi bila dimatikan di
  pengaturan atau gambar belum ada. Kontrak klien-server (fixture bersama) kini berisi pembayaran terpisah QRIS + tunai
  berkembalian dan lulus di kedua sisi.
  BELUM ADA/DIUJI: pembayaran kasbon dan saldo kelebihan bayar (dipindah ke 4.3); rekonsiliasi QRIS otomatis (sengaja manual,
  tanpa nomor referensi); struk (2.3); tampilan lembar bayar di perangkat nyata (utang 1.5 tetap); server tidak memeriksa
  apakah QRIS sedang dimatikan saat penjualan offline lama tiba (sengaja: penjualan yang sudah terjadi tidak ditolak).
- 2.3: `cd backend && php artisan test` -> 100 lulus; `cd frontend && npm test && npm run build` -> 196 lulus, build hijau.
  Teruji: tata letak struk 58 mm (32 kolom) dan 80 mm (48 kolom) tanpa baris melebihi lebar, pelipatan nama panjang,
  pembulatan sebagai baris sendiri (+/-), diskon, pembayaran terpisah dengan kembalian, penanda SALINAN (cetak ke-N) dan
  pencatatan pemberian hanya setelah berhasil (cetak/PDF/WhatsApp; hanya melihat tidak dihitung; serentak tanpa nomor kembar);
  byte ESC/POS persis (init, tebal, LF, umpan, potong; aksen/emoji menjadi ASCII); PDF berstruktur sah (offset xref menunjuk
  tepat tiap objek, panjang stream, lebar halaman per kertas, tanda kurung diloloskan); pengiriman Bluetooth bergelombang dan
  putus di tengah (galat membawa jumlah byte terkirim, sambung ulang pada cetak berikutnya); nomor WhatsApp dinormalkan dan
  yang tak masuk akal ditolak; printer dimatikan lewat pengaturan (`printer_enabled`) menyembunyikan tombol Cetak. Mutasi
  pencatatan pemberian PDF membuat tes gagal (dibuktikan).
- 2.4: `cd backend && php artisan test` -> 124 lulus, 612 asersi; `cd frontend && npm test && npm run build` -> 222 lulus (8 putaran
  berturut-turut tanpa gagal), build hijau. Server: buka shift (satu terbuka per kasir, modal bulat >= 0, kasir/perangkat harus
  cocok), kas masuk/keluar (alasan wajib, jumlah bulat > 0, tipe sah, di dalam jendela shift), tutup shift (terkunci; tutup kedua
  ditolak; duplikat diabaikan). Operasi offline yang tiba tidak berurutan: yang merujuk shift belum tiba dijawab `retry`
  (bukan ditolak) dan berhasil setelah shift tiba; penjualan/kas yang terjadi di dalam shift diterima walau tiba setelah
  penutupan, sedangkan yang bertanggal setelah penutupan ditolak. Selisih = hitungan - (modal + tunai dihitung + kas masuk
  - kas keluar), dihitung ulang server dari data yang diterima (QRIS dan kembalian tidak masuk laci), berubah bila
  penjualan terlambat tiba, dan `reconciled` hanya benar bila jumlah penjualan/kas yang diklaim perangkat sudah semua tiba.
  Laporan shift hanya untuk Owner dan Manager (Kasir 403). Klien: penjualan wajib punya shift terbuka (ditolak sebelum
  menyentuh basis data), hitungan tutup BUTA (fungsi dan layar tidak memuat jumlah seharusnya/selisih; dibuktikan tes),
  konfirmasi sebelum menutup, terkunci setelah tutup (tidak bisa menjual atau mencatat kas), antrean dikirim urut waktu
  kejadian, buka shift ditolak membuat operasi yang bergantung padanya ikut ditolak. Kontrak operasi shift dijaga fixture
  bersama `docs/contract/shift-sync.json` (mutasi nama field membuat tes gagal; terbukti).
  BUG NYATA yang ditemukan tes dan sudah diperbaiki: (a) waktu perangkat berzona selain UTC (mis. +07:00) tersimpan tanpa
  konversi dan perbandingan waktu memakai teks ISO sehingga penanda `activity_after_close` tidak muncul; kini semua waktu
  dinormalkan ke UTC (`App\Support\Time`), termasuk waktu penjualan dari 2.1; (b) transaksi penyimpanan penjualan belum
  mendaftarkan tabel `shifts`; (c) baris yang ditolak karena shift-nya ditolak ditimpa kembali menjadi antre oleh jalur
  "coba lagi"; (d) tes komponen flaky karena menunggu waktu tetap, kini menunggu kondisi siap.
  BELUM ADA: laporan shift untuk Owner di layar (hanya API; masuk 6.3); Owner/Manager belum bisa menutup paksa shift yang
  lupa ditutup atau perangkat yang hilang (lihat utang U13); retur tunai dan void (2.5, 2.6) belum mengurangi laci.
- 2.5: `cd backend && php artisan test` -> 156 lulus, 1062 asersi; `cd frontend && npm test && npm run build` -> 269 lulus (6 putaran
  berturut-turut tanpa gagal), build hijau. Hitungan nilai refund (`allocate` + pembulatan kumulatif) ditulis di TypeScript dan PHP
  dan diuji dengan berkas vektor bersama `docs/contract/refund-vectors.json` yang dibuat dengan python sebagai referensi ketiga
  yang independen; ditambah tes sifat acak (alokasi selalu berjumlah tepat total struk; retur sampai habis dalam pecahan apa pun
  berjumlah tepat alokasi baris; bertahap = sekaligus). Server: refund dihitung ulang dan nilai dari perangkat ditolak bila beda;
  jumlah retur tidak boleh melebihi dibeli dikurangi yang sudah diretur (berurutan, dikunci per struk); batas hari dari
  pengaturan (tepat batas boleh, lewat sedikit ditolak, 0 = retur dimatikan, sebelum penjualan ditolak); pengembalian dana harus
  lunas persis dan per metode tidak melebihi yang dibayarkan lewat metode itu (dibagi lintas beberapa retur pada struk yang
  sama); metode yang tidak dipakai struk ditolak; operasi yang merujuk struk/shift belum tiba dijawab `retry`; identitas
  kasir/perangkat/nomor retur diperiksa; retur di shift yang sudah tutup pada waktu itu ditolak; retur tunai mengurangi laci
  shift PEMROSES (QRIS tidak), dan selisih shift ikut benar (kontrak gabungan buka-kas-penjualan-retur-tutup berselisih 0).
  Klien: pencarian struk dari server (lintas perangkat) dengan cadangan lokal, retur lokal belum terkirim ikut dihitung dan yang
  sudah acknowledged/rejected tidak dihitung dua kali, ketukan ganda/serentak hanya menyimpan satu retur, tanpa shift ditolak
  sebelum menyentuh basis data, nomor `RTN-{perangkat}-{tanggal}-{urut}`. Mutasi batas jumlah (klien) dan batas per metode
  (server) membuat tes gagal (dibuktikan).
  PERBAIKAN yang ditemukan saat merancang: penutupan shift belum mengklaim jumlah retur yang dibuatnya, sehingga `reconciled`
  bisa benar padahal ada retur yang belum tiba; kini `returns_count` ikut diklaim dan diperiksa (teruji).
  BELUM ADA: dampak retur ke stok (3.1/3.6), kredit toko (4.3), tukar dengan saling-hitung otomatis (tukar = retur lalu
  penjualan baru), struk/bukti retur, laporan retur (6.1).
- 2.6: `cd backend && php artisan test` -> 187 lulus, 1253 asersi; `cd frontend && npm test && npm run build` -> 292 lulus (6 putaran
  berturut-turut tanpa gagal), build hijau. Desain persetujuan: PIN Owner/Manager diperiksa SERVER lewat `POST /api/approvals`
  (online) dan yang kembali ke perangkat hanya token sekali pakai (berlaku 5 menit, terikat ke tujuan, struk, dan perangkat;
  hanya hash yang disimpan). PIN tidak pernah tersimpan di IndexedDB, antrean, atau memori komponen (dibuktikan tes). Pilihan
  lain ditolak karena tidak aman (hash PIN di perangkat bisa ditebak habis; PIN mentah dalam antrean tersimpan polos).
  Konsekuensi yang jujur: void butuh sinyal. Server: void hanya di shift penjualan itu dan sebelum shift ditutup (menurut
  waktu kejadian), tidak bisa dua kali, tidak bisa bila sudah ada retur, alasan wajib, token harus sah/belum dipakai/untuk
  struk dan perangkat itu/dalam 5 menit dinilai terhadap waktu KEJADIAN (operasi offline yang tiba terlambat tetap sah);
  struk tetap ada berstatus `void` dan nomornya tidak dipakai ulang; tunai struk void keluar dari harapan laci; struk void
  tidak bisa diretur; penutupan shift kini juga mengklaim jumlah void. Log audit `sale.voided` memuat siapa (kasir),
  apa (nomor struk dan nilai), kenapa (alasan), disetujui siapa, dan kapan; `approval.granted/denied` juga tercatat.
  Jawaban persetujuan gagal sengaja seragam (salah PIN, pengguna tidak ada, bukan Owner/Manager, terkunci). Kontrak void dijaga
  fixture `docs/contract/void-sync.json`.
  CACAT KEAMANAN YANG SAYA BUAT SENDIRI DAN SUDAH DIPERBAIKI: awalnya persetujuan memakai kunci akun yang sama dengan login,
  sehingga seorang kasir bisa sengaja salah PIN lima kali untuk MENGUNCI manajer dari login. Kini percobaan persetujuan dibatasi
  terpisah (5 salah per kasir-per-penyetuju menutup kasir itu 15 menit; 20 salah dari siapa pun menutup persetujuan untuk
  penyetuju itu 1 jam dan mencatat `approval.under_attack`), tanpa menyentuh login (teruji: manajer tetap bisa login).
  CELAH TES YANG DITEMUKAN MUTASI: mematikan pemeriksaan "token sekali pakai" tidak membuat tes gagal karena jalur lain
  kebetulan menolak; ditambah tes yang mengisolasinya dan mutasi diulang (kini tertangkap). Mutasi lain tertangkap: masa
  berlaku token, batas shift penjualan (server), batas shift (klien).
  BELUM ADA: layar peninjauan void/penolakan untuk Owner (hanya log audit via API); pengembalian QRIS pada void hanya diingatkan
  ke kasir, tidak ada konfirmasi pengembaliannya; token disimpan di perangkat sampai tersinkron (sekali pakai dan kedaluwarsa).
- 2.7: `cd backend && vendor/bin/pint --test && php artisan test` -> pint lulus, 615 lulus, 5025 asersi; `cd frontend && npm test && npm run build` ->
  526 lulus, build hijau. Mesin promo ada di dua tempat (`frontend/src/lib/promo.ts`, `backend/app/Support/Promos.php`) dan keduanya
  lulus 36 vektor bersama `docs/contract/promo-vectors.json` (jenis, jendela tanggal/hari/jam termasuk lewat tengah malam, satuan,
  menumpuk atau tidak, batas potongan, pembulatan persen). Server: Owner membuat/mengubah promo (validasi per jenis, harga promo harus
  di bawah harga normal, paket harus lebih murah daripada satuan), penjual membaca yang masih berlaku, peran lain 403 (masuk
  `RoleMatrixTest`); penjualan dengan promo diterima bila aritmetika konsisten, ditolak bila total/rincian/potongan per baris tidak
  cocok, dan DITANDAI `promo_mismatch` (tetap diterima) bila promo yang diklaim tidak ada, di luar jamnya pada saat penjualan, atau
  nilainya tidak sama dengan hitungan ulang server. Potongan promo tidak dihitung ke batas diskon manual kasir. Klien lama tanpa field
  promo tetap bisa sinkron. Kontrak `sale-sync.json` dan `kasbon-sync.json` diperbarui (klien selalu mengirim `promo_discount`,
  `promos`, `promoDiscount`). Keputusan sementara untuk aturan menumpuk (komentar di `promo.ts`): promo tidak menumpuk tidak berlaku pada
  baris berdiskon manual; satu promo tidak menumpuk terbesar per baris, promo menumpuk ditambahkan; belanja minimum tidak menumpuk
  tidak berlaku bila ada promo baris. Pertanyaan 69 dan 70.
- 6.6: `cd backend && vendor/bin/pint --test && php artisan test && composer audit` -> pint lulus, 623 lulus, 5076 asersi, "No security vulnerability
  advisories found"; `cd frontend && npm audit --omit=dev` -> 0 kerentanan. Header di setiap jawaban API (`SecurityHeaders`: nosniff, X-Frame-Options DENY,
  Referrer-Policy no-referrer, CSP `default-src 'none'`, HSTS hanya lewat HTTPS, `Cache-Control: no-store` untuk jawaban berautentikasi); CORS
  (`config/cors.php`) tanpa asal asing secara bawaan dan tanpa `*`, hanya header yang dipakai klien; `php artisan tokoin:preflight` menolak (kode 1)
  konfigurasi produksi yang tidak aman (debug menyala, bukan https, LOG_LEVEL=debug, CORS `*`, sqlite, kunci kosong) dan lulus pada konfigurasi aman;
  tes memeriksa PIN dan token tidak masuk daftar flash galat, log audit, maupun `storage/logs/laravel.log` setelah login gagal dan persetujuan.
  CI kini menjalankan pint, `composer audit`, dan `npm audit --omit=dev`.
- 6.7: `cd backend && DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33077 DB_DATABASE=tokoin_test DB_USERNAME=root php artisan test` terhadap MySQL sungguhan
  (instance sementara, versi 26.10, bukan 8.4) -> 623 lulus, 5075 asersi; SQLite -> 623 lulus. Lari pertama di MySQL menemukan 5 tes yang mengandalkan id mulai dari 1
  (SQLite mengulang id setelah rollback, MySQL tidak); keduanya tes, bukan produk, dan sudah diperbaiki. Dengan konfigurasi produksi (APP_ENV=production, APP_DEBUG=false,
  APP_URL https, LOG_LEVEL=warning, TRUSTED_PROXIES) terhadap basis data MySQL kosong: `php artisan migrate --force` (semua migrasi DONE), `config:cache`, `route:cache`,
  `tokoin:preflight` (kode keluar 0), `schedule:list` (tokoin:expire-orders tiap 15 menit), `tokoin:ledger-check` dan `tokoin:stock-check` (kode keluar 0). Bagian `TRUSTED_PROXIES`
  baru: dibaca lewat `config/app.php` agar tetap bekerja setelah `config:cache` (tes: header `X-Forwarded-Proto` hanya dipercaya dari proxy yang terdaftar). Perintah akun pertama
  (`tokoin:create-owner`, `tokoin:create-device`) dicek sesuai `--help`-nya. Bagian pekerja antrean menyatakan apa adanya: tidak ada pekerjaan yang diantrekan di kode.
- 6.8: `cd backend && DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=33077 DB_DATABASE=tokoin_concurrency DB_USERNAME=root DB_PASSWORD= CONCURRENCY_ALLOW_WIPE=yes php tests/Concurrency/concurrency.php --sales=200 --workers=8`
  -> kode keluar 0, 24 pemeriksaan ok (skrip menolak jalan kecuali basis datanya berakhiran `_test`/`_concurrency`, karena menjalankan `migrate:fresh`). Skenario lewat HTTP
  sungguhan dengan curl_multi: A unggahan ganda (12 kiriman sama sekaligus -> 1 diterima, 11 duplicate, stok turun sekali); B dua perangkat menjual barang terakhir
  (keduanya diterima, stok -1, tepat satu bendera stok negatif); C tutup shift ganda (id sama dan id berbeda -> tepat satu berhasil, hitungan kas tidak ditimpa); C2 buka shift
  ganda untuk kasir yang sama (tepat satu); D pembayaran utang ganda (utang turun sekali); E beban 200 penjualan lewat 8 pekerja (semua diterima, 158.7/dtk, p50 50 ms,
  p95 107 ms, maks 172 ms) lalu `tokoin:stock-check` dan `tokoin:ledger-check` lulus. MERAH SEBELUM PERBAIKAN (lari pertama, kode yang sama tanpa perbaikan): 11 pemeriksaan gagal,
  118 deadlock MySQL 1213 pada `update items set stock_qty` (117 dari 200 penjualan dan salah satu dari dua penjualan barang terakhir menjadi HTTP 500), tutup shift dengan id sama
  diakui 6 kali, tutup shift dengan id berbeda diakui 4 kali (penutupan saling menimpa), dan kasir bisa membuka beberapa shift. Perbaikan: `StockLedger::post` mengunci baris barang
  lebih dulu; `SaleIngestor` mengunci semua barang penjualan dalam urutan id sebelum menulis dan mengulang transaksi sampai 3 kali bila tetap terkena deadlock; `ShiftIngestor` membuka
  dan menutup shift di dalam transaksi dengan kunci baris. Setelah perbaikan: pint lulus, `php artisan test` 624 lulus di SQLite dan 624 lulus di MySQL.
- 6.5: `cd backend && vendor/bin/pint --test && php artisan test` -> pint lulus, 635 tes: 634 lulus + 1 dilewati (tes MySQL) di SQLite; dengan `DB_CONNECTION=mysql ... DB_DATABASE=tokoin_test` -> 635 lulus, 5135 asersi,
  termasuk tes yang menjalankan `mysqldump` sungguhan, mengenkripsi, memulihkan ke basis data sementara lewat klien `mysql`, menjalankan `tokoin:ledger-check` dan `tokoin:stock-check` terhadapnya, dan memastikan
  basis data sementara sudah dihapus. Yang dibuktikan tes: AES-256-GCM bolak-balik, IV acak (dua enkripsi sama berbeda), kunci salah / satu bit diubah / berkas asing / kunci tidak sah ditolak, isi tidak
  muncul sebagai teks biasa di berkas cadangan, tidak ada dump mentah tertinggal, hak berkas 0600, tanpa kunci perintah menolak dan tidak menulis apa pun, retensi menyimpan N terbaru dan tidak menyentuh berkas
  lain, `tokoin:backup-verify` lulus pada cadangan baik dan GAGAL (kode 1) pada cadangan yang diubah, kunci salah, dan data yang buku besarnya tidak konsisten, basis data hidup tidak disentuh, koneksi bawaan
  dikembalikan, dan `tokoin:backup-decrypt` tidak menimpa berkas. TEMUAN: uji pemulihan MySQL pertama GAGAL (`ERROR 3546 ... GTID_PURGED cannot be changed`): dump bawaan `mysqldump` tidak bisa dipulihkan
  di server ber-GTID; diperbaiki dengan `--set-gtid-purged=OFF` (dilewati untuk MariaDB) dan sejak itu lulus. Jadwal harian `tokoin:backup` terdaftar hanya bila `BACKUP_KEY` terisi.
- 6.1: `cd backend && vendor/bin/pint --test && php artisan test` -> pint lulus; SQLite 655 tes (654 lulus + 1 dilewati), MySQL (`DB_CONNECTION=mysql ... DB_DATABASE=tokoin_test`) 655 lulus, 5330 asersi.
  `cd frontend && npx vue-tsc -b && npm test && npm run build` -> tipe bersih, 549 lulus (35 berkas), build hijau. API `GET /api/reports/{sales,items,cashiers,dead-stock}` (Owner dan Manager) dan
  `/reports/stock-value` (Owner), `?format=csv` untuk semuanya. Yang dibuktikan tes: penjualan harian menurut JAM TOKO (20:00 UTC = 03:00 WIB tercatat di hari berikutnya), hari kosong tetap muncul,
  penjualan void tidak masuk omzet tetapi dihitung terpisah, retur mengurangi omzet, pengelompokan bulanan, campuran metode bayar; margin barang = omzet bersih - harga pokok (harga pokok per baris dicatat saat
  penjualan diterima: kolom baru `sale_lines.cost_total`), retur barang bisa-dijual mengembalikan biaya sedangkan retur rusak tidak, barang tanpa penjualan tetap tampil (penjual paling lambat), ringkasan per
  kategori, penjualan lama tanpa biaya ditandai `cost_incomplete`; Manager TIDAK menerima kolom/nilai biaya dan margin (dites pada isi jawaban mentah), nilai stok khusus Owner (Manager dan Kasir 403, masuk
  `RoleMatrixTest`); stok mati hanya barang tua yang bertumpuk dan tak laku dalam N hari (barang baru dan yang baru laku tidak termasuk); kinerja kasir (struk, batal, retur, shift, selisih kas); stok negatif
  tidak dihitung di nilai stok; validasi rentang (terbalik, > 366 hari, format salah, group/days salah) -> 422; CSV ber-BOM UTF-8 dengan sel berawalan `=` dinetralkan agar tidak jadi rumus. Klien: rentang
  siap pakai (hari ini/7 hari/bulan ini termasuk pergantian bulan dan tahun), kolom biaya hilang otomatis bila server tidak mengirimnya, tabel teks dan PDF A4 berhalaman banyak (potret/lanskap menurut lebar,
  offset xref diperiksa), unduh CSV membawa token, layar: ganti rentang memuat ulang, terlaris/paling lambat/per kategori, offline menjelaskan sebabnya, galat server tampil, data kosong menonaktifkan unduh.
  Dua galat ditemukan tes saat menulis ini dan diperbaiki: closure by-reference di laporan kasir, dan laporan kosong yang membuat tabel teks error.
- 6.2 dan 6.3: `cd backend && vendor/bin/pint --test && php artisan test` -> pint lulus; SQLite 664 tes (663 lulus + 1 dilewati), MySQL 664 lulus, 5416 asersi. `cd frontend && npx vue-tsc -b && npm test && npm run build` -> tipe bersih,
  561 lulus (37 berkas), build hijau. Gambar referensi `dashboard-confidency-order-queue.png` dilihat sebelum menulis: baris enam kartu Quick Stats (angka besar, chip delta hijau/merah, keterangan), kotak pencarian, tab status
  di atas tabel, chip status berwarna. API `GET /api/reports/overview` (Owner dan Manager) dan `GET /api/reports/day-summary` (Owner). Dibuktikan: enam kartu (omzet, struk, rata-rata belanja, margin untuk Owner / retur untuk
  Manager, piutang menunggak, stok menipis) dengan persen perubahan terhadap KEMARIN yang benar (7.000 vs 5.000 = +40%, margin 1.400 vs 2.000 = -30%) dan kosong (bukan 0%/tak terhingga) bila kemarin nol; Manager tidak menerima kata
  "margin" sama sekali di jawaban; teks ringkasan memuat omzet+delta, struk, margin, campuran bayar, terlaris, selisih kas shift yang ditutup hari itu, piutang menunggak, stok menipis, pesanan baru; tautan `wa.me` ke
  `whatsapp_number` pemilik berisi teks yang sama (null bila nomor belum diisi); Manager dan Kasir 403 (masuk `RoleMatrixTest`). Klien: kartu dan chip delta (naik hijau, turun merah, sama abu-abu, tanpa pembanding tanpa chip),
  tab Semua/Baru/Diproses/Selesai-Batal dengan hitungan yang jumlahnya = semua pesanan, pencarian nama/kode digabung tab, setiap status server punya label dan warna, ringkasan WhatsApp hanya menjadi tautan bila lolos `safeWhatsappUrl`
  (tautan `javascript:` ditolak, teks tetap bisa disalin), Manager tanpa tombol ringkasan dan tanpa kartu margin, offline dan galat server dijelaskan.
- 6.4: `cd frontend && npx vue-tsc -b && npm test && npm run build` -> tipe bersih, 590 lulus (41 berkas, dua putaran berturut-turut stabil), build hijau, `npm audit --omit=dev` 0 kerentanan; `cd backend && vendor/bin/pint --test && php artisan test`
  -> pint lulus, 665 tes: 664 lulus + 1 dilewati di SQLite, 665 lulus di MySQL. Desain: kunci data acak 32 byte dibungkus kunci turunan PIN (PBKDF2-SHA256, 310.000 putaran, garam acak) dan disimpan sebagai catatan brankas per pengguna;
  data dienkripsi XChaCha20-Poly1305 (pustaka baru `@noble/ciphers`, diaudit, 0 kerentanan) di lapisan DBCore Dexie. Cipher SINKRON dipilih karena WebCrypto asinkron membuat transaksi IndexedDB tertutup sendiri; WebCrypto hanya
  untuk PBKDF2 saat membuka kunci. Satu basis data per pengguna (`tokoin-u<id>`), selaras dengan aturan server bahwa `cashier_id` harus pengguna yang masuk. Tabel terenkripsi: penjualan, antrean sinkron, retur, void, shift,
  kas masuk/keluar, keranjang, dan pelanggan; kolom berindeks tetap terbaca (nomor struk, waktu, id shift, status) agar pencarian jalan, kecuali pelanggan (hanya `id`) supaya nama tidak bocor lewat indeks. Dibuktikan dengan
  membaca isi MENTAH IndexedDB tanpa middleware: tidak ada nama, nominal, nomor telepon, atau nama kasir; kolom berindeks tetap bisa dicari/diurutkan/dihitung; nomor struk unik tetap ditegakkan; update/put/delete/bulkGet, `each`,
  `filter`, dan transaksi multi-tabel seperti `finalizeSale` tetap bekerja dan transaksi gagal tetap membatalkan semuanya; kunci salah atau data yang diubah satu bit di disk MENOLAK membaca (bukan data palsu). Alur: aplikasi
  meminta PIN setiap dibuka (token sesi di perangkat tidak cukup membuka data), PIN salah tetap terkunci, PIN benar membuka data pengguna itu saja, "Lupa PIN" butuh konfirmasi dan menghapus data lokal pengguna itu, PIN yang benar menurut
  server tetapi tidak cocok dengan data lama (PIN diganti) ditahan sampai pengguna memilih menghapus, sesi tersimpan tanpa brankas diminta masuk ulang, dan basis data lama tanpa enkripsi dibuang saat brankas pertama dibuat.
  Pencabutan: server kini menjawab 401 dengan `code: device_revoked` (dikenali dari header `X-Device-Key` karena token perangkat yang dicabut sudah dihapus; kunci asing atau tanpa kredensial tidak pernah dilaporkan "dicabut"),
  dan klien menghapus SEMUA basis data pengguna, catatan kunci, sesi, dan kunci perangkat; token habis biasa (`unauthenticated`) tidak menghapus apa pun. Tes mencakup kedua sisi.
- 5.4: `cd backend && vendor/bin/pint --test && php artisan test` -> pint lulus; SQLite 687 tes (686 lulus + 1 dilewati), MySQL 687 lulus, 5604 asersi. `cd frontend && npx vue-tsc -b && npm test && npm run build` -> 599 lulus (43 berkas), build hijau.
  Server: zona antar (Owner), jam ambil harian di pengaturan, katalog publik hanya menampilkan zona aktif; ongkos dan total dihitung server (kiriman klien diabaikan) dan disalin ke pesanan; jam ambil lewat / di luar 7 hari / zona nonaktif / alamat pendek ditolak.
  Penjualan yang membawa `order_id` menutup pesanan (`done`), melepas reservasi, stok berkurang sekali; pesanan yang tidak terbuka atau sudah ditutup penjualan lain -> diterima tetapi ditandai `order_not_open`. Void membuka lagi pesanan dan menahan stoknya;
  retur penuh mengembalikan harga barang tanpa ongkos antar (server dan klien). Klien: pilihan ambil/antar di katalog dengan ongkos di perkiraan total; "Jadikan penjualan" mengisi keranjang dengan harga yang dijanjikan (tanpa promo dan pembulatan baru),
  bertahan setelah aplikasi dibuka ulang, tidak bisa dimuat dua kali; ongkos tampil di keranjang dan struk.
- 1.5 (2026-12-11): `cd frontend && npm run test:e2e` (butuh Google Chrome terpasang dan PHP) -> 19 lulus, 2 dilewati (tes papan ketik hanya desktop), dua lari berturut-turut; `npm test` -> 604 lulus; `npm run build` hijau; `cd backend && php artisan test` -> 688 tes, 687 lulus + 1 dilewati.
  Tiga ukuran layar (ponsel 412x839, ponsel kecil 360x640, desktop). Kamera tiruan Chrome diberi video barcode EAN-13: BarcodeDetector asli dan cadangan ZXing sama-sama memasukkan barang, peredam mencegah baca ganda. Juga: pemindai USB, cari salah ketik,
  favorit, tahan/lanjutkan dua keranjang, jual tunai sampai struk dan diterima server, tutup shift, papan ketik saja (fokus terkunci di lembar, Esc, fokus kembali), tanpa geser ke samping, konsol tanpa galat.
  Bug nyata yang ditemukan tes ini dan sudah diperbaiki: (1) di ponsel tombol "Tutup keranjang" menutupi "Bayar" sehingga tidak bisa membayar; (2) buka/tutup shift tidak dikirim ke server sampai ada penjualan berikutnya; (3) nomor struk/retur mulai lagi dari 0001 untuk
  kasir kedua di ponsel yang sama, setelah "Lupa PIN" (akibat basis data per pengguna di 6.4), atau pada pemasangan baru -> penjualannya ditolak server; kini ada penghitung tingkat perangkat dan server mengirim nomor terakhir saat masuk;
  (4) di 360 px tombol header memakan tiga baris dan nominal keranjang terpotong. Belum masuk CI.
- 3.1: `cd backend && php artisan test` -> 214 lulus, 1404 asersi; `cd frontend && npm test && npm run build` -> 301 lulus (5 putaran
  berturut-turut tanpa gagal), build hijau. `StockLedger` adalah satu-satunya penulis stok: tiap perubahan = satu baris mutasi
  bertanda (satuan dasar, jenis, rujukan, waktu KEJADIAN, pengguna, perangkat); saldo = jumlah mutasi; `items.stock_qty` hanya
  salinan cepat yang diubah dalam transaksi yang sama, dan `php artisan tokoin:stock-check` (dan `StockLedger::drift()`) membuktikan
  keduanya sama (teruji mendeteksi penyimpangan). Mutasi tidak bisa diubah/dihapus (model menolak). Pasangan (jenis, rujukan) unik
  sehingga operasi sinkron yang diulang (penjualan, void) tidak pernah mengurangi/menambah stok dua kali. Penjualan mengurangi
  satuan DASAR (2 karton = 80 pcs); penjualan ditolak tidak menyentuh stok; stok BOLEH negatif (penjualan offline terlambat
  diterima; penandaan di 3.6); void mengembalikan tepat sekali; retur layak jual menambah sesuai satuan jual; retur rusak =
  `return_in` + `damaged_out` (stok bersih tetap, jejak ada). Koreksi manual (`POST /api/stock/adjustments`, Owner/Manager/
  Stock clerk): alasan wajib dan arahnya harus cocok (rusak/hilang/kedaluwarsa hanya mengurangi, ditemukan hanya menambah,
  koreksi bebas), idempoten lewat `client_id`, stok awal hanya Owner dan hanya untuk barang tanpa riwayat, tercatat di log audit
  dengan sebelum/sesudah. `GET /api/stock/{barang}/movements` memberi saldo berjalan dan `explained` (jumlah mutasi = stok). Tes acak
  25 langkah (penjualan/retur) menjaga saldo = jumlah mutasi. Klien: kartu barang menampilkan stok (stok server + operasi lokal
  yang belum terkonfirmasi: penjualan mengurangi, retur layak jual menambah, void mengembalikan; yang `acknowledged`/`rejected`
  tidak dihitung ulang); Habis/Minus diberi tanda tetapi tetap bisa dijual. Mutasi retur-rusak-tidak-ditiadakan dan
  void-tidak-mengembalikan-stok membuat tes gagal (dibuktikan).
  BUG SERIUS DARI 1.1 YANG DITEMUKAN DI SINI DAN SUDAH DIPERBAIKI: sinkron bertahap barang (`updated_since`) membandingkan kursor ISO
  sebagai TEKS dengan kolom waktu (spasi < "T"), sehingga perubahan di hari yang SAMA dengan kursor tidak pernah dikirim ke
  perangkat (harga dan stok yang berubah baru sampai saat hari berganti). Tes lama lolos karena memakai selisih dua hari.
  Kini dibandingkan sebagai waktu UTC (juga zona `+07:00`); filter `from/to` pada log audit dan laporan shift yang sama rawannya ikut
  diperbaiki. Tes regresi hari-yang-sama dan zona waktu ditambahkan; mengembalikan perbandingan teks membuat 3 tes gagal.
  BELUM ADA: layar koreksi stok/riwayat mutasi (hanya API); impor stok awal massal; PIN untuk koreksi di atas nilai tertentu;
  penerimaan barang (3.3), stok opname (3.4), stok minimum (3.5), batch/FEFO (3.2), penandaan stok negatif (3.6).
- 3.3: `cd backend && php artisan test` -> 248 lulus, 1591 asersi (34 tes baru; frontend tidak berubah). Penerimaan = satu faktur
  (`POST /api/purchases`, Owner/Manager/StockClerk) berisi baris (barang, satuan, jumlah, total baris) dengan `invoice_total`
  wajib sama dengan jumlah baris (selisih ditolak 422; diskon/pajak dimasukkan ke harga baris). Stok masuk lewat `StockLedger`
  (jenis `purchase`, satuan dasar). Biaya per satuan dasar = rata-rata bergerak atas stok di tangan:
  `(stok*biaya_lama + total_baris) / (stok + jumlah_dasar)`, bilangan bulat rupiah, dibulatkan setengah ke atas, dihitung dari TOTAL
  baris agar tidak ada pembulatan per satuan. Stok negatif dihitung 0; biaya lama 0 = belum diketahui sehingga biaya baru = biaya
  masuk (bukan rata-rata dengan nol). Dua baris barang yang sama berantai. Baris bonus (total 0) menurunkan rata-rata. Peringatan:
  `cost_increase` bila biaya masuk > biaya lama + `cost_alert_percent` (setting, bawaan 10; tepat di ambang tidak memicu) dan
  `below_cost` bila biaya rata-rata baru >= harga jual; harga saran mempertahankan rasio harga/biaya lama, dibulatkan ke atas
  Rp 100, TIDAK pernah mengubah harga jual otomatis. Satu transaksi: satu baris salah menolak seluruh faktur (stok dan biaya
  utuh). Idempoten dengan `client_id`; nomor faktur yang sama dari pemasok yang sama ditolak (pra-cek + indeks unik). Faktur dan
  baris tidak bisa diubah/dihapus; setiap penerimaan masuk log audit (total, jumlah peringatan). Staf gudang boleh menerima tetapi
  tidak melihat biaya, peringatan, atau harga saran (hanya Owner/Manager); GET faktur hanya Owner/Manager. Uji mutasi (rusak
  satu aturan, tes harus gagal): tanpa klem stok negatif, rata-rata dengan biaya 0, rata-rata diganti biaya terakhir, ambang `>=`,
  pembulatan ke bawah, cek total faktur dibuang, tanpa transaksi, staf gudang melihat biaya -> masing-masing menggagalkan tes;
  pra-cek faktur ganda dibuang tidak menggagalkan tes karena indeks unik database menangkapnya (pertahanan berlapis, disengaja).
  BELUM ADA: layar penerimaan, pencarian/impor faktur, pemasok utama per barang (dibutuhkan 3.5), koreksi/pembatalan penerimaan
  (sementara lewat koreksi stok), batch dan kedaluwarsa (3.2).
- 3.2: `cd backend && php artisan test` -> 275 lulus, 1733 asersi (27 tes baru); `cd frontend && npm test && npm run build` -> 308 lulus
  (3 putaran berturut-turut tanpa gagal), build hijau. Barang punya `tracks_expiry` (Owner yang mengubah). Barang itu menerima batch
  lewat faktur penerimaan: tanggal kedaluwarsa wajib (tidak boleh sudah lewat), barang tanpa pelacakan menolak tanggal; batch
  yang sama (barang, nomor, tanggal) dijumlahkan. Sisa batch = jumlah alokasi (`batch_allocations`, hanya ditambah, unik per
  (jenis, rujukan, batch)); stok barang tetap milik `StockLedger`. Penjualan mengambil FEFO dari batch yang masih layak pada
  TANGGAL PENJUALAN (hari kedaluwarsa itu sendiri masih boleh dijual); batch kedaluwarsa tidak pernah dialokasi; sisa batch tidak
  pernah negatif; kekurangan (stok awal, penjualan offline melebihi batch) jadi barang tanpa batch. Penjualan TIDAK ditolak
  (barangnya sudah keluar dari toko), tetapi bila batch layak habis sementara batch kedaluwarsa masih ada, dicatat
  `sale.sold_from_expired` di log audit (barang, jumlah, struk, kasir). Void mengembalikan ke batch asal persis sekali dan hanya
  sebesar yang tadinya diambil dari batch; retur layak jual kembali ke batch asal, retur rusak tidak. `GET /api/batches?status=`
  (expired = daftar pemusnahan, expiring dalam `expiry_warning_days`, ok, bawaan expired+expiring) dengan `loss_value` hanya untuk
  Owner/Manager; `POST /api/batches/{id}/write-off` memusnahkan SELURUH sisa batch yang sudah kedaluwarsa (idempoten dengan
  `client_id`, mengurangi stok lewat buku besar, masuk log audit); batch yang belum kedaluwarsa ditolak (koreksi stok biasa).
  `GET /api/items` membawa `tracks_expiry` dan `batches` [{expiry_date, qty}] (hanya barang dilacak); perubahan batch ikut sinkron
  bertahap karena tiap mutasi stok menaikkan `updated_at`. Kasir: bila semua batch yang tercatat sudah lewat tanggal (jam
  perangkat), kartu diberi "Kedaluwarsa", dikaburkan, dan penambahan ke keranjang (klik, scan, Enter) ditolak dengan pesan; satu
  batch layak sudah cukup membukanya; barang tanpa batch tercatat tidak diblokir. Uji mutasi (rusak satu aturan, tes harus
  gagal): urutan FEFO jadi urutan id, batch kedaluwarsa ikut dialokasi, hari kedaluwarsa tidak lagi layak jual, pengembalian tanpa
  batas, retur rusak ikut kembali, penandaan dibuang, musnahkan batch yang belum kedaluwarsa, kedaluwarsa lampau diterima, sisa
  batch boleh negatif -> masing-masing menggagalkan tes (9 dari 9). Frontend: blokir di `add()` dibuang dan `>=` jadi `>` ->
  menggagalkan tes.
  BELUM ADA: layar daftar kedaluwarsa/pemusnahan/penerimaan dengan batch, layar peninjauan `sale.sold_from_expired`, nomor batch
  saat jual (kasir tidak memilih batch). Void/retur layak jual atas batch yang sudah dimusnahkan mengembalikan barang ke batch itu
  (muncul lagi di daftar pemusnahan bila sudah kedaluwarsa); perilaku ini belum diputuskan pemilik.
- 3.4: `cd backend && php artisan test` -> 306 lulus, 1987 asersi (31 tes baru termasuk 7 baris matriks hak akses); frontend tidak berubah.
  Alur: buka opname per rak (`POST /api/stocktakes`, idempoten `client_id`) -> catat hitungan (`PUT .../counts`; beberapa satuan untuk
  barang yang sama dijumlahkan ke satuan dasar, kiriman berikutnya MENGGANTIKAN, nol sah) -> kirim (`submit`, minimal satu baris,
  setelah itu hitungan terkunci) -> Owner menyetujui (`approve`) atau menolak dengan alasan (`reject`). Stok sistem saat dihitung
  disimpan di server (`expected_qty`) dan TIDAK pernah dikirim ke penghitung; selisih (hitungan - stok saat dihitung), nilainya, dan
  stok sistem hanya terlihat oleh Owner/Manager SETELAH dikirim (nilai rupiah memakai biaya, jadi bukan untuk staf gudang). Saat
  disetujui, tiap baris berselisih wajib beralasan (damaged/expired/lost menurun saja, found menaik saja, correction bebas; `opening`
  ditolak) dan selisih DITERAPKAN KE STOK SAAT INI lewat `StockLedger` (jenis `stocktake`), bukan "set ke hitungan": penjualan sesudah
  penghitungan tetap terhitung. Satu kesalahan membatalkan seluruh persetujuan (tidak ada posting sebagian). Hanya status `submitted`
  yang bisa disetujui/ditolak; persetujuan tidak bisa diulang (tidak diposting dua kali). Barang yang sudah dikoreksi opname lain
  setelah dihitung ditolak ("hitung ulang"). Persetujuan masuk log audit (jumlah baris, plus, minus, nilai); buka/kirim/tolak juga.
  Hanya Owner yang menyetujui/menolak (Manager 403). Uji mutasi (rusak satu aturan, tes harus gagal): set ke hitungan, stok sistem
  bocor ke penghitung, arah alasan tidak dicek, selisih tanpa alasan dilewati, opname terbuka bisa disetujui, penjaga koreksi ganda
  dibuang, posting sebagian, Owner melihat selisih saat terbuka, hitung ulang menjumlah -> masing-masing menggagalkan tes (9 dari 9;
  mutasi "opname terbuka" awalnya lolos lewat jalur lain, tesnya diperkuat lalu terbukti gagal).
  BELUM ADA: layar penghitung dan layar tinjauan, impor hitungan dari pemindai, hitungan per batch (barang berkedaluwarsa
  dikoreksi sebagai stok tanpa batch), perekonsiliasian penjualan offline yang belum tiba saat menghitung (U40).
- 3.5: `cd backend && php artisan test` -> 323 lulus, 2126 asersi (17 tes baru termasuk 1 baris matriks hak akses); `cd frontend && npm test &&
  npm run build` -> 310 lulus (9 tes baru/ubah), build hijau. Barang punya `min_stock` (satuan dasar, bawaan 0) dan `supplier_id` (pemasok
  utama, boleh kosong), diatur Owner lewat API barang dan ikut ke perangkat. `GET /api/purchase-suggestions` (Owner/Manager/StockClerk)
  menghitung, per barang aktif: permintaan = penjualan BERSIH 28 hari terakhir dari buku besar stok (penjualan - void - retur layak jual;
  retur rusak masuk lalu keluar sehingga tidak mengurangi permintaan); titik pesan ulang = minimum + ceil(permintaan x lead time / 28);
  sasaran = minimum + ceil(permintaan x (lead time + `purchase_cover_days`, bawaan 7) / 28); barang masuk daftar bila stok <= titik pesan
  ulang dan sasaran - stok > 0, jumlah saran = sasaran - stok (stok negatif ikut ditutup). Semua bilangan bulat, dibulatkan KE ATAS. Dikelompokkan
  per pemasok (urut nama, "tanpa pemasok" di akhir) dengan lead time pemasoknya; jumlah juga diberikan dalam kemasan terbesar barang
  (`pack`: karton, faktor, jumlah kemasan dibulatkan ke atas). Perkiraan biaya (`est_cost`, `total_cost`) hanya untuk Owner/Manager;
  staf gudang melihat apa yang perlu dibeli tanpa harga beli; kasir 403. Hanya saran: tidak membuat pesanan, tidak mengubah apa pun.
  Kasir: label "Stok N" berwarna menipis bila stok <= stok minimum barang (ambang bawaan 5 bila belum diatur).
  Uji mutasi (rusak satu aturan, tes harus gagal): jendela 28 hari dibuang, void/retur diabaikan, retur rusak ikut mengurangi, pembulatan
  ke bawah, stok di atas titik tetap terdaftar, lead time diabaikan, stok minimum tidak dipakai, barang nonaktif ikut, biaya bocor ke staf
  gudang, kemasan terbesar jadi terkecil -> 10 dari 10 menggagalkan tes (pembulatan awalnya hanya tertangkap tes kemasan; ditambah tes
  permintaan pecahan).
  BELUM ADA: layar daftar belanja, pesan WhatsApp per pemasok, pengaturan stok minimum massal (impor CSV tidak membaca `min_stock`/pemasok),
  pesanan pembelian (barang yang sudah dipesan tetapi belum datang).
- 3.6: `cd backend && php artisan test` -> 341 lulus, 2269 asersi (18 tes baru termasuk 2 baris matriks hak akses); frontend tidak berubah.
  `StockFlags::afterPost` dipanggil `StockLedger::post` di transaksi yang sama setelah tiap mutasi baru: stok barang turun di bawah 0 ->
  dibuka SATU tanda per barang (indeks unik `open_item_id`; penyebab = jenis+rujukan mutasi pertama, waktu KEJADIAN penyebab, stok terendah
  diperbarui bila turun lagi); stok kembali >= 0 lewat mutasi apa pun (penerimaan, void, koreksi, opname) -> tanda DITUTUP otomatis dan
  mencatat apa yang menutupnya (tepat 0 sudah menutup). Tidak ada tombol "tutup" supaya tanda tidak bisa disembunyikan; negatif lagi
  = tanda baru dan riwayat tetap. Dibuka dan ditutup masuk log audit. Penjualan yang melewati stok tetap DITERIMA dan hasil sinkronnya
  memuat `negative_stock` [{item_id, name, stock_qty}] sehingga tidak ditimpa diam-diam; sinkron ulang tidak menandai dua kali.
  `GET /api/stock-flags?status=open|resolved|all` (Owner/Manager/StockClerk) memuat stok sekarang, stok terendah, penyebab, `late_minutes`
  (selisih waktu kejadian dan waktu server tahu: ukuran "penjualan offline terlambat"), ringkasan (`open`, `units_short`) dan
  `value_short` hanya untuk Owner/Manager; kasir 403. `POST /api/stock-flags/{id}/review` (Owner/Manager, catatan wajib) menandai
  sudah ditinjau tetapi TIDAK menutup tanda. Koreksi stok manual yang akan membuat stok < 0 ditolak 422 (tepat 0 boleh; ulangan
  `client_id` yang sudah diposting tetap dijawab duplikat); jadi negatif tidak lagi bisa datang dari koreksi manual. Uji mutasi (rusak satu
  aturan, tes harus gagal): tanda tak pernah dibuka, tepat 0 dianggap negatif, stok terendah tak diperbarui, tanda tak pernah ditutup,
  koreksi manual boleh negatif, koreksi tepat ke 0 ditolak, waktu kejadian diganti waktu tiba, nilai kerugian bocor ke staf gudang,
  perangkat tak diberi tahu, peninjauan menutup tanda -> 10 dari 10 menggagalkan tes.
  BELUM ADA: layar daftar tanda, pemberitahuan/ringkasan harian ke Owner, tampilan `negative_stock` di perangkat kasir (hasil sinkron
  dibawa tetapi belum dipakai), pemblokiran negatif akibat opname/pemusnahan batch (hanya ditandai).
- 4.1: `cd backend && php artisan test` -> 372 lulus, 2513 asersi (31 tes baru); frontend tidak berubah. Pelanggan (`customers`: nama,
  telepon 62..., catatan, aktif, `balance`) dan buku besar berpasangan (`ledger_transactions` + `ledger_entries`, hanya ditambah; model
  menolak ubah/hapus). `App\Support\Ledger` adalah SATU-SATUNYA penulis saldo: tiap transaksi wajib punya >= 2 entri, tiap entri tepat
  satu sisi (debit atau kredit) berupa bilangan BULAT positif, jumlah debit = jumlah kredit, akun dikenal, hanya akun piutang yang
  membawa pelanggan (dan wajib), pelanggan harus ada; yang salah ditolak (`InvalidArgumentException`) dan tidak menulis apa pun.
  Pembantu: `charge` (utang naik), `payment` (turun; bila melebihi, saldo negatif = toko berutang), `writeOff`, `opening`.
  (jenis, rujukan) unik sehingga operasi yang diulang tidak menulis dua kali (jumlah lain pada rujukan sama pun tidak masuk).
  `customers.balance` hanya salinan cepat yang diubah dalam transaksi yang sama; `Ledger::drift()`, `unbalanced()`, `trialBalance()` dan
  `php artisan tokoin:ledger-check` (kode 1 bila ada yang menyimpang) membuktikan keduanya sama. `Ledger::statement` = baris menurut waktu
  KEJADIAN dengan saldo berjalan dan `explained`. API: `GET /api/customers` (Owner/Manager/Cashier, memuat saldo), `POST`/`PATCH`
  (Owner/Manager; saldo tidak bisa diisi lewat API; pelanggan bersaldo tidak bisa dinonaktifkan), `POST .../opening-balance` (Owner,
  sekali per pelanggan, jumlah > 0, masuk log audit), `GET .../ledger` (Owner/Manager); staf gudang tidak melihat pelanggan.
  Tes properti: 400 operasi acak (charge/payment/writeOff/opening, 10% dikirim dua kali) atas 6 pelanggan dengan SEED tetap, dibandingkan dengan
  model independen (kamus sederhana di tes): tiap transaksi seimbang, neraca percobaan debit = kredit, tiap saldo = model, tiap rekening koran
  `explained`, total piutang = jumlah saldo. Uji mutasi (rusak satu aturan, tes harus gagal): transaksi tak seimbang diterima, entri dua sisi
  diterima, saldo tersimpan tak diperbarui, idempotensi dibuang, piutang tanpa pelanggan diterima, arah pembayaran terbalik, rekening koran
  urut id (bukan waktu kejadian), saldo awal dua kali, pelanggan bersaldo dinonaktifkan, entri bisa diubah, pelanggan tak dikenal diterima,
  tanda saldo terbalik -> 12 dari 12 menggagalkan tes.
  BELUM ADA: penjualan kasbon + batas + jatuh tempo (4.2), alokasi pembayaran + kelebihan bayar + kredit toko (4.3), umur piutang (4.4),
  layar pelanggan, daftar pelanggan di perangkat (offline), penghapusan data pribadi (lihat pertanyaan 39).
- 4.2: `cd backend && php artisan test` -> 403 lulus, 2675 asersi; `cd frontend && npm test && npm run build` -> 348 lulus (4 putaran
  berturut-turut tanpa gagal), build hijau. SERVER: pelanggan punya `credit_limit` (0 = setiap kasbon butuh persetujuan) dan `due_days` (kosong =
  setting `credit_default_due_days`), hanya Owner yang mengubah (Manager 403, perubahan masuk log audit). Penjualan menerima `customer_id` dan
  pembayaran `kasbon` (satu baris, tanpa uang diterima/kembalian, wajib pelanggan aktif yang dikenal); kasbon masuk buku besar (`charge`,
  rujukan `sale:{id}`, jatuh tempo = tanggal penjualan + hari tempo) dalam transaksi penjualan, laci shift tidak terpengaruh. Server TIDAK menolak
  kasbon di atas batas atau untuk pelanggan menunggak (barangnya sudah keluar): menandai `credit_over_limit` dan/atau `customer_overdue` (masuk
  `sale.flagged`), kecuali ada persetujuan sah. Batas dinilai terhadap saldo server saat penjualan TIBA (baris pelanggan dikunci); persis di batas
  boleh. Menunggak = utang terbuka dengan jatuh tempo SEBELUM tanggal penjualan setelah SEMUA kredit dialokasikan ke utang tertua lebih dulu
  (`Ledger::openItems`, dihitung bukan disimpan; utang yang di-void tidak dihitung). Persetujuan kredit: `POST /api/approvals` tujuan `credit` dengan
  pelanggan dan jumlah; token sekali pakai, terikat pelanggan, jumlah (kasbon <= jumlah), dan perangkat, berlaku 5 menit menurut waktu KEJADIAN, dan
  penyetujunya harus masih Owner/Manager; token yang dipakai tidak berlaku lagi. Void struk kasbon membalik utang (`charge_void`) sekali; retur boleh
  dikembalikan lewat `kasbon` (utang berkurang, `return_credit`) sampai sebesar yang dibayar kasbon dikurangi yang sudah dikembalikan; lookup struk
  memuat `paid.kasbon`/`refunded.kasbon`. Daftar pelanggan (`GET /api/customers`, juga `updated_since`) memuat `available`, `overdue`, `blocked`, dan
  `oldest_due`; saldo yang berubah menaikkan `updated_at` agar ikut sinkron bertahap. KASIR: Dexie v8 (`customers`), `pullCustomers`, metode `kasbon`
  di `settle`/`recordsAreConsistent` (satu kali per penjualan), `finalizeSale` menolak kasbon tanpa pelanggan; `lib/credit.ts`: saldo = saldo server +
  kasbon/void/retur lokal yang belum terkirim, `creditCheck` (persis di batas boleh, tunggakan dari jatuh tempo terdekat dan JAM PERANGKAT sehingga
  waktu berjalan terhitung walau baris pelanggan tak berubah); lembar bayar: tombol Kasbon (hanya bila ada pelanggan aktif), cari pelanggan, utang/batas/
  sisa batas, pesan masalah, "Pakai sisa batas", persetujuan PIN online (PIN dikosongkan segera; offline: tidak bisa disetujui dan perangkat menyarankan
  sisa batas); persetujuan hilang bila pelanggan/jumlah berubah; kasbon dihapus dari daftar = pelanggan dan token dilepas; struk memuat nama pelanggan dan
  baris Kasbon; retur: pembagian tunai -> QRIS -> potong utang. Kontrak bersama `docs/contract/kasbon-sync.json` diuji di sisi klien dan server.
  Uji mutasi server (19, rusak satu aturan): batas >=, batas diabaikan, menunggak diabaikan, hari jatuh tempo dianggap menunggak, kredit tak dialokasikan,
  utang batal tetap dihitung, urutan tertua dibalik, persetujuan dipakai ulang, jumlah/pelanggan/kedaluwarsa/perangkat/peran penyetuju tak dicek, void dan
  retur tak membalik utang, kasbon tanpa pelanggan, dua baris kasbon, Manager mengubah batas, jatuh tempo pelanggan diabaikan -> 19 dari 19 gagal (pengikatan
  perangkat awalnya lolos karena hanya satu perangkat diuji; ditambah tes dua perangkat). Klien (12): 11 dari 12 gagal; yang lolos (pemeriksaan
  "butuh persetujuan" di `confirmKasbon`) memang dijaga ganda oleh tombol yang dinonaktifkan (disengaja).
  BELUM ADA: pembayaran utang oleh pelanggan, alokasi tersimpan, kelebihan bayar, kredit toko (4.3); umur piutang dan pengingat (4.4); layar pelanggan
  (membuat/mengubah batas hanya lewat API); layar peninjauan penjualan bertanda; penghapusan pelanggan.
- 4.3: `cd backend && php artisan test` -> 431 lulus, 3379 asersi; `cd frontend && npm test && npm run build` -> 360 lulus (3 putaran berturut-turut tanpa gagal),
  build hijau. SERVER: `POST /api/customers/{id}/payments` (Owner/Manager/Cashier; `client_id` idempoten): pembayaran tunai atau QRIS. Tunai wajib masuk
  shift terbuka milik penerima di server (tanpa shift 422, termasuk Manager/Owner) dan menambah `Shift::expectedCash()` lewat `debtCash()` (entri akun kas
  buku besar untuk shift itu, dikurangi kredit toko yang dikembalikan tunai); sengaja BUKAN `cash_movements`, sehingga hitungan rekonsiliasi shift dari
  perangkat tidak terpengaruh; laporan shift memuat `debt_cash`. QRIS tidak menyentuh laci. Pembayaran sebagian membersihkan utang tertua lebih dulu dan
  menentukan menunggak (`Ledger::overdue`). Melebihi utang (atau tanpa utang) DITOLAK 422 dengan nilai utang pada pesan, kecuali `keep_credit` dikirim
  eksplisit: kelebihannya menjadi kredit toko (saldo negatif, `store_credit` di daftar pelanggan) yang otomatis terpakai oleh kasbon berikutnya (saldo
  tunggal, sehingga juga menambah sisa batas). `POST .../write-offs` (Owner saja; alasan wajib >= 3 huruf; paling banyak sebesar utang; tidak bisa
  menghapus kredit toko; idempoten; log audit dengan alasan). `POST .../credit-refunds` (Owner/Manager; hanya sebesar kredit toko; wajib shift terbuka;
  uang keluar dari laci; idempoten; log audit); `Ledger::refundCredit` menolak melebihi kredit. `GET .../open-items` (Owner/Manager/Cashier): utang terbuka
  tertua dulu dengan sisa dan jatuh tempo, saldo, kredit toko. Alokasi pembayaran ke utang TIDAK disimpan per pembayaran (penyimpangan dari default
  yang diumumkan): ia dihitung dari buku besar (`Ledger::openItems`) sehingga hanya ada satu sumber kebenaran; pengembalian kredit tunai mengurangi kredit
  yang tersedia, bukan menjadi utang baru. Invarian diuji dengan 400 operasi acak (void hanya atas penjualan yang ada): jumlah utang terbuka selalu sama
  dengan bagian positif saldo, buku besar seimbang, tanpa penyimpangan. KASIR: `ApiError.detail` membawa pesan server; `lib/debts.ts` (`payDebt`,
  `fetchOpenItems`; `client_id` dipakai ulang untuk percobaan ulang yang sama dan diganti bila jumlah/metode/pelanggan berubah); lembar "Bayar utang" (tombol
  hanya bila ada pelanggan): cari pelanggan, rincian utang dan jatuh tempo, jumlah bawaan = seluruh utang, tunai/QRIS, kelebihan butuh centang eksplisit
  kredit toko, antrean dikirim LEBIH DULU (shift harus dikenal server), pesan server ditampilkan apa adanya, tanpa sinyal tombol nonaktif dan alasannya
  jelas; setelah sukses saldo pelanggan disegarkan. Uji mutasi server (10): tunai tak masuk laci, QRIS masuk laci, refund kredit dianggap utang baru,
  kelebihan diterima diam-diam, tunai tanpa shift lolos, idempotensi dibuang, hapus melebihi utang, refund melebihi kredit, shift lain ikut dihitung,
  refund tak mengurangi laci -> 7 gagal; 3 awalnya lolos: QRIS (dijaga dua lapis: akun dan shift kosong), shift lain (tes ditambah: dua shift), dan "refund
  kredit sebagai utang" yang setara secara matematis (total sama) sehingga tidak bisa dibedakan. Klien (7): 6 gagal; "antrean dikirim dulu" awalnya lolos
  karena pencatat panggilan tes salah letak (diperbaiki lalu terbukti gagal); tombol nonaktif tanpa sinyal setara (juga dijaga `!open`).
  BELUM ADA: layar Owner untuk penghapusan piutang dan pengembalian kredit (hanya API), layar pelanggan, pembayaran utang offline, pemakaian kredit toko
  sebagai alat bayar penjualan non-kasbon, struk pembayaran utang.
- 4.4: `cd backend && php artisan test` -> 449 lulus, 3521 asersi; `cd frontend && npm test && npm run build` -> 378 lulus (5 putaran berturut-turut, termasuk
  tiga suite berjalan bersamaan), build hijau. SERVER: `GET /api/receivables` (Owner/Manager; `as_of` opsional, format tanggal dicek): utang terbuka tiap
  pelanggan (`Ledger::openItems`, pembayaran sudah dialokasikan ke yang tertua; utang di-void tidak ikut) dikelompokkan menurut hari keterlambatan terhadap
  JATUH TEMPO, bukan tanggal penjualan: `current` (belum jatuh tempo atau jatuh tempo hari itu), `d1_7`, `d8_30`, `d31_plus`; batas 0/1/7/8/30/31 hari diuji
  tepat. Ringkasan: bucket, total piutang, total menunggak, jumlah pelanggan, pelanggan menunggak tanpa telepon, dan kredit toko (kewajiban, dilaporkan
  terpisah, tidak mengurangi piutang). Baris per pelanggan (urut paling banyak menunggak; pelanggan nonaktif yang masih berutang tetap tampil) memuat bucket,
  hari telat terlama, `last_reminded_at`, dan untuk yang menunggak: pesan siap kirim dari templat (`reminder_template` di pengaturan, Owner; penanda {nama},
  {toko}, {jumlah}, {jatuh_tempo}; bawaan ada; maks 500 huruf) dan tautan `https://wa.me/{62...}?text=` ter-URL-encode. Tanpa telepon: `phone_missing` dan
  `whatsapp_url` null (ditandai, tidak diam-diam dilewati; pesannya tetap tersedia untuk disalin); pelanggan yang belum menunggak tidak diberi pesan.
  `POST /api/customers/{id}/reminders` (Owner/Manager) menandai pengingat terkirim (hanya bila ada utang lewat jatuh tempo; log audit); server tidak bisa
  melihat WhatsApp, jadi ini hanya penanda agar tidak menagih dua kali. Tes properti: 300 operasi acak atas 5 pelanggan: jumlah bucket = piutang = jumlah saldo
  positif, tiap baris bucket = saldonya, kredit toko = jumlah saldo negatif. KASIR (Owner/Manager saja; server juga menolak peran lain): lembar "Piutang":
  ringkasan per bucket + total + kredit toko, daftar pelanggan dengan tunggakan dan hari telat, "Ingatkan lewat WhatsApp" (tautan baru, `noopener noreferrer`),
  "Salin pesan", "Tandai terkirim", pesan jelas untuk yang tanpa telepon, tanpa sinyal tidak dimuat. Tautan dari server divalidasi (`safeWhatsappUrl`: hanya
  https + wa.me + nomor 62...), apa pun yang lain tidak pernah dijadikan link. Uji mutasi server (11): 10 digagalkan; yang lolos (telepon kosong ditandai bagi
  yang belum menunggak) karena tes memakai pelanggan bertelepon, tes ditambah lalu terbukti gagal. Klien (8): 6 digagalkan; 2 setara karena dijaga berlapis
  (`v-if` dan `href` sama-sama memakai validasi, tak ada tautan berbahaya yang bisa muncul). Juga: `settle()` tes `CashierView` kini menunggu tampilan stabil,
  bukan waktu tetap; pada beban tiga suite bersamaan 1-3 tes lama gagal sebelum perubahan ini dan 0 sesudahnya.
  BELUM ADA: ekspor laporan (CSV/PDF) dan pengingat otomatis terjadwal (6.1; sengaja manual), riwayat pengingat per pelanggan (hanya terakhir), batas pengingat
  per hari, layar pelanggan.
- 4.5: `cd backend && php artisan test` -> 486 lulus, 4243 asersi (frontend tidak berubah). Buku besar yang sama dengan piutang (4.1) dipakai untuk utang ke
  pemasok, arah terbalik: utang adalah KREDIT akun `payable` (`ledger_entries.supplier_id`), `suppliers.balance` hanya salinan cepat yang diubah `Ledger` dan
  diperiksa `Ledger::supplierDrift()` dan `php artisan tokoin:ledger-check` (kini juga pemasok; teruji mendeteksi penyimpangan). Faktur penerimaan (3.3) kini
  menimbulkan utang (`purchase_invoice`, rujukan `purchase:{id}`) dalam transaksi penerimaan yang sama: gagal/ditolak/diulang tidak membuat utang; jatuh tempo =
  tanggal faktur + `suppliers.terms_days` (PATCH oleh Owner/Manager, 0-365, boleh kosong) atau setting `supplier_default_terms_days` (bawaan 14). Pembayaran
  (`POST /api/suppliers/{id}/payments`, Owner/Manager, idempoten `client_id`): `transfer` tidak menyentuh laci; `cash` wajib shift terbuka milik pembayar dan
  mengurangi `Shift::expectedCash()` (tanpa shift 422); melebihi utang ditolak kecuali `keep_prepayment` eksplisit (kelebihan = bayar di muka, saldo negatif).
  Pembayaran dialokasikan ke faktur tertua (menurut jatuh tempo) DIHITUNG dari buku besar (`Payables::openInvoices`), tidak disimpan. Retur ke pemasok
  (`POST /api/purchases/{id}/returns`, Owner/Manager; alasan wajib; idempoten): hanya baris faktur itu, tidak melebihi yang diterima dikurangi yang sudah diretur,
  tidak melebihi stok, tidak melebihi sisa batch asal; stok dan batch berkurang, utang FAKTUR ASALNYA berkurang (bukan faktur tertua); nilai memakai
  `Refund::amount` (pembulatan kumulatif: 3 retur 1-1-1 dari 3 unit Rp 100 = 33+33+34); retur atas faktur yang sudah lunas menjadi kredit pemasok (saldo negatif).
  Retur dan barisnya tidak bisa diubah/dihapus. `GET /api/payables` (Owner/Manager/StockClerk, sesuai README: staf gudang boleh melihat utang pemasok): umur utang
  per jatuh tempo (bucket sama dengan piutang), total, menunggak, bayar di muka terpisah, per pemasok urut paling menunggak; `GET .../open-invoices` (faktur
  terbuka tertua dulu dengan nomor faktur dan jatuh tempo); `GET .../ledger` (Owner/Manager): rekening koran dengan saldo berjalan dan `explained`. Invarian: 400
  operasi acak (faktur/pembayaran/retur, termasuk retur yang melebihi sisa faktur): utang terbuka selalu = bagian positif saldo; buku besar seimbang; tanpa
  penyimpangan. Uji mutasi (15): faktur tak menimbulkan utang, tempo pemasok diabaikan, retur mengurangi faktur tertua, kelebihan retur hilang, urutan tertua
  dibalik, kelebihan bayar diterima diam-diam, tunai tanpa shift, idempotensi pembayaran, retur melebihi diterima, retur melebihi stok, batch tak dikurangi,
  pembulatan tidak kumulatif, baris faktur lain, saldo pemasok tak diperbarui, tanda saldo terbalik -> 15 dari 15 gagal ("retur melebihi diterima" awalnya lolos
  karena dijaga pemeriksaan stok; tes dengan stok berlimpah ditambah lalu terbukti gagal).
  BELUM ADA: layar utang pemasok/pembayaran/retur; faktur yang diterima SEBELUM 4.5 tidak punya utang (tidak ada data produksi; belum ada perintah pengisian ulang);
  pembatalan penerimaan; biaya rata-rata tidak dihitung ulang saat retur (U80); diskon pembayaran cepat, bunga denda, dan pembayaran yang langsung dialokasikan
  ke faktur tertentu.
- 5.1: `cd backend && php artisan test` -> 504 lulus, 4411 asersi; `cd frontend && npm test && npm run build` -> 406 lulus (3 putaran berturut-turut), build hijau.
  KEPUTUSAN RANCANGAN (default, bisa diubah pemilik): katalog publik berjalan di instalasi YANG SAMA dengan POS, lewat rute `/api/public/*` yang terpisah dari rute
  berautentikasi (`PublicCatalogueController`), tanpa login, hanya baca, MATI BAWAAN. SERVER: `GET /api/public/catalogue` (`q` maks 50 huruf, `category`, `page`,
  `per_page` 1-48, bawaan 24) hanya hidup bila Owner menyalakan `catalogue_enabled`; mati/tidak ada = 404 yang sama (tidak membuka apa pun). Barang tampil hanya
  bila Owner memilih (`is_public`, Owner saja) dan aktif; ada `description` (maks 300) dan `photo_url` (hanya https). Setiap barang mendapat `public_id` acak 12
  karakter saat pertama dipublikasikan, tetap sama saat dipublikasikan ulang, dan bukan id internal. Kolom yang keluar didaftarkan SATU PER SATU (daftar putih):
  barang = public_id, name, category, price, unit, packs [unit, factor, price (tanpa harga sendiri: faktor x harga satuan)], available, description, photo_url;
  toko = name, logo_url, primary_color, whatsapp_number. TIDAK pernah: biaya, jumlah stok (hanya ya/tidak; nol/minus = habis; barang berkedaluwarsa habis bila semua
  batch tercatat lewat, sama seperti kasir), id internal, kode barang, harga bertingkat, data pelanggan, pengaturan lain (QRIS, batas diskon, dll.). Pencarian
  huruf besar-kecil; `%` dan `_` dicari apa adanya (escape `!`, jalan di SQLite dan MySQL). Kategori hanya yang punya barang publik. Dibatasi 60 permintaan/menit per IP
  (429 + Retry-After; `CATALOGUE_RATE_PER_MINUTE`), jawaban disimpan di cache 30 detik (`CATALOGUE_CACHE_SECONDS`) dan `Cache-Control: public, max-age=30`; kueri per halaman
  dibatasi (tes N+1: <= 12). Pemilik yang masuk pun mendapat jawaban publik yang sama. KASIR/PELANGGAN: `/katalog` (tanpa login, tanpa membaca sesi kasir) menampilkan
  toko, pencarian (tunggu 300 ms), kategori, kartu dua kolom (tiga di layar lebar), harga, kemasan, chip Tersedia/Habis, "Muat lebih banyak"; permintaan tidak pernah
  membawa token/kunci perangkat (`credentials: omit`), jawaban terlambat dari permintaan lama diabaikan, foto/logo hanya https dengan `referrerpolicy=no-referrer`, warna
  aksen hanya #rrggbb, teks server dirender sebagai teks. Uji mutasi server (18): katalog tak bisa dimatikan, non-publik tampil, nonaktif tampil, biaya/stok/id/kode/
  pengaturan bocor, wildcard tak di-escape, stok minus dianggap ada, batch kedaluwarsa tak dicek, tanpa pembatasan laju, cache/header dibuang, kategori kosong tampil, foto
  http diterima, id publik dibuat ulang, harga paket hilang -> 18 dari 18 gagal. Klien (9): 8 gagal; yang lolos (halaman tak kembali ke 1 saat ganti kategori) ditambah tes
  lalu terbukti gagal.
  BELUM ADA: keranjang dan pesan WhatsApp (5.2), halaman detail produk, unggah foto (hanya URL https yang diketik Owner), layar Owner untuk memilih barang publik dan
  mengisi deskripsi/foto (hanya API), pencarian berperingkat, SEO/pratinjau tautan, penyajian `/katalog` oleh peladen produksi (docs/deploy.md).
- 5.2: `cd backend && php artisan test` -> 532 lulus, 4584 asersi; `cd frontend && npm test && npm run build` -> 465 lulus (3 putaran berturut-turut), build hijau. Alur: pelanggan
  menyusun keranjang di `/katalog`, menekan Kirim, pesanan TERCATAT di server (kotak masuk Owner), lalu halaman memberi tautan `wa.me` berisi kode pesanan; bukan sekadar membuka WhatsApp
  tanpa catatan. SERVER: `POST /api/public/orders` (tanpa login) mati bawaan (`orders_enabled`, terpisah dari `catalogue_enabled`; keduanya harus hidup; mati = 404). Klien hanya
  mengirim barang (public_id), satuan, dan jumlah; HARGA SELALU dihitung ulang server (satuan dasar atau kemasan; kemasan tanpa harga sendiri = faktor x harga satuan), disalin ke baris
  pesanan (harga berubah kemudian tidak mengubah pesanan), baris kembar digabung. Hanya barang publik, aktif, dan tersedia; satu baris buruk menolak seluruh pesanan dan menyebut barangnya.
  Jumlah 1-999 bulat, 1-30 baris, satuan harus dikenal. Kontak: nama (maks 100, karakter kontrol dibuang), nomor Indonesia dinormalkan ke 62..., catatan maks 200, persetujuan data
  pribadi WAJIB (`consented_at` tercatat). Pengamanan permukaan tulis publik: batas 5 pesanan/jam per IP (429 + Retry-After; `CATALOGUE_ORDERS_PER_HOUR`), 3 pesanan/jam per nomor telepon
  dari alamat mana pun, honeypot (`website` harus kosong), kotak masuk berhenti menerima (503) bila >= 100 pesanan `new` menunggu (`CATALOGUE_MAX_OPEN_ORDERS`), `client_id` idempoten
  (kirim ulang = pesanan sama, 200). Kode pesanan `PSN-{yymmdd}-{4 huruf/angka tanpa yang membingungkan}`. Respons ke pelanggan hanya kode, total, baris, tautan wa.me, penanda duplikat
  (tanpa biaya, stok, id internal, nama/nomor). Tautan wa.me disusun server dari nomor toko dan pesanan yang sudah tercatat (tanpa nomor toko: pesanan tetap tercatat, tanpa tautan).
  Stok TIDAK berubah (reservasi di 5.3). Log audit `order.created` tanpa data pribadi. Katalog publik kini memberi `shop.orders_open`. Kotak masuk: `GET /api/orders` (+ `status`, ringkasan
  per status) dan `GET /api/orders/{id}` (kontak, catatan, baris, tautan wa.me ke pelanggan) hanya Owner/Manager. KLIEN: keranjang di halaman katalog (hanya bila pemesanan dibuka; tombol
  Tambah tak ada untuk barang habis; pilih satuan/kemasan), disimpan di perangkat TANPA nama dan nomor dan divalidasi ketat saat dibaca (16 bentuk rusak/berbahaya diuji), formulir
  (nama, nomor, catatan, persetujuan, honeypot tersembunyi dan tak bisa difokuskan), `credentials: omit` dan tanpa harga pada kiriman, id percobaan dipakai ulang saat mengulang dan
  diganti bila isi berubah, kode pesanan dan total dari server, tautan WhatsApp hanya bila wa.me; lembar "Pesanan" untuk Owner/Manager di aplikasi kasir (daftar, rincian, catatan,
  tautan ke pelanggan tervalidasi, teks pelanggan ditampilkan sebagai teks). Uji mutasi server (19): pemesanan tak bisa dimatikan, katalog mati tetapi pesanan jalan, persetujuan tak wajib,
  honeypot dibuang, batas per nomor/kotak masuk/IP dibuang, barang non-publik/habis bisa dipesan, harga paket hilang, baris tak digabung, nomor tak dinormalkan, data pribadi di log audit
  atau respons, stok berkurang saat memesan, pesan tanpa kode, kotak masuk terbuka untuk kasir -> semua gagal kecuali dua yang setara (idempotensi ditopang indeks unik; mutasi kosong), dan
  harga kemasan tanpa harga sendiri yang awalnya lolos lalu ditambah tesnya. Klien (19): 17 gagal; 1 skrip salah pola, 1 setara (v-if dan href sama-sama divalidasi).
  BELUM ADA: status pesanan dan reservasi stok (5.3), pelanggan melihat status pesanannya, notifikasi ke Owner (hanya kotak masuk yang dibuka manual), pembatalan oleh pelanggan, pembayaran
  online, CAPTCHA (sengaja tidak dipakai), unggah foto.
- 5.3: `cd backend && php artisan test` -> 560 lulus, 4858 asersi; `cd frontend && npm test && npm run build` -> 475 lulus (3 putaran berturut-turut), build hijau. Alur status:
  `new` -> `confirmed` -> `ready`; `cancelled` dari status mana pun yang masih berjalan (new/confirmed/ready, alasan wajib); `expired` otomatis. `done` SENGAJA belum bisa dicapai: ia hanya lewat
  konversi menjadi penjualan (5.4) supaya stok tidak pernah lepas tanpa mutasi keluar. Hanya Owner/Manager (`POST /api/orders/{id}/confirm|ready|cancel`); mengulang transisi yang sama
  dijawab 200 `duplicate` tanpa audit kedua; transisi tidak sah 422; tiap perubahan masuk log audit (siapa, alasan; kedaluwarsa oleh sistem). RESERVASI: dihitung dari status, bukan tabel
  terpisah (satu sumber kebenaran): menahan stok hanya pesanan `confirmed`/`ready` yang `expires_at`-nya belum lewat (`Orders::reserved`, satu kueri, satuan DASAR sehingga kemasan benar).
  Reservasi tidak mengubah stok fisik atau buku besar stok; ia mengurangi yang bisa DIJANJIKAN: katalog publik menampilkan "Habis" bila stok - ditahan <= 0, pesanan baru ditolak untuk barang
  yang demikian, dan konfirmasi ditolak bila (stok - ditahan pesanan lain) < kebutuhan (barang dikunci saat konfirmasi; satu barang kurang membatalkan seluruh konfirmasi, pesan menyebut barang,
  kebutuhan, dan yang bisa dijanjikan). Batal dan kedaluwarsa melepas stok otomatis. Batas waktu: pesanan baru kedaluwarsa `order_new_ttl_hours` (bawaan 48) sejak dibuat; dikonfirmasi/siap
  `order_hold_hours` (bawaan 24) sejak dikonfirmasi (Owner, 1-720 jam). Reservasi yang lewat batas tidak dihitung walau perintah belum jalan; `php artisan tokoin:expire-orders` (dijadwalkan tiap
  15 menit, idempoten) menandainya `expired`, dan membuka kotak masuk/pesanan juga menyegarkan status tanpa bergantung pada penjadwal. Transisi pada pesanan yang sudah lewat batas menandainya
  `expired` lalu menolak. Rincian pesanan memuat `reserved`, `expires_at`, dan `short_by` per baris bila stok FISIK kini kurang dari yang dijanjikan (mis. terjual di kasir setelah dikonfirmasi);
  pesanan tidak dibatalkan otomatis, Owner yang memutuskan. Pesan WhatsApp ke pelanggan mengikuti status (dikonfirmasi, siap diambil, dibatalkan beserta alasan, kedaluwarsa). KASIR (Owner/Manager):
  lembar Pesanan kini punya Konfirmasi, Tandai siap, Batalkan (alasan wajib, minimal 3 huruf), chip status, info stok ditahan sampai kapan, peringatan dan tanda "kurang N" pada baris, tanpa aksi untuk
  status akhir, pesan server ditampilkan apa adanya, dan daftar ikut diperbarui. Uji mutasi server (18): konfirmasi tanpa cek stok, reservasi mengabaikan batas waktu, pesanan baru/batal ikut menahan,
  siap dari status baru, alasan batal tak wajib, pengulangan transisi ditolak, audit dibuang, pesanan dikonfirmasi tak bisa kedaluwarsa, masa tahan memakai masa tunggu, kekurangan stok tak dihitung,
  katalog tak memperhitungkan reservasi, pesanan publik tanpa batas waktu, reservasi memakai jumlah bukan satuan dasar, batal dari status selesai, kasir boleh konfirmasi, transisi tak memeriksa batas
  waktu -> semua gagal; "daftar kotak masuk tak menyegarkan status" awalnya lolos karena tes memanggil aksi lebih dulu, dipecah menjadi tes sendiri lalu terbukti gagal (untuk daftar dan untuk rincian).
  Klien (11): 11 dari 11 gagal.
  BELUM ADA: konversi pesanan menjadi penjualan dan status `done` (5.4), slot ambil dan zona antar (5.4), pelanggan melihat status pesanannya, perpanjangan masa tahan, notifikasi, penjadwal yang benar-benar
  berjalan di peladen (butuh cron; docs/deploy.md).

## Utang pengujian (BELUM TERBUKTI; harus dilunasi sebelum produksi)

Semua ini tidak bisa dibuktikan oleh tes otomatis di mesin pengembangan dan memerlukan perangkat atau lingkungan nyata.

**Perangkat Android + printer (dari 1.5 dan 2.3)**
- U1. Pemindaian kamera sungguhan, baik BarcodeDetector maupun cadangan ZXing, pada cahaya rendah (1.5).
- U2. Tampilan visual dan responsif semua layar (login, kasir, keranjang, lembar bayar, struk, riwayat) di ponsel dan tablet,
  termasuk lebar di bawah 360 px, keyboard layar yang menutup tombol, dan aksesibilitas keyboard/pembaca layar (1.5-2.3).
- U3. Cetak FISIK ke printer termal Bluetooth sungguhan 58 mm dan 80 mm. Yang terbukti hanya byte yang dihasilkan dan
  tulis bergelombang ke GATT palsu. Belum diketahui: apakah UUID layanan di `printer.ts` cocok dengan printer yang dipakai
  (daftar umum, bisa meleset), apakah `CHUNK_SIZE = 100` aman untuk printer itu (tebakan), apakah code page bawaan mencetak
  karakter selain ASCII, apakah potong kertas bekerja, dan perilaku saat printer mati/kertas habis di tengah struk.
- U4. Web Bluetooth hanya jalan di peramban tertentu (Chrome/Edge, Android dan desktop) dan butuh HTTPS; belum dicek di
  perangkat pemilik. Tanpa itu, Cetak tidak tampil; PDF dan WhatsApp tetap bisa dipakai.
- U5. PDF dibuka di pembaca PDF sungguhan (Chrome, Google Drive, aplikasi bawaan ponsel). Yang terbukti hanya struktur
  berkas dan offset xref, bukan tampilan.
- U6. Pesan WhatsApp: tautan `wa.me` benar terbuka dan teks monospace (```) terbaca rapi di WhatsApp Android dan iOS.

**Server dan basis data**
- U7. Unggahan sinkron serentak dari dua proses ke MySQL 8.4 sungguhan (yang teruji baru SQLite, jalur duplikat biasa) (2.1).
- U8. Dua tab/perangkat sungguhan menjual serentak ke basis data lokal yang sama; hanya diuji serentak dalam satu tab (1.6).
- U9. Beban dan latensi `POST /api/sync`; jam perangkat yang salah (`created_at` dipercaya apa adanya) (2.1).

**Fungsional yang sengaja belum ada (bukan sekadar belum diuji)**
- U10. Tidak ada log di server untuk cetak ulang/SALINAN: pencatatan pemberian struk hanya di perangkat (`receiptLog`), sehingga
  Owner tidak bisa melihat siapa mencetak ulang. README hanya meminta penandaan SALINAN, bukan audit; tanyakan bila perlu.
- U11. Penjualan `rejected` oleh server hanya tampil sebagai lencana merah, belum ada layar peninjauan (pertanyaan terbuka 8).
- U12. Baris `acknowledged` di antrean lokal belum dibersihkan (basis data lokal tumbuh terus).

**Dari 2.4**
- U13. Tidak ada cara menutup paksa shift yang tertinggal terbuka (kasir lupa, ponsel hilang/dicabut). Shift itu terbuka
  selamanya di server dan kasirnya tidak bisa membuka shift baru dari perangkat lain karena aturan satu shift terbuka per
  kasir. Perlu: Owner menutup paksa dengan alasan dan hitungan, tercatat di log audit.
- U14. Operasi yang terus dijawab `retry` (mis. baris buka shift hilang dari antrean lokal) tetap antre selamanya tanpa
  peringatan ke pengguna.
- U15. Jam perangkat menentukan jendela shift; jam yang salah jauh dari server tidak dideteksi (terkait U9).
- U16. Tata letak jendela shift (hitungan buta, konfirmasi tutup, daftar kas) belum dilihat di perangkat nyata (bagian U2).

**Dari 2.5**
- U17. Tidak ada struk/bukti retur untuk pelanggan; hanya pemberitahuan di layar kasir. Pengembalian uang tidak punya kertas bukti.
- U18. Dua perangkat OFFLINE bisa sama-sama meretur baris yang sama; server menolak yang kedua saat tiba, padahal uang sudah
  dikembalikan di konter. Hanya muncul sebagai penjualan/operasi `rejected` (lencana merah); belum ada layar peninjauan (U11).
  Mitigasi yang ada hanya pencarian server saat online dan pemeriksaan lokal per perangkat.
- U19. Retur di luar batas hari ditolak mutlak; tidak ada jalur persetujuan Owner/Manager (lihat pertanyaan terbuka 12).
- U20. Batas hari memakai jam perangkat untuk saat retur (terkait U9/U15); struk dari server memakai waktu penjualan tersimpan.
- U21. Tampilan lembar retur belum dilihat di perangkat nyata (bagian U2). Pengembalian QRIS dikonfirmasi manual tanpa nomor referensi.

**Dari 2.6**
- U22. Void butuh sinyal (disengaja demi keamanan PIN). Jalur ini belum dicoba di jaringan sungguhan yang putus-nyambung
  (hanya tiruan fetch), termasuk bila sinyal hilang setelah persetujuan diberikan dan sebelum void tersimpan (token hangus 5 menit).
- U23. Pengembalian uang QRIS pada void dan retur dikonfirmasi manual tanpa nomor referensi; tidak ada jejak bahwa uangnya benar-benar kembali.
- U24. Batas persetujuan memakai cache aplikasi (`RateLimiter`); di produksi harus memakai penyimpanan cache bersama (database/Redis),
  bukan `array`/`file` per proses, agar batas berlaku walau ada beberapa proses PHP-FPM. Perlu dicek di `docs/deploy.md` (6.7).
- U25. Layar void dan persetujuan belum dilihat di perangkat nyata (bagian U2); pengelola kata sandi/keyboard layar bisa
  menyimpan PIN penyetuju yang diketik di kolom (dipakai `autocomplete=off`, belum dicoba di peramban sungguhan).

**Dari 3.1**
- U26. Stok di perangkat adalah perkiraan: stok server saat sinkron terakhir + operasi lokal yang belum terkonfirmasi. Penjualan dari
  perangkat LAIN baru terlihat setelah sinkron berikutnya, sehingga dua kasir offline bisa sama-sama melihat "Stok 1" dan menjualnya.
- U27. Koreksi stok di atas nilai tertentu seharusnya butuh PIN (README, aksi sensitif); sekarang hanya dicatat di log audit.
- U28. Transaksi bersarang (savepoint) di `StockLedger::post` hanya teruji di SQLite; perilakunya pada MySQL 8.4 belum dicoba
  (terkait U7).
- U29. Setiap mutasi menaikkan `items.updated_at`, sehingga perangkat mengunduh ulang data barang itu setelah tiap penjualan;
  beban sinkron untuk toko dengan ribuan transaksi/hari belum diukur.
- U30. Tampilan kartu stok (warna, label) belum dilihat di perangkat nyata (bagian U2).

**Dari 3.3**
- U31. Biaya rata-rata bergerak dihitung dari `stock_qty` server saat faktur diterima; penjualan offline yang belum tiba membuat
  stok server lebih tinggi dari kenyataan sehingga rata-rata sedikit berbeda dari hitungan di rak. Besar selisihnya belum diukur.
- U32. Penguncian baris barang (`lockForUpdate`) dan perilaku pelanggaran unik di dalam transaksi hanya teruji di SQLite
  (terkait U7/U28); perebutan dua faktur untuk barang yang sama di MySQL 8.4 belum dicoba.
- U33. Aturan `invoice_total` harus sama persis dengan jumlah baris belum dicoba pada faktur pemasok sungguhan (diskon, PPN,
  pembulatan faktur); bisa memaksa staf memecah diskon manual.
- U34. Harga saran dan ambang peringatan 10% adalah angka awal, bukan hasil pengamatan margin toko ini.

**Dari 3.2**
- U35. Zona waktu: "hari ini" untuk kedaluwarsa di server memakai `app.timezone` (bawaan UTC). Toko di WIB melihat hari lebih awal 7 jam:
  antara 00:00 dan 07:00 WIB server masih memakai tanggal kemarin sehingga batch yang kedaluwarsa kemarin masih dianggap layak.
  `docs/deploy.md` harus menetapkan `APP_TIMEZONE=Asia/Jakarta` (belum ditulis, dan belum ada tes pada zona selain UTC).
- U36. Blokir di perangkat memakai batch dari sinkron terakhir dan jam perangkat; penjualan lokal yang belum terkirim tidak
  mengurangi sisa batch di sana, dan jam perangkat yang salah menggeser tanggal. Fisiknya kasir tetap bisa menjual barang
  kedaluwarsa di rak yang tidak tercatat: server hanya menandai, bukan mencegah.
- U37. Alokasi FEFO dilakukan menurut urutan TIBA di server, bukan urutan waktu penjualan; dua perangkat offline bisa membuat
  alokasi batch berbeda dari yang sebenarnya diambil dari rak. Total tetap benar, atribusi batch tidak.
- U38. Subkueri jumlah alokasi per batch (kueri daftar dan alokasi tiap baris penjualan) belum diukur pada ribuan batch/alokasi,
  dan tidak diuji di MySQL 8.4 (terkait U7/U28/U32).
- U39. Tampilan kartu "Kedaluwarsa" (redup, label merah) belum dilihat di perangkat nyata (bagian U2).

**Dari 3.4**
- U40. Penjualan offline yang BELUM tiba di server saat rak dihitung: barangnya sudah tidak ada di rak (hitungan benar), tetapi stok
  server belum berkurang, sehingga selisih tampak sebagai kehilangan; begitu penjualannya tiba stok berkurang lagi (terhitung dua kali).
  Belum ada pencegahan; praktik yang aman: hitung setelah semua perangkat sinkron/shift ditutup. Belum diukur seberapa sering terjadi.
- U41. "Hitung buta" hanya berlaku pada API opname: `GET /api/items` tetap mengirim `stock_qty` ke semua peran (kasir butuh stok),
  jadi penghitung yang sengaja mau melihat stok sistem bisa. Pembatasan penuh membutuhkan keputusan produk (pertanyaan 26).
- U42. Barang berkedaluwarsa: selisih opname mengubah stok barang tetapi tidak sisa batch, sehingga selisih stok-batch (stok tanpa
  batch) membesar sampai ada hitungan per batch.
- U43. Penjaga "sudah dikoreksi opname lain" membandingkan `created_at` mutasi dengan waktu hitung pada ketelitian detik; dua opname
  yang disetujui dalam detik yang sama dengan penghitungan tidak tertangkap (tes memakai selisih menit).
- U44. Perebutan dua persetujuan bersamaan hanya teruji di SQLite (kunci baris `lockForUpdate`, terkait U7/U32).

**Dari 3.5**
- U45. Belum ada pesanan pembelian: barang yang sudah dipesan tetapi belum diterima tetap muncul di saran, sehingga bisa dipesan dua kali
  sampai penerimaannya dicatat (3.3). Penanganannya menunggu keputusan pertanyaan 30.
- U46. Permintaan dibagi 28 hari tetap: barang yang baru dijual kurang dari 28 hari, barang musiman, dan lonjakan akhir pekan/hari
  raya diremehkan atau dibesar-besarkan. Rumus ini belum dibandingkan dengan kebiasaan belanja toko sungguhan.
- U47. Stok dan penjualan yang dipakai adalah milik server: penjualan offline yang belum tiba membuat stok tampak lebih tinggi dan
  permintaan lebih rendah, sehingga saran bisa kurang (terkait U26/U40).
- U48. Kemasan saran memakai konversi terbesar barang, yang belum tentu kemasan yang dijual pemasok.
- U49. Penghitungan memuat semua barang aktif ke memori tiap permintaan; belum diukur pada ribuan barang.
- U50. Label "menipis" di kasir memakai stok minimum dari sinkron terakhir; tampilannya belum dilihat di perangkat nyata (bagian U2).

**Dari 3.6**
- U51. Stok negatif tetap perkiraan server: penjualan offline yang belum tiba tidak terlihat, sehingga tanda baru muncul saat penjualannya
  tiba (bisa berhari-hari kemudian). Bagian U26/U40/U47 yang ini tidak berkurang; yang berubah hanya: begitu tiba, ia tidak lagi diam-diam.
- U52. Tidak ada layar atau pemberitahuan: Owner harus memanggil API (nanti layar laporan 6.x). Tanda yang tidak pernah dilihat sama
  dengan tidak ditandai; belum ada tes terhadap ringkasan harian karena belum ada.
- U53. Jalur lain masih bisa membuat stok negatif (opname disetujui, pemusnahan batch, penerimaan batal belum ada): hanya ditandai,
  tidak ditolak (pertanyaan 33). Dan koreksi manual ditolak berdasarkan stok SERVER yang bisa lebih rendah dari rak (penerimaan belum
  dicatat): staf gudang harus mencatat penerimaan dulu.
- U54. Satu tanda terbuka per barang dijaga indeks unik; bila dua penjualan serentak sama-sama membuka tanda, pelanggaran unik di dalam
  transaksi penjualan akan dibaca `SaleIngestor` sebagai "duplikat/nomor struk dipakai" (salah arti) dan penjualan bisa ditolak.
  Mengandalkan kunci baris barang pada MySQL; belum ada tes serentak (terkait U7/U28/U32/U44).
- U55. Tanda tidak tahu batch: barang berkedaluwarsa yang negatif tidak menunjukkan batch mana yang kurang.

**Dari 4.1**
- U56. Hanya teruji di SQLite. Kolom jumlah bertipe `unsigned bigint`; kode sengaja memakai `SUM(debit) - SUM(credit)` dan hitungan di PHP (bukan
  `debit - credit` per baris, yang akan error pada MySQL untuk unsigned). Perilaku ini dan savepoint bersarang di `Ledger::post` belum dicoba
  di MySQL 8.4 (terkait U7/U28/U32).
- U57. Pelanggan belum sampai ke perangkat kasir: kasbon offline (4.2) membutuhkan daftar pelanggan dan saldonya di Dexie, dan saldo di
  perangkat hanya perkiraan sebagaimana stok (U26).
- U58. Transaksi yang tiba terlambat disisipkan menurut waktu KEJADIAN, sehingga saldo berjalan baris-baris sesudahnya berubah (benar untuk
  rekening koran, tetapi batas kasbon 4.2 yang dinilai saat penjualan harus memilih: saldo saat kejadian atau saat tiba; belum diputuskan).
- U59. Nomor telepon hanya format Indonesia 62...; pelanggan tanpa telepon tidak bisa menerima pengingat WhatsApp (4.4).
- U60. Tidak ada cara menghapus pelanggan atau entri (sengaja: hanya ditambah). Permintaan penghapusan data pribadi belum punya jalur (pertanyaan 39).

**Dari 4.2**
- U61. Pembayaran utang belum bisa dicatat lewat aplikasi (4.3): pelanggan hanya bisa berutang dan utangnya baru berkurang lewat API/ledger. Karena itu
  fitur kasbon belum boleh dipakai toko sungguhan sebelum 4.3.
- U62. Batas dinilai di server terhadap saldo saat TIBA, di perangkat terhadap saldo sinkron terakhir + operasi lokal sendiri. Dua perangkat offline
  bisa sama-sama menghabiskan sisa batas yang sama; server menandai tetapi tidak menolak (U26-nya kasbon). Belum ada ringkasan atau layar tanda itu.
- U63. Alokasi pembayaran ke utang tertua dihitung ulang tiap kali (`openItems` membaca semua entri pelanggan) dan dipakai di setiap penjualan kasbon
  dan setiap baris daftar pelanggan; belum diukur untuk pelanggan dengan ribuan entri atau ratusan pelanggan. Retur/void sebagian dianggap kredit umum.
- U64. Persetujuan berlaku 5 menit menurut jam perangkat saat penjualan; jam perangkat yang salah bisa membuat persetujuan sah dianggap kedaluwarsa
  (penjualan tetap diterima, hanya ditandai) atau sebaliknya. Server tidak membandingkan jam perangkat dengan jam server (pertanyaan 9).
- U65. Tampilan lembar kasbon, pesan masalah, dan alur persetujuan belum dilihat di perangkat nyata (bagian U2), termasuk papan ketik layar untuk PIN.
- U66. Zona waktu: jatuh tempo dan "hari ini" di server memakai `app.timezone` (U35), di perangkat memakai jam lokal; di sekitar tengah malam keduanya bisa
  berbeda hari dan memberi jawaban menunggak yang berbeda.
- U67. Kelebihan retur lewat kasbon (pelanggan sudah melunasi sebelum retur) membuat saldo negatif (toko berutang); belum ada layar atau aturan (4.3).
- U68. Pelanggan baru hanya bisa dibuat Owner/Manager lewat API; kasir tidak bisa menambah pelanggan di kasir, dan pelanggan yang dibuat saat perangkat
  offline tidak ada sampai sinkron berikutnya.

**Dari 4.3**
- U69. Pembayaran utang hanya online dan butuh shift yang dikenal server; kasir yang offline di toko tidak bisa menerima pelunasan sampai sinyal kembali
  (uangnya harus dicatat manual). Belum ada jalur offline (butuh keputusan pertanyaan 45).
- U70. Tidak ada struk/bukti pembayaran utang untuk pelanggan, dan tidak ada layar riwayat/rekening koran di aplikasi (hanya API Owner/Manager).
- U71. Kredit toko hanya terpakai lewat kasbon berikutnya; belum bisa dipakai membayar penjualan tunai/QRIS biasa. Pelanggan dengan kredit yang
  membeli tunai tidak melihat kreditnya terpakai.
- U72. Laci shift: pembayaran utang tunai ikut `expectedCash` di server tetapi tidak ada di hitungan lokal perangkat (penutupan buta hanya mengirim
  uang yang dihitung, jadi selisih dihitung server benar); bila nanti perangkat menampilkan perkiraan kas, angka itu akan kurang dari server.
- U73. Perebutan dua pembayaran serentak untuk satu pelanggan mengandalkan kunci baris `customers` pada MySQL (teruji hanya di SQLite; terkait U7/U32).
- U74. Penghapusan piutang tidak bisa dibatalkan (hanya ditambah): salah hapus dikoreksi dengan menagih ulang lewat saldo awal atau kasbon, belum ada jalur
  resmi "batalkan penghapusan".

**Dari 4.4**
- U75. Data pribadi (nama, telepon, nominal utang) masuk ke pesan WhatsApp yang dikirim Owner/Manager dari ponselnya sendiri. Tidak ada persetujuan pelanggan
  yang tercatat dan tidak ada pembatasan frekuensi (pertanyaan 39 dan 52).
- U76. Umur piutang dihitung dengan `Ledger::openItems` untuk tiap pelanggan berutang pada setiap permintaan (terkait U63); belum diukur pada ratusan pelanggan.
- U77. Tautan wa.me dibuka di peramban ponsel; perilaku di WhatsApp Business, WhatsApp Web, atau tanpa WhatsApp terpasang belum dicoba, termasuk panjang pesan
  dan karakter khusus pada URL (bagian U2).
- U78. Pesan menyebut nominal menunggak dan jatuh tempo tertua; bila pelanggan baru membayar sebagian di perangkat lain, nominalnya bisa sudah usang saat dikirim.
- U79. Tes `CashierView` masih memakai pola menunggu-tampilan-stabil; pada mesin yang jauh lebih lambat dari 3 suite bersamaan masih mungkin goyah (batas 3 detik per
  tunggu). Pola ini belum diganti menjadi penantian kondisi pada semua tes lama.

**Dari 4.5**
- U80. Retur ke pemasok tidak menghitung ulang biaya rata-rata barang (3.3): biaya tetap sama seperti sebelum barang dikembalikan, jadi nilai persediaan dan
  margin bisa sedikit meleset bila harga retur berbeda dari rata-rata.
- U81. Pembayaran ke pemasok hanya bisa dialokasikan ke faktur tertua; membayar faktur tertentu (mis. yang sedang ditagih) belum bisa. Pemasok yang menagih
  faktur tertentu bisa membuat catatan Owner tidak cocok dengan alokasi sistem.
- U82. Tunai ke pemasok keluar dari laci shift pembayar; bila Owner membayar dari uang pribadi atau brankas lain, tidak ada jalur selain `transfer`.
- U83. Staf gudang boleh melihat total utang pemasok per faktur (sesuai README) yang berarti ikut mengetahui nilai pembelian, padahal biaya per barang
  disembunyikan darinya di 3.3 (pertanyaan 53).
- U84. Perebutan dua pembayaran serentak ke pemasok yang sama mengandalkan kunci baris `suppliers` pada MySQL; teruji hanya di SQLite (terkait U7/U32/U73).
- U85. Alokasi utang pemasok dihitung ulang tiap permintaan untuk semua pemasok berutang (terkait U63/U76); belum diukur.
- U86. Faktur yang tiba lewat penerimaan lama (sebelum 4.5) tidak otomatis punya utang; saat menyalakan fitur di toko yang sudah memakai penerimaan, butuh pengisian
  ulang manual lewat Ledger (belum ada perintah).

**Dari 5.1**
- U87. Ini permukaan PERTAMA yang terbuka ke internet. Pembatasan laju memakai IP; di belakang proxy/CDN, IP yang terbaca bisa IP proxy (semua pengunjung berbagi satu batas) atau bisa
  dipalsukan (header `X-Forwarded-For` tanpa `TrustProxies` yang benar). Belum diuji di peladen nyata; `docs/deploy.md` harus mengatur proxy tepercaya.
- U88. Pembatasan laju dan cache memakai `Cache` bawaan; bila produksi memakai penyimpanan per-proses (bukan bersama, mis. `array`/`file` di banyak pekerja) batas tidak berlaku
  utuh (terkait U24).
- U89. Ketersediaan "tersedia/habis" berasal dari stok server (perkiraan; U26/U40/U47) dan cache 30 detik, jadi pelanggan bisa melihat "Tersedia" untuk barang yang baru habis
  di toko. Pesanan (5.2/5.3) harus tetap dikonfirmasi Owner.
- U90. Foto hanya dirujuk dari URL https yang diketik Owner dan dimuat langsung oleh peramban pelanggan dari situs lain (pelacakan pihak ketiga, tautan mati, ukuran besar); belum ada
  Content-Security-Policy yang membatasi sumber gambar, dan belum ada pengecekan ukuran/jenis.
- U91. Daftar harga dan ketersediaan bisa disalin pesaing (scraping) selama di bawah batas laju; tidak ada perlindungan lain.
- U92. `/katalog` dilayani oleh aplikasi PWA yang sama: peladen produksi harus mengembalikan `index.html` untuk `/katalog` (belum ada konfigurasi/`docs/deploy.md`) dan service worker
  bisa menyajikan cangkang aplikasi lama dari cache; belum dicoba di peramban/ponsel nyata (bagian U2).
- U93. Tampilan kartu (dua kolom, chip, foto) belum dilihat di perangkat nyata dan belum diperiksa aksesibilitasnya (kontras chip Habis, pembaca layar).

**Dari 5.2**
- U94. Ini permukaan TULIS pertama yang terbuka ke internet: pesanan palsu/spam tetap bisa memenuhi kotak masuk sampai batas 100 (lalu toko berhenti menerima pesanan asli, 503). Honeypot dan
  batas laju menahan robot sederhana, bukan penyerang yang memakai banyak IP dan nomor. Tidak ada CAPTCHA; belum ada cara Owner menghapus/menandai spam selain membatalkan (5.3).
- U95. Nama dan nomor telepon pelanggan (data pribadi) disimpan di server tanpa kebijakan penyimpanan/penghapusan; tidak ada jalur menghapus pesanan lama (pertanyaan 39 dan 61).
- U96. Owner tidak diberi tahu pesanan baru (tanpa notifikasi); ia harus membuka lembar Pesanan. Pesanan bisa terlewat berjam-jam.
- U97. Tautan wa.me berisi nama pelanggan dan rincian pesanan; panjang URL dan karakter khusus pada ponsel/WhatsApp berbeda belum dicoba (bagian U2/U77).
- U98. Total yang dilihat pelanggan di keranjang adalah perkiraan dari harga saat ditambahkan; bila harga berubah, total akhir dari server bisa berbeda (ditampilkan setelah dikirim, bukan sebelum).
- U99. Batas per IP bergantung pada pembacaan IP yang benar di belakang proxy (U87) dan penyimpanan cache bersama (U88).

**Dari 5.3**
- U100. Reservasi hanya menahan stok untuk KATALOG DAN PESANAN: kasir di toko tetap bisa menjual barang yang sudah dijanjikan (stok fisik tidak dikunci). Pesanan lalu kurang stok dan hanya
  diperingatkan (`short_by`); tidak ada pencegahan di POS dan tidak ada peringatan ke kasir saat menjual barang yang ditahan.
- U101. Reservasi memakai stok SERVER (perkiraan; U26/U40/U47): dua kasir offline bisa menjual barang yang sama dengan yang baru dikonfirmasi, dan penjualan offline yang terlambat baru mengurangi stok saat tiba.
- U102. Kedaluwarsa otomatis memerlukan penjadwal (`schedule:run` lewat cron) atau Owner membuka kotak masuk; bila keduanya tidak terjadi, hanya perhitungan reservasi yang tetap benar (status
  `confirmed` yang sudah lewat batas tampak berlaku di daftar sampai disegarkan) dan stok tidak tersangkut. Belum dicoba di peladen.
- U103. Pelanggan tidak bisa melihat status pesanannya (hanya lewat pesan WhatsApp yang Owner kirim manual); pesan itu tidak otomatis. Pelanggan bisa menunggu tanpa kabar sampai pesanan kedaluwarsa.
- U104. Konfirmasi menolak seluruh pesanan bila satu barang kurang; belum ada konfirmasi sebagian (menghapus baris yang tidak tersedia) atau penggantian barang.
- U105. Masa tahan sama untuk semua pesanan (bukan per pesanan) dan tidak bisa diperpanjang; pesanan yang diambil telat harus dibuat ulang.
- U106. Tidak ada deteksi pesanan ganda dari pelanggan yang sama (nomor sama, isi sama, `client_id` berbeda) selain batas 3 per jam per nomor.

- U107. Tidak ada layar pengelolaan promo untuk Owner; promo dibuat dan dinonaktifkan lewat API saja. Tampilan promo di keranjang dan struk (teks "Promo -...") belum dilihat di perangkat sungguhan.
- U108. Jam promo memakai jam perangkat (klien) dan zona waktu `timezone` di pengaturan (server, bawaan Asia/Jakarta). Perangkat dengan jam salah bisa menerapkan promo di luar jamnya; server hanya menandai `promo_mismatch`, tidak menolak, dan belum ada layar peninjauan penjualan bertanda.
- U109. Promo hanya diuji pada SQLite; migrasi `create_promos` belum dijalankan di MySQL 8.4.
- U110. Promo tidak mengenal grup pelanggan, batas pemakaian per hari/pelanggan, atau kode kupon; hanya empat jenis yang ada.

- U111. `npm audit` (termasuk dependensi pengembangan) masih melaporkan kerentanan tingkat sedang pada `glob`/`minimatch` yang ditarik `workbox-build` (vite-plugin-pwa) dan `@vue/test-utils` (js-beautify). Hanya alat bangun dan uji, bukan kode yang berjalan di peramban (`--omit=dev` bersih); perbaikan otomatis (`npm audit fix --force`) mengubah versi besar `vite-plugin-pwa`, jadi sengaja tidak dijalankan. Perlu ditinjau ulang saat ada rilis perbaikan yang kompatibel.
- U112. Pengerasan hanya terbukti terhadap permintaan uji dalam proses; header jawaban dari Nginx sungguhan, HTTPS/HSTS di belakang proxy (perlu TrustProxies agar `isSecure()` benar), dan perilaku CORS di peramban nyata belum dicoba. Pembatasan hak DELETE/UPDATE pada tabel `audit_logs` di MySQL (U dari 0.3-0.6) belum dikerjakan.

- U113. `docs/deploy.md` belum dijalankan di server: konfigurasi Nginx (dan `nginx -t`), CSP/Permissions-Policy aplikasi di peramban, sertifikat HTTPS, PHP-FPM, cron penjadwal, dan MySQL 8.4 (yang diuji 26.10) belum dicoba. Bagian Cadangan kosong sampai 6.5.

- U114. Uji konkurensi memakai peladen bawaan PHP (8 pekerja) dan MySQL 26.10 lokal, bukan Nginx + PHP-FPM + MySQL 8.4 di VPS; angka latensi dan laju tidak mewakili VPS. Skenario lain yang berebut barang (retur, void, penerimaan barang, opname) sudah ikut terkunci lewat `StockLedger::post`, tetapi urutan kunci antar-barang pada operasi multi-barang selain penjualan belum diuji serentak. Uji ini belum masuk CI (butuh layanan MySQL).

- U115. Cadangan: (a) dienkripsi seluruhnya di memori (batas 512 MB), cukup untuk satu toko tetapi bukan basis data yang sangat besar; (b) salinan ke luar server adalah langkah manual pemilik (contoh `rsync` di `deploy.md`), belum diotomatisasi atau diuji; (c) jadwal 02:00 hanya terbukti terdaftar (`schedule:list`), bukan berjalan sendiri di server; (d) pemulihan ke basis data HIDUP adalah prosedur manual di `deploy.md` yang belum pernah dijalankan di sini (yang diuji ialah pemulihan ke basis data sementara); (e) pengguna MySQL produksi perlu hak CREATE/DROP agar `tokoin:backup-verify` bisa jalan; (f) belum ada pemberitahuan bila cadangan harian gagal (hanya kode keluar penjadwal dan log); (g) diuji dengan `mysqldump` dari MySQL 26.10, bukan 8.4.

- U116. Laporan: (a) layar dan PDF belum dilihat di peramban/ponsel/tablet nyata (hanya tes komponen jsdom dan struktur PDF); PDF hanya ASCII dengan font Courier dan memotong teks lebih dari 30 karakter per kolom; (b) margin per barang memakai omzet baris (setelah diskon baris dan promo) dan TIDAK membagi diskon keranjang manual maupun pembulatan ke barang, jadi total margin barang sedikit lebih besar dari laba kotor sebenarnya bila ada diskon keranjang; (c) agregasi harian dikerjakan di PHP dan dibatasi 366 hari, belum diuji pada puluhan ribu penjualan (laju sinkron diuji di 6.8, bukan laporan); (d) laporan butuh internet (dihitung di server), tidak tersedia offline; (e) piutang dan utang pemasok tetap di layar Piutang/endpoint `payables` masing-masing, belum digabung ke laporan; (f) tidak ada pengelompokan per jam atau per kasir pada laporan penjualan.

- U117. Dasbor dan ringkasan: (a) tidak ada pengiriman otomatis ke WhatsApp (README sengaja memilih tautan wa.me tanpa API berbayar; pengiriman otomatis butuh templat Meta yang disetujui dan kredensial, belum ada); (b) layar belum dilihat di tablet/ponsel nyata dan tidak ada sidebar bergrup seperti gambar (aplikasi ini satu layar kasir dengan lembar-lembar, bukan aplikasi web berbilah sisi); (c) kartu "stok menipis" hanya menghitung barang yang `min_stock`-nya diisi; (d) tabel pesanan memuat 200 pesanan terbaru dari API yang ada, tanpa halaman; (e) dasbor tidak menyegarkan sendiri (tombol Muat ulang), berbeda dari "auto-refreshing" pada gambar.

- U118. Enkripsi data lokal, batasan yang harus dipahami pemilik: (a) kekuatannya dibatasi PIN: PIN 4-8 digit hanya 10^4 sampai 10^8 kemungkinan, sehingga penyerang yang menyalin penyimpanan peramban dapat menebak PIN secara luring (310.000 putaran PBKDF2 hanya memperlambat, tidak mencegah); PIN pendek memberi perlindungan terhadap pencurian santai, bukan terhadap penyerang bertekad; (b) PIN salah di layar buka kunci tidak dibatasi percobaannya dan tidak menghapus data; (c) token sesi dan kunci perangkat tetap tersimpan di `localStorage` tanpa enkripsi (agar aplikasi bisa dipulihkan), jadi pemegang perangkat terbuka masih bisa memakai API sampai perangkat dicabut; (d) daftar barang (`items`), kursor sinkron, dan nomor urut struk (`meta`) tidak dienkripsi, begitu pula kolom berindeks (nomor struk, waktu, id shift, status); (e) kunci data ada di memori JavaScript selama aplikasi terbuka dan tidak dapat dilindungi dari ekstensi atau skrip yang berjalan di halaman yang sama; (f) penghapusan saat dicabut terjadi pada KONTAK BERIKUTNYA dengan server: ponsel yang tidak pernah tersambung lagi tidak terhapus sampai terkunci oleh PIN-nya, dan penjualan yang belum terkirim di perangkat yang dicabut (juga bila salah cabut) hilang; (g) PIN diganti pemilik = data lokal lama tidak bisa dibuka (pengguna ditawari menghapusnya), dan belum ada mekanisme "bawa PIN lama" atau penitipan kunci di server; (h) basis data lama tanpa enkripsi (`tokoin`) dibuang otomatis saat brankas pertama dibuat, termasuk penjualan yang belum terkirim di dalamnya; tidak ada perangkat produksi saat ini, tetapi bila ada, sinkronkan dulu; (i) belum dicoba di peramban/ponsel sungguhan (IndexedDB tiruan dan jsdom saja); lama PBKDF2 310.000 putaran di ponsel murah belum diukur (kemungkinan terasa beberapa detik saat membuka kunci).

- U119. Pesanan antar/ambil: (a) belum ada layar Owner untuk zona antar dan jam ambil (diisi lewat `POST /api/delivery-zones` dan `PUT /api/settings`); (b) status "dikemas" dan "diantar" di README belum ada, hanya konfirmasi, siap, selesai; (c) tidak ada kapasitas per jam ambil; (d) laporan penjualan menghitung ongkos antar sebagai bagian omzet; (e) tampilan belum dilihat di peramban nyata.

- U120. SELESAI (2026-12-11). Shift yang masih terbuka di server tidak diketahui pemasangan baru, sehingga shift kedua dan penjualan sesudahnya ditolak.
  Sekarang jawaban masuk memuat `open_shift` (modal awal dan jumlah kejadian yang sudah diterima, tanpa nilai penjualan agar hitungan tetap buta). Perangkat yang sama melanjutkannya; hitungan tutup shift ditambah jumlah dari server. Bila shift terbuka di perangkat lain, buka shift ditolak dengan menyebut kode perangkatnya.
  Konsekuensi: penjualan yang belum terkirim saat data peramban terhapus tetap hilang dan hanya tampak sebagai selisih kas.
  Bukti: `php artisan test` 689 lulus, 1 dilewati (SQLite; suite MySQL tidak diulang); `npx vitest run` 610 lulus; `vue-tsc` dan `npm run build` exit 0; `npm run test:e2e` 22 lulus, 2 dilewati. Tes peramban "pemasangan baru" gagal bila pemanggilan `resumeShift` dimatikan.
- U121. Perangkat yang hilang atau rusak saat shiftnya terbuka: kasir tidak bisa membuka shift di perangkat lain, karena belum ada tutup paksa oleh Owner. Perlu keputusan lingkup (siapa boleh menutup, dan berapa hitungan kas yang dicatat).

## Pertanyaan terbuka

1. Pencatatan "perangkat terdaftar": apakah kasir boleh masuk dari perangkat mana pun dengan PIN, atau hanya perangkat
   terdaftar? Default rencana ini: hanya perangkat terdaftar oleh Owner.
2. QRIS statis: pemilik menyediakan gambar/string QRIS toko. Tidak ada rekonsiliasi otomatis; kasir mengonfirmasi manual.
   Benar begitu?
3. Hosting produksi (domain, VPS, versi MySQL) belum ditentukan. Pemasangan dilakukan pemilik secara manual; repositori
   hanya menyediakan kode, CI, dan `docs/deploy.md`.
4. Pembulatan: kebijakan awal (Rp 100 atau Rp 500) dan apakah selisih dibukukan sebagai pendapatan lain.
5. Enkripsi data lokal: kunci diturunkan dari PIN pengguna. Lupa PIN berarti data lokal yang belum tersinkron hilang.
   Dapat diterima?
6. Siapa yang boleh mengubah data barang dan harga? Default: hanya Owner. Harga beli hanya terlihat oleh Owner dan Manager.
   Apakah Manager boleh mengubah harga jual?
7. Apakah ada barang yang dijual per timbangan (kg, liter) dengan jumlah desimal? Default: jumlah selalu bilangan bulat.
8. Penjualan yang ditolak server (angka tidak konsisten) tetap tersimpan di perangkat sebagai `rejected`. Siapa yang meninjaunya
   dan bagaimana mengoreksinya? Default saat ini: hanya ditampilkan sebagai lencana merah; belum ada layar peninjauan.
9. Jam perangkat dipercaya untuk `created_at`. Apakah perlu batas selisih terhadap waktu server (mis. tolak tanggal di masa depan)?
10. Satu shift terbuka per KASIR (bukan per perangkat atau per laci). Bila dua kasir bergantian memakai satu ponsel dan satu laci,
    keduanya bisa membuka shift bersamaan dan menghitung laci yang sama. Apakah aturannya harus per perangkat/laci?
11. Berapa selisih kas yang dianggap wajar sebelum Owner diberi peringatan? Saat ini selisih hanya dicatat dan dilihat di laporan.
12. Retur melewati batas hari ditolak mutlak. Apakah Owner/Manager boleh menyetujui pengecualian (dengan alasan dan log audit)?
13. Retur barang `damaged` dicatat apa adanya di sini; apakah Owner ingin retur rusak otomatis menjadi pemusnahan/klaim pemasok di Fase 3?
14. Owner/Manager yang berperan sebagai kasir boleh menyetujui void-nya sendiri (penyetuju = pemohon). Apakah perlu orang kedua?
15. Void hanya untuk shift yang masih terbuka. Bagaimana pembatalan struk dari shift yang sudah ditutup? Default: hanya lewat retur.
16. Void mengembalikan stok sebesar yang dikeluarkan penjualan (barangnya dianggap tidak jadi keluar). Benar untuk toko Anda, atau barang
    yang sudah dibuka/dikemas tidak boleh kembali ke stok?
17. Koreksi stok di atas berapa (jumlah unit atau nilai rupiah) yang harus butuh PIN Owner/Manager?
18. Faktur pemasok sungguhan memuat diskon dan PPN. Default sekarang: total faktur harus sama dengan jumlah baris, jadi diskon/pajak
    dimasukkan ke harga baris. Apakah perlu kolom diskon/pajak tingkat faktur yang dibagi rata ke baris?
19. Ambang peringatan kenaikan biaya 10% dan pembulatan harga saran Rp 100: sudah sesuai kebiasaan toko, atau pakai angka lain?
20. Penerimaan yang salah tidak bisa dihapus (hanya ditambah). Sementara dikoreksi lewat koreksi stok; apakah perlu "batalkan
    penerimaan" khusus (Owner, dengan alasan) yang juga mengembalikan biaya rata-rata?
21. Hari kedaluwarsa pada kemasan dianggap hari TERAKHIR boleh dijual (barang bertanggal 9 Des masih dijual 9 Des). Sesuai kebiasaan toko,
    atau toko memakai batas lebih ketat (mis. berhenti dijual 7 hari sebelumnya untuk makanan segar)?
22. Pemusnahan batch kedaluwarsa boleh dilakukan staf gudang tanpa persetujuan. Perlu PIN Owner/Manager untuk nilai kerugian di atas
    batas tertentu?
23. Penjualan dari stok kedaluwarsa sekarang hanya ditandai di log audit karena barangnya sudah keluar. Apakah Owner ingin
    peringatan langsung (mis. notifikasi/ringkasan harian) untuk tanda itu?
24. Zona waktu toko: apakah semua toko memakai WIB (Asia/Jakarta)? Nilai ini perlu diset di instalasi, bukan di kode.
25. Owner yang menghitung sendiri boleh menyetujui hitungannya sendiri (penghitung = penyetuju). Perlu orang kedua, atau cukup tercatat?
26. Apakah stok sistem boleh disembunyikan dari staf gudang di API barang (bukan hanya di layar opname) selama ada opname terbuka?
    Konsekuensinya mereka tidak bisa melihat stok untuk keperluan lain selama opname.
27. Selisih opname di atas nilai tertentu (rupiah) sebaiknya butuh PIN Owner saat disetujui, atau persetujuan Owner sudah cukup?
28. Apakah satu opname harus mencakup SEMUA barang di rak (barang rak yang tidak dihitung dianggap nol), atau hanya barang yang dihitung?
    Sekarang hanya yang dihitung; barang yang terlewat tidak diubah.
29. Hari cadangan di atas lead time dibuat 7 hari (`purchase_cover_days`). Sesuai kebiasaan belanja toko (mingguan?), atau berbeda per pemasok?
30. Apakah perlu pesanan pembelian (daftar yang sudah dipesan, belum datang) agar saran tidak mengulang barang yang sedang dalam perjalanan?
31. Stok minimum dan pemasok utama sekarang diisi per barang lewat API. Apakah perlu isian massal (CSV/impor) atau nilai awal otomatis
    (mis. minimum = permintaan selama lead time)?
32. Saran dalam kemasan dibulatkan ke atas ke karton penuh hanya sebagai informasi. Apakah pemesanan toko selalu dalam kemasan penuh?
33. Selain koreksi manual, apakah opname yang disetujui dan pemusnahan batch juga harus ditolak bila membuat stok negatif (bukan hanya ditandai)?
    Konsekuensi: Owner harus memperbaiki penyebabnya dulu (mis. mencatat penerimaan) sebelum menyetujui.
34. Bagaimana Owner ingin diberi tahu soal stok negatif: ringkasan harian lewat WhatsApp, lencana di dashboard, atau cukup daftar di laporan?
35. Berapa batas wajar stok negatif sebelum dianggap masalah (mis. > 10 unit atau > 3 hari tidak ditutup)? Sekarang semua negatif diperlakukan sama.
36. Pelanggan dikenali dengan nama dan telepon (nama boleh kembar, telepon unik bila diisi). Cukup untuk toko Anda, atau perlu kode/alamat?
37. Saldo awal hanya Owner dan hanya sekali per pelanggan. Bila ternyata salah, koreksinya lewat penghapusan piutang atau pembayaran (belum ada
    sampai 4.3). Apakah perlu jalur "koreksi saldo awal" dengan alasan?
38. Saldo negatif (toko berutang ke pelanggan, mis. kelebihan bayar) diizinkan di buku besar. Apakah toko mau menyimpannya sebagai kredit toko,
    atau menolak kelebihan bayar dan mengembalikan uangnya? (Diputuskan di 4.3.)
39. Nama, telepon, dan utang pelanggan adalah data pribadi. Berapa lama disimpan, dan bagaimana bila pelanggan minta datanya dihapus? Buku besar
    hanya-tambah, jadi pilihan realistisnya menganonimkan nama/telepon dan menyisakan angka. Setuju?
40. Batas kasbon bawaan pelanggan baru 0 (semua kasbon butuh persetujuan sampai Owner memberi batas). Benar, atau ada batas awal untuk pelanggan baru?
41. Jatuh tempo bawaan 7 hari (`credit_default_due_days`). Sesuai kebiasaan toko, atau berbeda per pelanggan (bisa lewat `due_days`)?
42. Pelanggan menunggak tetap boleh berutang lagi dengan persetujuan Manager/Owner. Atau pelanggan menunggak diblokir mutlak sampai membayar?
43. Server tidak menolak kasbon di atas batas dari perangkat offline (hanya menandai). Apakah toko mau penolakan keras (penjualan ditolak dan barang
    dianggap harus dikembalikan), atau tanda saja cukup?
44. Retur kasbon mengurangi utang tanpa uang keluar. Bila pelanggan sudah melunasi, selisihnya jadi saldo negatif; mau disimpan sebagai kredit toko
    atau dikembalikan tunai? (Diputuskan di 4.3 bersama pertanyaan 38.)
45. Pembayaran utang saat toko offline: boleh dicatat di perangkat dan dikirim belakangan (mirip penjualan, tunai tetap masuk laci), atau tetap online-only?
46. Kelebihan bayar sekarang ditolak kecuali dicentang "simpan sebagai kredit toko". Apakah itu cukup aman, atau kelebihan sebaiknya otomatis dikembalikan?
47. Siapa yang boleh menerima pelunasan utang: semua kasir seperti sekarang, atau hanya Owner/Manager?
48. Penghapusan piutang hanya Owner dengan alasan. Perlu batas nilai (mis. di atas Rp X butuh dua persetujuan), atau cukup tercatat?
49. Isi pesan pengingat bawaan: "Halo {nama}, ini pengingat dari {toko}. Utang Anda sebesar {jumlah} sudah lewat jatuh tempo sejak {jatuh_tempo}. Mohon segera dibayar ya."
    Nada dan isinya sudah sesuai toko Anda? (Owner bisa mengganti lewat pengaturan `reminder_template`.)
50. Pengingat dikirim manual oleh Owner/Manager dari ponselnya sendiri. Apakah perlu batas (mis. tidak lebih dari satu kali per 3 hari per pelanggan) atau cukup penanda "terakhir diingatkan"?
51. Pelanggan menunggak tetapi tanpa telepon hanya ditandai. Apakah nomor telepon sebaiknya diwajibkan saat memberi batas kasbon?
52. Apakah pelanggan perlu memberi persetujuan menerima pesan penagihan (dan di mana dicatat)?
53. README mengizinkan staf gudang melihat utang pemasok, tetapi itu membuka nilai pembelian yang di 3.3 disembunyikan dari mereka. Tetap diizinkan, atau utang pemasok
    hanya untuk Owner/Manager?
54. Tempo pembayaran bawaan 14 hari bila pemasok tidak punya tempo sendiri (`supplier_default_terms_days`). Sesuai kebiasaan toko, atau banyak pemasok yang tunai
    (0 hari)?
55. Pembayaran ke pemasok otomatis ke faktur tertua. Perlu memilih faktur tertentu saat membayar?
56. Retur ke pemasok mengurangi utang sebesar nilai faktur asal. Bila pemasok memberi nilai berbeda (potongan, biaya retur), bagaimana mencatat selisihnya?
57. Katalog publik berjalan di instalasi yang sama dengan POS (default saat ini). Bila Anda ingin pemisahan lebih kuat, alternatifnya situs/peladen terpisah yang hanya membaca
    salinan katalog. Tetap yang sekarang?
58. Barang tampil di katalog hanya bila Owner memilihnya satu per satu. Perlu pilihan massal (mis. semua barang aktif per kategori)?
59. Foto sekarang hanya URL https yang diketik Owner. Perlu unggah foto ke server (butuh batas ukuran/jenis dan tempat penyimpanan)?
60. Pelanggan melihat harga eceran dan harga kemasan saja. Apakah harga bertingkat (grosir) sebaiknya tetap disembunyikan dari publik?
61. Pesanan lama menyimpan nama dan nomor pelanggan. Berapa lama disimpan, dan apakah Owner perlu tombol hapus/anonimkan setelah pesanan selesai?
62. Batas 5 pesanan per jam per IP dan 3 per jam per nomor, serta kotak masuk berhenti di 100 pesanan baru. Angka ini cukup untuk toko Anda, atau terlalu ketat/longgar?
63. Pesanan hanya diterima untuk barang yang tampil "Tersedia". Apakah toko mau menerima pesanan untuk barang habis (pra-pesan)?
64. Owner perlu notifikasi pesanan baru (mis. pesan WhatsApp ke nomor Owner, atau lencana di aplikasi)? Sekarang harus membuka lembar Pesanan.
65. Pesanan baru kedaluwarsa dalam 48 jam bila tidak dijawab, dan pesanan dikonfirmasi menahan stok 24 jam. Cocok untuk toko Anda, atau lebih singkat/panjang? Perlu perpanjangan per pesanan?
66. Konfirmasi ditolak bila stok yang bisa dijanjikan kurang. Apakah Owner perlu bisa memaksa (mis. barang akan datang hari ini), atau konfirmasi sebagian?
67. Kasir tetap bisa menjual barang yang sedang ditahan pesanan. Apakah kasir perlu diperingatkan atau dicegah menjual barang yang ditahan?
68. Pelanggan sebaiknya bisa melihat status pesanannya sendiri (kode + nomor telepon), atau cukup lewat pesan WhatsApp dari Owner?
69. Aturan menumpuk promo (keputusan sementara, lihat 2.7): sesuai kebiasaan toko? Misalnya, apakah promo tidak menumpuk memang tidak boleh
    berlaku pada baris yang sudah diberi diskon manual oleh kasir?
70. Jendela jam promo memakai zona waktu toko (`timezone`, bawaan Asia/Jakarta). Benar untuk lokasi toko ini?
