<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DatabaseDumper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'dump');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);

        parent::tearDown();
    }

    public function test_a_compressed_dump_restores_into_an_empty_database(): void
    {
        $name = "O'Brien \\ \"quoted\";\nsecond line — عربي";
        $user = User::factory()->create(['name' => $name]);
        DB::table('password_reset_tokens')->insert(['user_id' => $user->id, 'token' => "a\0b\xff", 'created_at' => null]);

        (new DatabaseDumper(DB::connection()))->dump($this->path, true);

        $sql = gzdecode(file_get_contents($this->path));
        $this->assertStringEndsWith("-- Dump completed\n", $sql);

        $restored = new PDO('sqlite::memory:');
        $restored->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $restored->exec($sql);

        $this->assertSame($name, $restored->query('SELECT name FROM users')->fetchColumn());

        $token = $restored->query('SELECT token, created_at FROM password_reset_tokens')->fetch(PDO::FETCH_NUM);
        $this->assertSame(["a\0b\xff", null], $token);
    }

    public function test_a_view_over_a_dropped_table_is_left_out(): void
    {
        DB::statement('CREATE TABLE gone (id INTEGER)');
        DB::statement('CREATE VIEW broken_view AS SELECT id FROM gone');
        DB::statement('CREATE VIEW working_view AS SELECT id FROM users');
        DB::statement('DROP TABLE gone');

        (new DatabaseDumper(DB::connection()))->dump($this->path);

        $sql = file_get_contents($this->path);
        $this->assertStringContainsString('CREATE VIEW working_view', $sql);
        $this->assertStringNotContainsString('CREATE VIEW broken_view', $sql);
    }

    public function test_the_command_writes_one_finished_file(): void
    {
        $this->app->useStoragePath($storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'backup-test-'.uniqid());
        mkdir($storage);

        try {
            $this->artisan('backup:database', ['--compress' => true])->assertSuccessful();

            $files = glob($storage.'/backups/*');
            $this->assertCount(1, $files);
            $this->assertStringEndsWith('.sql.gz', $files[0]);
        } finally {
            array_map('unlink', glob($storage.'/backups/*') ?: []);
            @rmdir($storage.'/backups');
            @rmdir($storage);
        }
    }
}
