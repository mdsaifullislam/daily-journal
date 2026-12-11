<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminSettingsController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => SystemSetting::getAllPublic(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app_name' => 'nullable|string|max:100',
            'app_tagline' => 'nullable|string|max:255',
            // app_logo may only be an external http(s) URL (presets / custom
            // URL feature) or a branding/ path written by uploadLogo(). Any
            // other local path is rejected, so this setting can no longer be
            // pointed at an arbitrary file for the unlink in upload/remove
            // to delete (issue #4 path-traversal).
            'app_logo' => ['nullable', 'string', 'max:1000', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value)
                    && ! str_starts_with($value, 'http://')
                    && ! str_starts_with($value, 'https://')
                    && ! str_starts_with($value, 'data:image/')
                    && ! preg_match('/^branding\/[A-Za-z0-9._-]+$/', $value)) {
                    $fail('The app logo must be an http(s) URL, a preset data URI, or an uploaded branding image.');
                }
            }],
            'app_logo_bg' => 'nullable|string|max:50',
            'primary_color' => 'nullable|string|max:30',
            'welcome_message' => 'nullable|string|max:500',
            'footer_text' => 'nullable|string|max:255',
            'allow_registration' => 'nullable|boolean',
        ]);

        foreach ($validated as $key => $val) {
            if ($val !== null) {
                SystemSetting::set($key, $val, 'general');
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Brand and system settings updated successfully.',
            'data' => SystemSetting::getAllPublic(),
        ]);
    }

    /**
     * Upload a custom brand logo image.
     *
     * Validated by server-detected MIME/content via the image + mimes
     * rules (issue #4). SVG is deliberately NOT allowed: it is XML that can
     * carry script, and this file is served same-origin from /storage.
     * The stored filename is generated here and its extension derived from
     * the validated MIME type, never from the client-supplied filename.
     * The logo itself is public branding, so it stays on the public disk.
     */
    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:jpeg,png,webp,gif', 'max:4096'],
        ]);

        $file = $request->file('logo');

        $this->deleteStoredLogo(SystemSetting::get('app_logo'));

        $filename = 'branding/brand_logo_' . Str::random(16) . '.' . $file->extension();
        Storage::disk('public')->putFileAs('branding', $file, basename($filename));

        SystemSetting::set('app_logo', $filename, 'branding');

        return response()->json([
            'success' => true,
            'message' => 'Brand logo uploaded successfully.',
            'data' => [
                'app_logo' => asset('storage/' . $filename),
                'path' => $filename,
            ],
        ]);
    }

    public function removeLogo(): JsonResponse
    {
        $this->deleteStoredLogo(SystemSetting::get('app_logo'));

        SystemSetting::set('app_logo', null, 'branding');

        return response()->json([
            'success' => true,
            'message' => 'Brand logo removed. Using default brand icon.',
            'data' => ['app_logo' => null],
        ]);
    }

    /**
     * Delete a previously uploaded logo, but only if the stored setting is
     * exactly a branding/ path with a plain filename. External URLs and
     * anything else (including ../ traversal attempts planted before the
     * update() validation existed) are never unlinked.
     */
    private function deleteStoredLogo(?string $path): void
    {
        if ($path && preg_match('/^branding\/[A-Za-z0-9._-]+$/', $path) && ! str_contains($path, '..')) {
            Storage::disk('public')->delete($path);
        }
    }
}
