<?php

namespace App\Support;

use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;

/**
 * Put one photograph where a listing's photos live.
 *
 * The same prefix and the same disk an upload through the app uses, and the
 * same shrink the clients apply before they send one, so a photo loaded from
 * the command line is indistinguishable from a photo taken on a phone.
 */
final class ListingPhoto
{
    /** @return string The public URL to store on the listing. */
    public static function store(string $path): string
    {
        $small = ImageShrinker::shrink($path);
        $disk = config('uploads.disk', 'public');
        $stored = Storage::disk($disk)->putFile('listings', new File($small ?? $path));
        if ($small !== null) {
            @unlink($small);
        }

        $url = Storage::disk($disk)->url($stored);

        // The local "public" disk returns a host-relative URL, as uploads do.
        return str_starts_with($url, '/')
            ? rtrim((string) config('app.url'), '/').$url
            : $url;
    }

    /** What the upload endpoint accepts, so a listing cannot carry what the apps cannot show. */
    public static function isShowable(string $path): bool
    {
        return in_array(mime_content_type($path), ['image/jpeg', 'image/png', 'image/webp'], true);
    }
}
