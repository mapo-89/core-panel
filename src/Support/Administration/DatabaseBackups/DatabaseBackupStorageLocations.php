<?php

declare(strict_types=1);

namespace CorePanel\Support\Administration\DatabaseBackups;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class DatabaseBackupStorageLocations
{
    public static function rememberCloudUpload(string $path): void
    {
        clearstatcache(true, $path);
        File::replace(self::metadataPath($path), json_encode([
            'size' => File::size($path),
            'modified_at' => File::lastModified($path),
        ], JSON_THROW_ON_ERROR), 0640);
    }

    /** @return list<string> */
    public static function for(string $path): array
    {
        $metadataPath = self::metadataPath($path);
        if (! File::isFile($metadataPath)) {
            return ['local'];
        }

        $metadata = json_decode(File::get($metadataPath), true);
        if (is_array($metadata) && ($metadata['size'] ?? null) === File::size($path) && ($metadata['modified_at'] ?? null) === File::lastModified($path)) {
            return ['local', 'cloud'];
        }

        return ['local'];
    }

    public static function forget(string $path): void
    {
        if (File::isFile(self::metadataPath($path)) && ! File::delete(self::metadataPath($path))) {
            throw new RuntimeException('Unable to remove backup storage metadata.');
        }
    }

    private static function metadataPath(string $path): string
    {
        return $path.'.cloud.json';
    }
}
