<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Hanya jalan bila tes dijalankan terhadap MySQL (DB_CONNECTION=mysql); selain itu dilewati. Tanpa RefreshDatabase/DatabaseMigrations: mysqldump hanya melihat data yang sudah di-commit, jadi tes menyiapkan basis data sendiri (migrate:fresh) dan HANYA bila DB_DATABASE berakhiran _test. */
class BackupMysqlTest extends TestCase
{
    public function test_mysql_backup_restores_into_a_scratch_database_and_drops_it(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Butuh MySQL.');
        }
        if (! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
            $this->markTestSkipped('Menolak migrate:fresh pada basis data yang namanya tidak berakhiran _test.');
        }
        $this->artisan('migrate:fresh', ['--force' => true]);
        $dir = sys_get_temp_dir().'/tkn-backup-mysql-'.bin2hex(random_bytes(4));
        config(['backup.dir' => $dir, 'backup.key' => base64_encode(random_bytes(32))]);
        $pcs = Unit::create(['name' => 'pcs']);
        Item::create(['code' => 'M', 'name' => 'Mie Goreng Rahasia', 'base_unit_id' => $pcs->id, 'price' => 3500, 'cost' => 2800]);

        try {
            $this->artisan('tokoin:backup')->assertExitCode(0);
            $file = $dir.'/'.collect(scandir($dir))->first(fn ($f) => str_ends_with($f, '.sql.enc'));
            $this->assertStringNotContainsString('Mie Goreng Rahasia', (string) file_get_contents($file));

            $this->artisan('tokoin:backup-verify', ['file' => $file])
                ->expectsOutputToContain('items=1')
                ->expectsOutputToContain('Cadangan terbukti bisa dipulihkan dan konsisten.')
                ->assertExitCode(0);

            $this->assertSame([], DB::select("SHOW DATABASES LIKE '%\\_verify\\_%'"), 'basis data sementara sudah dihapus');
            $this->assertSame(1, Item::count());
        } finally {
            File::deleteDirectory($dir);
            // data tes ini di-commit (mysqldump tidak melihat transaksi terbuka), jadi bersihkan agar tes lain tidak terkontaminasi
            $this->artisan('migrate:fresh', ['--force' => true]);
        }
    }
}
