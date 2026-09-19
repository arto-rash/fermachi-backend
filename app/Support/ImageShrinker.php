<?php

namespace App\Support;

/**
 * Shrink a photograph before it is stored, matching what the apps already do
 * to one before they upload it (web/lib/image-resize.ts: pass anything small
 * through untouched, otherwise 2048px longest edge, JPEG at 82).
 *
 * The clients shrink in the browser because their upload transport has a hard
 * body limit. A file arriving through the CLI has no such limit and would keep
 * its full size, so a yard photo loaded from a batch would be ten times the
 * weight of the same photo sent from a phone. On a rural connection that is
 * the difference the buyer feels, so the CLI path shrinks too.
 */
final class ImageShrinker
{
    /** Files under this are already small enough to leave exactly as they are. */
    private const PASS_THROUGH_BYTES = 700 * 1024;

    private const MAX_EDGE = 2048;

    private const JPEG_QUALITY = 82;

    /**
     * @return string|null A temp JPEG to store instead, or null to store the
     *                     original (already small, unreadable, or no gain).
     */
    public static function shrink(string $path): ?string
    {
        if (! is_readable($path) || filesize($path) <= self::PASS_THROUGH_BYTES) {
            return null;
        }

        $mime = mime_content_type($path);
        $src = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => false,
        };
        if ($src === false) {
            return null;
        }

        if ($mime === 'image/jpeg') {
            $src = ImageCropper::applyExifOrientation($src, $path);
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, self::MAX_EDGE / max($w, $h));
        if ($scale < 1) {
            $resized = imagescale($src, (int) round($w * $scale), (int) round($h * $scale));
            if ($resized !== false) {
                imagedestroy($src);
                $src = $resized;
            }
        }

        // JPEG carries no alpha, so anything transparent would come out black.
        $flat = imagecreatetruecolor(imagesx($src), imagesy($src));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
        imagedestroy($src);

        $out = tempnam(sys_get_temp_dir(), 'shrunk').'.jpg';
        $ok = imagejpeg($flat, $out, self::JPEG_QUALITY);
        imagedestroy($flat);

        // A file that got bigger is not a saving; keep the original.
        if (! $ok || filesize($out) >= filesize($path)) {
            @unlink($out);

            return null;
        }

        return $out;
    }
}
