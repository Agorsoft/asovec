<?php

namespace App\Support;

use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MemberPhoto
{
    public const DISK = 'member_photos';

    public const DIRECTORY = 'members/photos';

    public static function validPath(?string $path): bool
    {
        return is_string($path) && preg_match('~\Amembers/photos/private-(?:[a-f0-9]{32}|[a-f0-9]{64})\.(?:jpg|jpeg|png|webp|svg)\z~D', $path) === 1;
    }

    public static function extension(string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            default => null,
        };
    }

    public static function canView(): bool
    {
        $user = User::current();

        return $user !== null && $user->isAssociationUser() && $user->hasPermission('members.view');
    }

    public static function path(Member $member): ?string
    {
        if (! $member->isSocio() || ! self::validPath($member->photo_path)) {
            return null;
        }

        $disk = Storage::disk(self::DISK);
        $path = $disk->path($member->photo_path);
        $root = realpath($disk->path(''));
        $real = realpath($path);

        return $root && $real && str_starts_with($real, $root.DIRECTORY_SEPARATOR) && ! is_link($path) && is_file($real) ? $real : null;
    }

    public static function mime(string $path): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) && self::extension($mime) ? $mime : null;
    }

    public static function downloadName(Member $member, string $mime): string
    {
        $number = trim((string) $member->member_number);
        $identifier = $number === '' ? 'pendiente-'.$member->getKey() : (ctype_digit($number) ? str_pad($number, 4, '0', STR_PAD_LEFT) : (Str::slug($number) ?: 'id-'.$member->getKey()));

        return 'socio-'.substr($identifier, 0, 100).'.'.self::extension($mime);
    }

    public static function previewUrl(Member $member): ?string
    {
        $path = self::canView() ? self::path($member) : null;

        return $path && self::mime($path) ? route('members.photo.show', $member) : null;
    }

    public static function uploadPreview(?Member $member, string $file): ?array
    {
        if (! $member || $member->photo_path !== $file || ! self::canView()) {
            return null;
        }

        $path = self::path($member);
        $mime = $path ? self::mime($path) : null;

        return $mime ? [
            'name' => self::downloadName($member, $mime),
            'size' => filesize($path),
            'type' => $mime,
            'url' => route('members.photo.show', $member),
        ] : null;
    }
}
