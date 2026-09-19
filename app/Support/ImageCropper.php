<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Server-side crop for uploaded images, GD-based (present on dev and prod;
 * no new Composer dependency).
 *
 * Exists for the avatar flow: the apps show a circular crop UI but cannot crop
 * pixels on-device without a native module the installed builds don't carry, so
 * they send the chosen rectangle here instead. The crop rect is in source-image
 * pixels, in the orientation the user SAW - which is why EXIF orientation is
 * applied before cropping. Phone JPEGs are routinely stored sideways, and
 * cropping the raw pixels would take the rectangle from the wrong corner.
 */
final class ImageCropper
{
    /**
     * Crop in place: writes the cropped image back over the uploaded temp file,
     * so the caller's normal store() path continues unchanged.
     *
     * @param  array{x:int, y:int, w:int, h:int}  $rect
     * @param  int  $maxSide  Downscale the result so its longest side is at most
     *                        this. Avatars render at ~100px; storing a 4000px
     *                        square is pure storage cost.
     */
    public static function crop(UploadedFile $file, array $rect, int $maxSide = 1024): bool
    {
        return self::cropPath($file->getRealPath(), $file->getMimeType(), $rect, $maxSide);
    }

    /**
     * The same crop against a plain path, for a picture that is already stored
     * rather than one arriving on a request.
     *
     * @param  array{x:int, y:int, w:int, h:int}  $rect
     */
    public static function cropPath(string $path, string $mime, array $rect, int $maxSide = 1024): bool
    {

        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };

        if ($src === false) {
            return false;
        }

        if ($mime === 'image/jpeg') {
            $src = self::applyExifOrientation($src, $path);
        }

        // Clamp to the actual bitmap so a slightly-off client rect (rounding,
        // stale dimensions) degrades to a smaller crop instead of a GD error.
        $imgW = imagesx($src);
        $imgH = imagesy($src);
        $x = max(0, min($rect['x'], $imgW - 1));
        $y = max(0, min($rect['y'], $imgH - 1));
        $w = max(1, min($rect['w'], $imgW - $x));
        $h = max(1, min($rect['h'], $imgH - $y));

        $cropped = imagecrop($src, ['x' => $x, 'y' => $y, 'width' => $w, 'height' => $h]);
        imagedestroy($src);

        if ($cropped === false) {
            return false;
        }

        if (max($w, $h) > $maxSide) {
            $scale = $maxSide / max($w, $h);
            $resized = imagescale($cropped, (int) round($w * $scale), (int) round($h * $scale));
            if ($resized !== false) {
                imagedestroy($cropped);
                $cropped = $resized;
            }
        }

        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($cropped, $path, 88),
            'image/png' => imagepng($cropped, $path),
            'image/webp' => imagewebp($cropped, $path, 88),
            default => false,
        };
        imagedestroy($cropped);

        return $ok;
    }

    /**
     * Rotate/flip the bitmap per its EXIF orientation tag so pixel coordinates
     * match what every viewer (and the picking client) displays.
     *
     * Public because ImageShrinker needs the same correction: a sideways phone
     * JPEG that is merely scaled stays sideways.
     */
    public static function applyExifOrientation(\GdImage $img, string $path): \GdImage
    {
        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        switch ($orientation) {
            case 2: imageflip($img, IMG_FLIP_HORIZONTAL);
                break;
            case 3: $img = imagerotate($img, 180, 0) ?: $img;
                break;
            case 4: imageflip($img, IMG_FLIP_VERTICAL);
                break;
            case 5: $img = imagerotate($img, -90, 0) ?: $img;
                imageflip($img, IMG_FLIP_HORIZONTAL);
                break;
            case 6: $img = imagerotate($img, -90, 0) ?: $img;
                break;
            case 7: $img = imagerotate($img, 90, 0) ?: $img;
                imageflip($img, IMG_FLIP_HORIZONTAL);
                break;
            case 8: $img = imagerotate($img, 90, 0) ?: $img;
                break;
        }

        return $img;
    }
}
