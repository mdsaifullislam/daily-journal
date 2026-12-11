<?php

namespace App\Console\Commands;

use App\Models\JournalImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off deploy step for issue #4: move journal photos uploaded before
 * the private-disk change off the web-accessible public disk.
 *
 *   php artisan journal-images:move-to-private --dry-run
 *   php artisan journal-images:move-to-private
 *
 * Until this has run, legacy photos are still reachable at their old
 * direct /storage/journal_images/... URLs.
 */
class MoveJournalImagesToPrivate extends Command
{
    protected $signature = 'journal-images:move-to-private {--dry-run : Report what would move without moving it}';

    protected $description = 'Move legacy journal photos from the public disk to the private disk';

    public function handle(): int
    {
        $moved = 0;
        $skipped = 0;

        JournalImage::query()->chunkById(200, function ($images) use (&$moved, &$skipped) {
            foreach ($images as $image) {
                $path = $image->image_path;

                if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
                    || Storage::disk('private')->exists($path)
                    || ! Storage::disk('public')->exists($path)) {
                    $skipped++;
                    continue;
                }

                if ($this->option('dry-run')) {
                    $this->line("would move: {$path}");
                } else {
                    Storage::disk('private')->writeStream($path, Storage::disk('public')->readStream($path));
                    Storage::disk('public')->delete($path);
                }
                $moved++;
            }
        });

        $this->info(($this->option('dry-run') ? 'Would move' : 'Moved') . " {$moved} photo(s); skipped {$skipped}.");

        return self::SUCCESS;
    }
}
