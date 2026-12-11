<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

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

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /**
     * Photos live on the private disk, so there is no public URL. The
     * frontend renders plain <img src> tags (which cannot send the Sanctum
     * bearer token), so hand out a short-lived signed URL instead: it is a
     * bearer capability, but it expires in an hour and is only ever minted
     * inside responses the owner (or an admin) already authenticated for.
     * Authenticated API clients may also call the same route with their
     * token and no signature.
     */
    public function getUrlAttribute(): string
    {
        if (str_starts_with($this->image_path, 'http://') || str_starts_with($this->image_path, 'https://')) {
            return $this->image_path;
        }

        return URL::temporarySignedRoute(
            'journal-images.show',
            now()->addHour(),
            ['id' => $this->id],
        );
    }
}
