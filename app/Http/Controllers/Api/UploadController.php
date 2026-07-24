<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ImageCropper;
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
            // Optional crop rectangle in source-image pixels (the avatar flow:
            // the apps show a circular picker but crop here, server-side).
            // All four travel together.
            'crop_x' => ['sometimes', 'required_with:crop_w', 'integer', 'min:0'],
            'crop_y' => ['sometimes', 'required_with:crop_w', 'integer', 'min:0'],
            'crop_w' => ['sometimes', 'required_with:crop_x', 'integer', 'min:1'],
            'crop_h' => ['sometimes', 'required_with:crop_w', 'integer', 'min:1'],
        ]);

        $file = $request->file('file');

        if ($request->filled('crop_w')) {
            // Best-effort: an unreadable image still stores uncropped rather
            // than failing the upload the member is watching.
            ImageCropper::crop($file, [
                'x' => (int) $request->input('crop_x', 0),
                'y' => (int) $request->input('crop_y', 0),
                'w' => (int) $request->input('crop_w'),
                'h' => (int) $request->input('crop_h'),
            ]);
        }

        $disk = config('uploads.disk', 'public');
        $path = $file->store('listings', $disk);
        $url = Storage::disk($disk)->url($path);

        // The local "public" disk returns a host-relative URL; make it absolute.
        if (str_starts_with($url, '/')) {
            $url = rtrim((string) config('app.url'), '/').$url;
        }

        return response()->json(['url' => $url, 'path' => $path], 201);
    }

    /**
     * Upload one short product video for a listing. Same storage flow as image(),
     * but video mime types and a much larger size cap (uploads.video_max_kb).
     */
    public function video(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'mimetypes:video/mp4,video/quicktime,video/webm',
                'max:'.config('uploads.video_max_kb', 51200),
            ],
        ]);

        $disk = config('uploads.disk', 'public');
        $path = $request->file('file')->store('listing-videos', $disk);
        $url = Storage::disk($disk)->url($path);

        if (str_starts_with($url, '/')) {
            $url = rtrim((string) config('app.url'), '/').$url;
        }

        return response()->json(['url' => $url, 'path' => $path], 201);
    }
}
