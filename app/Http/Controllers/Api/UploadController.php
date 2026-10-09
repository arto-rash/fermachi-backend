<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Documents;
use App\Support\ImageCropper;
use Illuminate\Http\File;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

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
     * An identity document (ID card, driving licence) for a tractor approval.
     * Stored privately; the returned path is what the owner/operator form
     * sends, and only admins can open it (see Documents).
     */
    public function document(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp,heic,pdf', 'max:'.config('uploads.max_kb', 5120)],
        ]);

        return response()->json(['path' => Documents::store($request->file('file'), $request->user())], 201);
    }

    /**
     * Crop a picture that is already stored, into a new file.
     *
     * The client sends the rectangle its cropper produced, as fractions of the
     * picture rather than pixels, so the server does not have to trust the
     * dimensions the browser thought it had. The source is left alone, which is
     * what lets a crop be reopened, widened or undone: callers keep the
     * original URL (listings do, in `photos_original`) and crop from it again.
     *
     * Only a picture already on our own upload disk can be named. The URL is
     * resolved back to a disk path and rejected if it does not sit under the
     * uploads prefix, so this cannot be pointed at an arbitrary host.
     */
    public function crop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'x' => ['required', 'numeric', 'between:0,1'],
            'y' => ['required', 'numeric', 'between:0,1'],
            'w' => ['required', 'numeric', 'between:0.01,1'],
            'h' => ['required', 'numeric', 'between:0.01,1'],
        ]);

        $disk = config('uploads.disk', 'public');
        $path = $this->pathOnDisk($data['url'], $disk);

        if ($path === null || ! Storage::disk($disk)->exists($path)) {
            throw ValidationException::withMessages(['url' => [__('messages.upload_not_ours')]]);
        }

        $temp = tempnam(sys_get_temp_dir(), 'crop');
        file_put_contents($temp, Storage::disk($disk)->get($path));

        $size = @getimagesize($temp);
        if ($size === false) {
            @unlink($temp);
            throw ValidationException::withMessages(['url' => [__('messages.upload_not_ours')]]);
        }

        [$width, $height] = $size;
        $ok = ImageCropper::cropPath($temp, $size['mime'], [
            'x' => (int) round($data['x'] * $width),
            'y' => (int) round($data['y'] * $height),
            'w' => max(1, (int) round($data['w'] * $width)),
            'h' => max(1, (int) round($data['h'] * $height)),
        ], maxSide: 2048);

        if (! $ok) {
            @unlink($temp);
            throw ValidationException::withMessages(['url' => [__('messages.upload_not_ours')]]);
        }

        $stored = Storage::disk($disk)->putFile('listings', new File($temp));
        @unlink($temp);

        return response()->json(['url' => $this->publicUrl($stored, $disk), 'path' => $stored], 201);
    }

    /** A public URL back to its path on the disk, or null if it is not ours. */
    private function pathOnDisk(string $url, string $disk): ?string
    {
        $prefix = $this->publicUrl('', $disk);
        $path = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : null;
        $path = $path === null ? null : ltrim(explode('?', $path)[0], '/');

        // Uploads all live under one prefix, and a path may not climb out of it.
        return $path !== null && str_starts_with($path, 'listings/') && ! str_contains($path, '..')
            ? $path
            : null;
    }

    private function publicUrl(string $path, string $disk): string
    {
        $url = Storage::disk($disk)->url($path);

        return str_starts_with($url, '/')
            ? rtrim((string) config('app.url'), '/').$url
            : $url;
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
