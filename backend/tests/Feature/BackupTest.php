<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Unit;
use App\Support\BackupCrypt;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * Tanpa RefreshDatabase: perintah cadangan membaca basis data dari berkas, jadi tes memakai berkas SQLite sementara yang sungguhan
 * (basis data :memory: bawaan tes tidak bisa dicadangkan).
 */
class BackupTest extends TestCase
{
    private string $dir;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tkn-backup-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->key = base64_encode(random_bytes(32));
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->dir.'/live.sqlite', 'backup.dir' => $this->dir.'/out', 'backup.key' => $this->key, 'backup.keep' => 14]);
        touch($this->dir.'/live.sqlite');
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);

        $pcs = Unit::create(['name' => 'pcs']);
        Item::create(['code' => 'M', 'name' => 'Mie Goreng Rahasia', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function backups(): array
    {
        if (! is_dir($this->dir.'/out')) {
            return [];
        }

        return array_values(array_filter(scandir($this->dir.'/out') ?: [], fn ($f) => preg_match('/^tokoin-.*\.enc$/', $f)));
    }

    public function test_encryption_round_trips_and_is_different_every_time(): void
    {
        $key = BackupCrypt::key($this->key);
        file_put_contents($this->dir.'/a', 'isi rahasia');
        BackupCrypt::encryptFile($this->dir.'/a', $this->dir.'/a.enc1', $key);
        BackupCrypt::encryptFile($this->dir.'/a', $this->dir.'/a.enc2', $key);

        $this->assertStringNotContainsString('rahasia', (string) file_get_contents($this->dir.'/a.enc1'));
        $this->assertNotSame(file_get_contents($this->dir.'/a.enc1'), file_get_contents($this->dir.'/a.enc2'), 'IV acak: dua enkripsi tidak sama');
        BackupCrypt::decryptFile($this->dir.'/a.enc1', $this->dir.'/a.out', $key);
        $this->assertSame('isi rahasia', file_get_contents($this->dir.'/a.out'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/a.enc1')), -4));
    }

    public function test_wrong_key_tampering_and_foreign_files_are_rejected(): void
    {
        $key = BackupCrypt::key($this->key);
        file_put_contents($this->dir.'/a', 'isi');
        BackupCrypt::encryptFile($this->dir.'/a', $this->dir.'/a.enc', $key);

        $this->expectRejected(fn () => BackupCrypt::decryptFile($this->dir.'/a.enc', $this->dir.'/x', BackupCrypt::key(base64_encode(random_bytes(32)))), 'kunci salah');

        $raw = file_get_contents($this->dir.'/a.enc');
        $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\x01"; // satu bit berubah di isi
        file_put_contents($this->dir.'/b.enc', $raw);
        $this->expectRejected(fn () => BackupCrypt::decryptFile($this->dir.'/b.enc', $this->dir.'/x', $key), 'isi diubah');

        file_put_contents($this->dir.'/c.enc', 'bukan cadangan');
        $this->expectRejected(fn () => BackupCrypt::decryptFile($this->dir.'/c.enc', $this->dir.'/x', $key), 'berkas asing');
        $this->assertFileDoesNotExist($this->dir.'/x');

        foreach ([null, '', 'bukan-base64!!', base64_encode('pendek')] as $bad) {
            $this->expectRejected(fn () => BackupCrypt::key($bad), 'kunci tidak sah');
        }
    }

    private function expectRejected(callable $f, string $why): void
    {
        try {
            $f();
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail("Harus ditolak: {$why}");
    }

    public function test_backup_is_encrypted_leaves_no_plain_dump_and_is_audited(): void
    {
        $this->artisan('tokoin:backup')->assertExitCode(0);

        $files = $this->backups();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^tokoin-\d{8}-\d{6}\.sqlite\.enc$/', $files[0]);
        $this->assertSame($files, array_values(array_diff(scandir($this->dir.'/out'), ['.', '..'])), 'tidak ada dump mentah yang tertinggal');
        $this->assertStringNotContainsString('Mie Goreng Rahasia', (string) file_get_contents($this->dir.'/out/'.$files[0]));
        $this->assertSame(1, AuditLog::where('action', 'backup.created')->count());
    }

    public function test_backup_refuses_without_a_valid_key_and_writes_nothing(): void
    {
        config(['backup.key' => null]);
        $this->artisan('tokoin:backup')->expectsOutputToContain('BACKUP_KEY')->assertExitCode(1);
        $this->assertSame([], $this->backups());
    }

    public function test_retention_keeps_the_newest_and_never_touches_other_files(): void
    {
        mkdir($this->dir.'/out');
        foreach (['20260101-010101', '20260102-010101', '20260103-010101'] as $t) {
            touch($this->dir."/out/tokoin-{$t}.sqlite.enc");
        }
        touch($this->dir.'/out/catatan-pemilik.txt');

        $this->artisan('tokoin:backup', ['--keep' => 2])->assertExitCode(0);

        $files = $this->backups();
        $this->assertCount(2, $files);
        $this->assertNotContains('tokoin-20260101-010101.sqlite.enc', $files);
        $this->assertNotContains('tokoin-20260102-010101.sqlite.enc', $files);
        $this->assertFileExists($this->dir.'/out/catatan-pemilik.txt');
    }

    public function test_a_good_backup_restores_and_passes_the_consistency_checks(): void
    {
        $this->artisan('tokoin:backup')->assertExitCode(0);

        $this->artisan('tokoin:backup-verify')
            ->expectsOutputToContain('items=1')
            ->expectsOutputToContain('Cadangan terbukti bisa dipulihkan dan konsisten.')
            ->assertExitCode(0);

        $this->assertSame('sqlite', config('database.default'), 'koneksi bawaan dikembalikan');
        $this->assertSame(1, Item::count(), 'basis data hidup tidak tersentuh');
    }

    public function test_verify_fails_on_a_tampered_backup_and_on_the_wrong_key(): void
    {
        $this->artisan('tokoin:backup')->assertExitCode(0);
        $file = $this->dir.'/out/'.$this->backups()[0];

        config(['backup.key' => base64_encode(random_bytes(32))]);
        $this->artisan('tokoin:backup-verify', ['file' => $file])->expectsOutputToContain('Dekripsi gagal')->assertExitCode(1);

        config(['backup.key' => $this->key]);
        $raw = file_get_contents($file);
        $raw[100] = $raw[100] ^ "\x01";
        file_put_contents($file, $raw);
        $this->artisan('tokoin:backup-verify', ['file' => $file])->expectsOutputToContain('Dekripsi gagal')->assertExitCode(1);
    }

    public function test_verify_catches_a_backup_of_inconsistent_data(): void
    {
        $c = Customer::create(['name' => 'Bu Sari']);
        DB::table('customers')->where('id', $c->id)->update(['balance' => 999999]); // saldo tersimpan tidak sama dengan jumlah entri buku besar
        $this->artisan('tokoin:backup')->assertExitCode(0);

        $this->artisan('tokoin:backup-verify')->expectsOutputToContain('GAGAL tokoin:ledger-check')->assertExitCode(1);
        $this->assertSame('sqlite', config('database.default'));
    }

    public function test_verify_with_no_backups_says_so(): void
    {
        mkdir($this->dir.'/out');
        $this->artisan('tokoin:backup-verify')->expectsOutputToContain('Tidak ada cadangan')->assertExitCode(1);
    }

    public function test_decrypt_command_restores_the_plain_dump_and_never_overwrites(): void
    {
        $this->artisan('tokoin:backup')->assertExitCode(0);
        $file = $this->dir.'/out/'.$this->backups()[0];
        $out = $this->dir.'/pulih.sqlite';

        $this->artisan('tokoin:backup-decrypt', ['file' => $file, 'out' => $out])->assertExitCode(0);
        $this->assertStringStartsWith('SQLite format 3', (string) file_get_contents($out));
        $this->artisan('tokoin:backup-decrypt', ['file' => $file, 'out' => $out])->expectsOutputToContain('tidak ditimpa')->assertExitCode(1);

        config(['backup.key' => base64_encode(random_bytes(32))]);
        $this->artisan('tokoin:backup-decrypt', ['file' => $file, 'out' => $this->dir.'/lain'])->expectsOutputToContain('Dekripsi gagal')->assertExitCode(1);
        $this->assertFileDoesNotExist($this->dir.'/lain');
    }
}
