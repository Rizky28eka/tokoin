<?php

namespace App\Support;

use RuntimeException;

/**
 * Enkripsi berkas cadangan: AES-256-GCM (terautentikasi, jadi berkas yang diubah atau kunci yang salah ditolak, bukan menghasilkan sampah).
 * Format: "TKNBK1\n" (7 byte, juga menjadi data terautentikasi) + IV 12 byte + tag 16 byte + isi terenkripsi.
 * Seluruh berkas dibaca ke memori: cukup untuk satu toko; basis data berukuran ratusan MB perlu pendekatan alur (belum ada).
 */
class BackupCrypt
{
    private const MAGIC = "TKNBK1\n";

    private const MAX_BYTES = 512 * 1024 * 1024;

    public static function key(?string $configured): string
    {
        $key = $configured ? base64_decode($configured, true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('BACKUP_KEY harus 32 byte dalam base64 (buat dengan: openssl rand -base64 32).');
        }

        return $key;
    }

    public static function encryptFile(string $plainPath, string $encPath, string $key): void
    {
        if (filesize($plainPath) > self::MAX_BYTES) {
            throw new RuntimeException('Berkas terlalu besar untuk enkripsi dalam memori ('.self::MAX_BYTES.' byte).');
        }
        $iv = random_bytes(12);
        $cipher = openssl_encrypt((string) file_get_contents($plainPath), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::MAGIC, 16);
        if ($cipher === false) {
            throw new RuntimeException('Enkripsi gagal.');
        }
        file_put_contents($encPath, self::MAGIC.$iv.$tag.$cipher, LOCK_EX);
        chmod($encPath, 0600);
    }

    public static function decryptFile(string $encPath, string $plainPath, string $key): void
    {
        $raw = (string) file_get_contents($encPath);
        if (strlen($raw) < strlen(self::MAGIC) + 28 || ! str_starts_with($raw, self::MAGIC)) {
            throw new RuntimeException('Bukan berkas cadangan Tokoin yang dikenal.');
        }
        $o = strlen(self::MAGIC);
        $plain = openssl_decrypt(substr($raw, $o + 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, $o, 12), substr($raw, $o + 12, 16), self::MAGIC);
        if ($plain === false) {
            throw new RuntimeException('Dekripsi gagal: kunci salah atau berkas rusak/diubah.');
        }
        file_put_contents($plainPath, $plain, LOCK_EX);
        chmod($plainPath, 0600);
    }
}
