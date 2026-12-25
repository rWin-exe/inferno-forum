<?php

declare(strict_types=1);

namespace Inferno\User;

use GdImage;
use Inferno\Http\UploadedFile;
use Inferno\Media\Raster;
use Inferno\Storage\FileRemover;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Inferno\Support\Ini;
use Inferno\Support\Logger;

/**
 * Avatar processing: the upload is decoded, centre-cropped to a square and
 * re-encoded as WebP in two sizes. Re-encoding strips metadata (EXIF/GPS)
 * and any payload hidden in the original file.
 *
 * The files go to the avatar store: public/data/avatars, which the web
 * server sends itself, or a bucket, from which the board sends them
 * (StoredFileController). Their addresses carry the avatar's version, so
 * browsers keep each version for good.
 */
final readonly class AvatarService
{
    public const array SIZES = ['sm' => 96, 'lg' => 384];
    private const int MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private Stores $stores,
        private FileRemover $remover,
        private UserRepository $users,
        private Logger $logger,
    ) {
    }

    /** Where a member's avatar is kept in one size, within the avatar store. */
    public static function key(int $userId, string $size): string
    {
        return intdiv($userId, 1000) . "/{$userId}-{$size}.webp";
    }

    /**
     * @return string|null phrase key of the error, or null on success
     */
    public function upload(User $user, UploadedFile $file): ?string
    {
        if ($file->isTooLargeForPhp() || $file->size > self::largest()) {
            return 'account.avatar_too_large';
        }
        return $file->isValid() ? $this->fromFile($user, $file->path) : 'account.avatar_invalid';
    }

    /** The largest picture this server takes, in bytes. */
    public static function largest(): int
    {
        return min(self::MAX_BYTES, Ini::largestUpload());
    }

    /**
     * Takes a picture another forum kept as the member's avatar (an import).
     * The file is read, never changed.
     */
    public function import(User $user, string $path): bool
    {
        return is_file($path) && (filesize($path) ?: 0) <= self::MAX_BYTES && $this->fromFile($user, $path) === null;
    }

    /**
     * @return string|null phrase key of the error, or null on success
     */
    private function fromFile(User $user, string $path): ?string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return 'account.avatar_invalid';
        }
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 16 || $info[1] < 16 || $info[0] * $info[1] > 30_000_000) {
            return 'account.avatar_invalid';
        }
        $source = Raster::read($path);
        if ($source === null) {
            return 'account.avatar_invalid';
        }

        $side = min(imagesx($source), imagesy($source));
        $square = imagecrop($source, [
            'x' => intdiv(imagesx($source) - $side, 2),
            'y' => intdiv(imagesy($source) - $side, 2),
            'width' => $side,
            'height' => $side,
        ]);
        if (!$square instanceof GdImage) {
            return 'account.avatar_invalid';
        }

        $written = [];
        try {
            foreach (self::SIZES as $name => $size) {
                $temporary = tempnam(sys_get_temp_dir(), 'inferno-avatar-');
                if ($temporary === false) {
                    return 'account.avatar_not_saved';
                }
                $written[$name] = $temporary;
                if (!imagewebp(Raster::scaled($square, $size, $size), $temporary, 86)) {
                    return 'account.avatar_invalid';
                }
            }
            foreach ($written as $name => $temporary) {
                $this->stores->avatars->put(self::key($user->id, $name), $temporary, 'image/webp');
            }
        } catch (StorageException $e) {
            $this->logger->error('An avatar could not be stored.', ['user' => $user->id, 'error' => $e->getMessage()]);
            return 'account.avatar_not_saved';
        } finally {
            foreach ($written as $temporary) {
                @unlink($temporary);
            }
        }
        $this->users->update($user->id, ['avatar_version' => $user->avatarVersion + 1]);
        return null;
    }

    /**
     * The member's avatar in its largest size, if they have one.
     *
     * @throws StorageException when the avatar store cannot be reached
     */
    public function contents(User $user): ?string
    {
        return $user->avatarVersion > 0 ? $this->stores->avatars->get(self::key($user->id, 'lg')) : null;
    }

    /**
     * A fingerprint of the member's avatar as it is now, to tell later whether
     * it has been replaced: its version number alone cannot, as it starts
     * again after the avatar is removed. Empty without an avatar, null when
     * the avatar store cannot be reached.
     */
    public function fingerprint(User $user): ?string
    {
        try {
            $contents = $this->contents($user);
        } catch (StorageException) {
            return null;
        }
        return $contents === null ? '' : hash('sha256', $contents);
    }

    public function delete(User $user): void
    {
        $this->users->update($user->id, ['avatar_version' => 0]);
        $this->remover->remove('avatars', ...array_map(static fn (string $size): string => self::key($user->id, $size), array_keys(self::SIZES)));
    }
}
