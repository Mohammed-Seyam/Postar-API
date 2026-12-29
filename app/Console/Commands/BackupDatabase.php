<?php

namespace App\Console\Commands;

use App\Services\DatabaseDumper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database {--compress}';

    protected $description = 'Backup the application database';

    public function handle()
    {
        $this->info('Starting database backup...');

        try {
            // Create backups directory
            $backupDir = storage_path('backups');
            if (! is_dir($backupDir)) {
                mkdir($backupDir, 0700, true);
            }

            $compress = (bool) $this->option('compress');
            $filename = 'backup-'.date('Y-m-d-H-i-s').'.sql'.($compress ? '.gz' : '');
            $filepath = $backupDir.DIRECTORY_SEPARATOR.$filename;

            (new DatabaseDumper(DB::connection()))->dump($filepath, $compress);
        } catch (\Throwable $e) {
            Log::error('Database backup error: '.$e->getMessage());
            $this->error('❌ Backup error: '.$e->getMessage());

            return self::FAILURE;
        }

        clearstatcache(true, $filepath);
        $this->info('✅ Database backed up successfully');
        $this->info("File: $filename");
        $this->info('Size: '.$this->formatBytes(filesize($filepath)));

        return self::SUCCESS;
    }

    protected function formatBytes($bytes)
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));

        return round($bytes, 2).' '.$units[$pow];
    }
}
