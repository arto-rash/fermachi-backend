<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * @group Uploads
 *
 * Image uploads for listing photos and avatars. Stores on the configured
 * upload disk (local "public" by default; swap to S3 via UPLOAD_DISK).
 */
class UploadController extends Controller
{
    public function image(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.config('uploads.max_kb', 5120)],
        ]);

        $disk = config('uploads.disk', 'public');
        $path = $request->file('file')->store('listings', $disk);
        $url = Storage::disk($disk)->url($path);

        // The local "public" disk returns a host-relative URL; make it absolute.
        if (str_starts_with($url, '/')) {
            $url = rtrim((string) config('app.url'), '/').$url;
        }

        return response()->json(['url' => $url, 'path' => $path], 201);
    }
}
