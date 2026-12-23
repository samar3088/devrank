<?php

namespace App\Console\Commands;

use App\Services\JobService;
use Illuminate\Console\Command;

class CloseSilentJobs extends Command
{
    protected $signature = 'jobs:close-silent';
    protected $description = 'Remind companies of waiting applicants and close jobs that left them waiting too long';

    public function handle(JobService $jobs): int
    {
        ['reminded' => $reminded, 'closed' => $closed] = $jobs->closeSilentJobs();

        $this->info("Reminded about {$reminded} job(s), closed {$closed} job(s).");
        return Command::SUCCESS;
    }
}
