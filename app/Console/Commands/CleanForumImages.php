<?php

namespace App\Console\Commands;

use App\Services\ForumImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanForumImages extends Command
{
    protected $signature = 'forum:clean-images {--dry-run : Only count them}';
    protected $description = 'Delete forum pictures that no question or answer has used for two days';

    public function handle(ForumImageService $images): int
    {
        $files = $images->unused();
        if (! $this->option('dry-run')) {
            Storage::disk('public')->delete($files);
        }
        $this->info(count($files).' picture(s) '.($this->option('dry-run') ? 'would be deleted.' : 'deleted.'));

        return Command::SUCCESS;
    }
}
