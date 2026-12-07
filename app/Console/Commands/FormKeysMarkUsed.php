<?php

namespace App\Console\Commands;

use App\Support\FormKeys;
use Illuminate\Console\Command;

class FormKeysMarkUsed extends Command
{
    protected $signature = 'form-keys:mark-used
        {file : Text file with one password per line}
        {--dry-run : Only report what would change}';

    protected $description = 'Mark access codes in storage/app/key.json as used (e.g. codes spent before single use was enforced).';

    public function handle(FormKeys $keys): int
    {
        $file = $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}.");

            return self::FAILURE;
        }

        $passwords = preg_split('/\R/', file_get_contents($file));
        $dryRun = (bool) $this->option('dry-run');

        $result = $keys->markPasswordsUsed($passwords, $dryRun);
        if ($result === null) {
            $this->error('Cannot open or lock storage/app/key.json.');

            return self::FAILURE;
        }

        $this->info(($dryRun ? 'Would mark' : 'Marked').' as used: '.count($result['marked']));
        $this->line('Already used: '.count($result['already']));

        if ($result['unknown']) {
            $this->warn('Not in key.json ('.count($result['unknown']).'):');
            foreach ($result['unknown'] as $password) {
                $this->line('  '.$password);
            }
        }

        if (isset($result['backup'])) {
            $this->line('Backup: storage/app/'.$result['backup']);
        }

        if ($dryRun) {
            $this->comment('Dry run, nothing written.');
        }

        return self::SUCCESS;
    }
}
