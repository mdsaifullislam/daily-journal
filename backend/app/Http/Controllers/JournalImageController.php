<?php

namespace App\Http\Controllers;

use App\Http\Resources\JournalImageResource;
use App\Models\JournalEntry;
use App\Models\JournalImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JournalImageController extends Controller
{
    /** Max photos accepted in a single upload request. */
    private const MAX_FILES_PER_REQUEST = 10;

    /**
     * Upload one or multiple images for a journal entry.
     *
     * Files go to the PRIVATE disk: journal photos must not be reachable by
     * direct public URL (issue #4). They are served back only through
     * show() below.
     */
    public function upload(Request $request, int $journalId): JsonResponse
    {
        $entry = JournalEntry::findOrFail($journalId);

        if ($entry->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $request->validate([
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
            'images' => ['nullable', 'array', 'max:' . self::MAX_FILES_PER_REQUEST],
            'images.*' => ['image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
            'caption' => ['nullable', 'string', 'max:255'],
        ]);

        $uploadedImages = [];
        $files = [];

        if ($request->hasFile('image')) {
            $files[] = $request->file('image');
        }

        if ($request->hasFile('images')) {
            $files = array_merge($files, $request->file('images'));
        }

        if (empty($files)) {
            return response()->json([
                'success' => false,
                'message' => 'No image file uploaded.',
            ], 422);
        }

        if (count($files) > self::MAX_FILES_PER_REQUEST) {
            return response()->json([
                'success' => false,
                'message' => 'Too many images in one request (max ' . self::MAX_FILES_PER_REQUEST . ').',
            ], 422);
        }

        foreach ($files as $file) {
            // store() generates a random name and derives the extension from
            // the server-detected MIME type, never the client filename.
            $path = $file->store('journal_images', 'private');

            $imageRecord = JournalImage::create([
                'journal_entry_id' => $entry->id,
                'image_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'caption' => $request->input('caption'),
            ]);

            $uploadedImages[] = new JournalImageResource($imageRecord);
        }

        return response()->json([
            'success' => true,
            'message' => 'Image(s) uploaded successfully',
            'data' => count($uploadedImages) === 1 ? $uploadedImages[0] : $uploadedImages,
        ], 201);
    }

    /**
     * Serve a journal photo from the private disk.
     *
     * Authorised two ways:
     *  1. a valid temporary signature (the URL minted by JournalImage::url
     *     for <img> tags, which cannot send an Authorization header), or
     *  2. a Sanctum token belonging to the entry owner or an admin
     *     (moderation), checked explicitly here.
     *
     * Legacy fallback: photos uploaded before this change still sit on the
     * public disk. They are served from there (through this authorised
     * route) until `php artisan journal-images:move-to-private` has moved
     * them; note their old direct /storage/... URLs keep working until
     * that move happens, so run it at deploy time.
     */
    public function show(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $image = JournalImage::with('journalEntry')->findOrFail($id);

        if (! $request->hasValidSignature()) {
            $user = $request->user('sanctum');

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($image->journalEntry->user_id !== $user->id && ! $user->isAdmin()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized.',
                ], 403);
            }
        }

        $path = $image->image_path;

        if (str_contains($path, '..') || str_starts_with($path, '/')) {
            abort(404);
        }

        $disk = Storage::disk('private')->exists($path) ? 'private' : 'public';

        if (! Storage::disk($disk)->exists($path)) {
            abort(404);
        }

        return Storage::disk($disk)->response($path, null, [
            'Content-Type' => $image->mime_type ?: Storage::disk($disk)->mimeType($path),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Delete an uploaded image.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $image = JournalImage::with('journalEntry')->findOrFail($id);

        if ($image->journalEntry->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        // Delete from whichever disk holds it (private now, public legacy).
        Storage::disk('private')->delete($image->image_path);
        Storage::disk('public')->delete($image->image_path);

        $image->delete();

        return response()->json([
            'success' => true,
            'message' => 'Image deleted successfully',
            'data' => null,
        ]);
    }
}
