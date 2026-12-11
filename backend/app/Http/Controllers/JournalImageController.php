<?php

namespace App\Http\Controllers;

use App\Http\Resources\JournalImageResource;
use App\Models\JournalEntry;
use App\Models\JournalImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalImageController extends Controller
{
    /**
     * Upload one or multiple images for a journal entry.
     */
    public function upload(Request $request, int $journalId): JsonResponse
    {
        // Owner-scoped: another user's entry returns 404, not 403.
        $entry = JournalEntry::where('user_id', $request->user()->id)->findOrFail($journalId);

        $request->validate([
            'image' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp,gif', 'max:5120'],
            'images' => ['nullable', 'array'],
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

        foreach ($files as $file) {
            $path = $file->store('journal_images', 'public');

            $imageRecord = JournalImage::create([
                'journal_entry_id' => $entry->id,
                'image_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getClientMimeType(),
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
     * Delete an uploaded image.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $image = JournalImage::whereHas('journalEntry', function ($q) use ($request) {
            $q->where('user_id', $request->user()->id);
        })->findOrFail($id);

        // Model deleting event removes the file from disk.
        $image->delete();

        return response()->json([
            'success' => true,
            'message' => 'Image deleted successfully',
            'data' => null,
        ]);
    }
}

