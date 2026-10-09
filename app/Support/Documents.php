<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Identity documents (ID cards, driving licences) for the tractor approvals.
 * Unlike listing photos they never get a public URL: they sit on the private
 * "local" disk under docs/{user id}/, and admins open them through a link
 * that expires after a few minutes.
 */
class Documents
{
    public const DISK = 'local';

    public static function prefixFor(User $user): string
    {
        return 'docs/'.$user->id.'/';
    }

    public static function store(UploadedFile $file, User $user): string
    {
        return $file->store(rtrim(self::prefixFor($user), '/'), self::DISK);
    }

    public static function exists(?string $path): bool
    {
        return $path !== null && str_starts_with($path, 'docs/') && Storage::disk(self::DISK)->exists($path);
    }

    public static function temporaryUrl(string $path, int $minutes = 5): string
    {
        return Storage::disk(self::DISK)->temporaryUrl($path, now()->addMinutes($minutes));
    }
}
