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
 *
 * Safety contract: both disks are configured 'throw' => false, so every
 * stream/write/delete result is checked explicitly. The public original
 * is deleted ONLY after the private copy is verified present with the
 * same size and SHA-256 hash — a failed copy keeps the original, is
 * reported, and makes the command exit non-zero. Files on the public
 * disk with no journal_images row (orphans) are moved too, so a
 * "successful" run does not leave photos publicly reachable; a file
 * already at the private path is only treated as done when it is
 * byte-identical to the public copy (then the public duplicate is
 * removed), otherwise both are kept and the collision is reported.
 */
class MoveJournalImagesToPrivate extends Command
{
    protected $signature = 'journal-images:move-to-private {--dry-run : Report what would move without moving it}';

    protected $description = 'Move legacy journal photos from the public disk to the private disk';

    private int $moved = 0;

    private int $orphansMoved = 0;

    private int $skipped = 0;

    private int $failures = 0;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Unique local paths referenced by rows (external URLs skipped).
        $knownPaths = [];
        JournalImage::query()->chunkById(200, function ($images) use (&$knownPaths) {
            foreach ($images as $image) {
                $path = $image->image_path;
                if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                    $this->skipped++;
                    continue;
                }
                $knownPaths[$path] = true;
            }
        });

        foreach (array_keys($knownPaths) as $path) {
            $this->moveOne($path, $dryRun, orphan: false);
        }

        // Orphans: on the public disk under journal_images/ with no row.
        // Leaving them would keep photos publicly reachable after a
        // "successful" run, so move them the same verified way.
        foreach (Storage::disk('public')->allFiles('journal_images') as $path) {
            if (! isset($knownPaths[$path])) {
                $this->moveOne($path, $dryRun, orphan: true);
            }
        }

        $verb = $dryRun ? 'Would move' : 'Moved';
        $this->info("{$verb} {$this->moved} photo(s) ({$this->orphansMoved} orphan(s)); "
            ."skipped {$this->skipped}; failures {$this->failures}.");

        if ($this->failures > 0) {
            $this->error('Some photos were NOT moved safely; public originals were kept. '
                .'Fix the reported problems and re-run (the command is idempotent).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function moveOne(string $path, bool $dryRun, bool $orphan): void
    {
        $label = $orphan ? "{$path} (orphan, no journal_images row)" : $path;

        if (str_contains($path, '..') || str_starts_with($path, '/')) {
            $this->fail("{$label}: refusing unsafe path");
            return;
        }

        $public = Storage::disk('public');
        $private = Storage::disk('private');
        $onPublic = $public->exists($path);
        $onPrivate = $private->exists($path);

        if (! $onPublic && $onPrivate) {
            $this->skipped++; // already moved
            return;
        }
        if (! $onPublic && ! $onPrivate) {
            $this->fail("{$label}: file missing from both disks");
            return;
        }

        if ($onPrivate) {
            // Collision: only finish the move if the private copy is
            // byte-identical; otherwise keep both and report.
            $publicHash = $this->hash('public', $path);
            if ($publicHash !== null && $publicHash === $this->hash('private', $path)) {
                if ($dryRun) {
                    $this->line("would remove public duplicate (identical private copy exists): {$label}");
                } elseif (! $public->delete($path)) {
                    $this->fail("{$label}: identical private copy exists but deleting the public duplicate failed");
                    return;
                }
                $this->countMoved($orphan);
            } else {
                $this->fail("{$label}: a DIFFERENT file already exists at the private path; "
                    .'both copies kept — resolve manually, public copy is still web-accessible');
            }
            return;
        }

        if ($dryRun) {
            $this->line("would move: {$label}");
            $this->countMoved($orphan);
            return;
        }

        // Verified copy: check the read stream, the write result, then
        // size + hash of the destination BEFORE deleting the original.
        $stream = $public->readStream($path);
        if (! is_resource($stream)) {
            $this->fail("{$label}: could not open public file for reading; original kept");
            return;
        }
        $written = $private->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        $privateHash = $private->exists($path) ? $this->hash('private', $path) : null;
        if ($written !== true || ! $private->exists($path)
            || $private->size($path) !== $public->size($path)
            || $privateHash === null
            || $privateHash !== $this->hash('public', $path)) {
            // Remove any partial private copy; never touch the original.
            $private->delete($path);
            $this->fail("{$label}: copy to private disk failed or did not verify; public original kept");
            return;
        }

        if (! $public->delete($path)) {
            $this->fail("{$label}: verified private copy exists but deleting the public original failed; "
                .'photo is still web-accessible — re-run to finish');
            return;
        }

        $this->countMoved($orphan);
    }

    private function countMoved(bool $orphan): void
    {
        $this->moved++;
        if ($orphan) {
            $this->orphansMoved++;
        }
    }

    private function fail(string $message): void
    {
        $this->failures++;
        $this->warn("FAILED: {$message}");
    }

    /** SHA-256 of a file on a disk, or null if it cannot be read. */
    private function hash(string $disk, string $path): ?string
    {
        $stream = Storage::disk($disk)->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }
}
