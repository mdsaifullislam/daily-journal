<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class JournalImage extends Model
{
    use HasFactory;

    protected $fillable = [
        'journal_entry_id',
        'image_path',
        'original_name',
        'file_size',
        'mime_type',
        'caption',
    ];

    protected $appends = ['url'];

    protected static function booted(): void
    {
        static::deleting(function (JournalImage $image): void {
            $path = $image->image_path;

            if (! $path || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return;
            }

            // Uploads are stored on the public disk (JournalImageController).
            // If the private-photo change (PR #10) lands first, point this
            // at that disk instead so files are not orphaned there.
            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        });
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function getUrlAttribute(): string
    {
        if (str_starts_with($this->image_path, 'http://') || str_starts_with($this->image_path, 'https://')) {
            return $this->image_path;
        }

        return asset('storage/' . $this->image_path);
    }
}

