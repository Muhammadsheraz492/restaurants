<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Nightly MySQL backup (req Phase 11 hardening).
 *
 * Uses mysqldump rather than an in-PHP dump so a multi-GB database never has to
 * fit in memory, and keeps a rolling window so the disk cannot fill silently.
 */
class BackupDatabase extends Command
{
    protected $signature = 'backup:run {--keep=14 : How many daily backups to retain}';

    protected $description = 'Dump the MySQL database and prune old backups';

    public function handle(): int
    {
        $path = storage_path('app/backups');
        File::ensureDirectoryExists($path);

        $file = $path.DIRECTORY_SEPARATOR.'backup_'.now()->format('Y-m-d_His').'.sql';

        $command = [
            'mysqldump',
            '--host='.config('database.connections.mysql.host'),
            '--port='.config('database.connections.mysql.port'),
            '--user='.config('database.connections.mysql.username'),
        ];

        $password = (string) config('database.connections.mysql.password');
        if ($password !== '') {
            $command[] = '--password='.$password;
        }

        // Single transaction keeps the dump consistent without locking the
        // tables — the restaurant may still be trading at backup time.
        $command[] = '--single-transaction';
        $command[] = '--routines';
        $command[] = config('database.connections.mysql.database');

        $process = new Process($command, timeout: 1800);
        $process->run();

        if (! $process->isSuccessful()) {
            $this->error('Backup failed: '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }

        File::put($file, $process->getOutput());
        $this->info('Wrote '.$file.' ('.number_format(File::size($file) / 1048576, 2).' MB)');

        $this->prune($path, (int) $this->option('keep'));

        return self::SUCCESS;
    }

    /** Keep the newest N dumps; delete the rest. */
    protected function prune(string $path, int $keep): void
    {
        $files = collect(File::files($path))
            ->filter(fn ($f) => str_ends_with($f->getFilename(), '.sql'))
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->values();

        $files->slice($keep)->each(function ($f) {
            File::delete($f->getPathname());
            $this->line('Pruned '.$f->getFilename());
        });
    }
}
